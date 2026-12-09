package eu.trisservice.academy.widgets

import android.content.Context
import android.webkit.CookieManager
import androidx.glance.GlanceId
import androidx.glance.action.ActionParameters
import androidx.glance.appwidget.action.ActionCallback
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL
import java.security.MessageDigest
import org.json.JSONObject

internal const val WIDGET_ORIGIN = "http://127.0.0.1:8765"
internal const val WIDGET_PULSE_URL = "$WIDGET_ORIGIN/focus/pulse"
internal fun widgetPulseUrl(date: String = romeDate()) = "$WIDGET_PULSE_URL?focus=1&planner_date=$date&scope=mine&widget_status=1"
internal fun completionPath(id: Long) = "/focus/tasks/$id/completion"
internal fun widgetCookieFingerprint(cookie: String?): String? {
    if (cookie.isNullOrBlank()) return null
    val normalized = cookie.split(';').map { it.trim() }.filter { it.isNotEmpty() }.sorted().joinToString(";")
    if (normalized.isEmpty()) return null
    return MessageDigest.getInstance("SHA-256").digest(normalized.toByteArray(Charsets.UTF_8))
        .joinToString("") { "%02x".format(it.toInt() and 255) }
}
internal data class WidgetCompletion(val ticket: Long,val taskId: Long,val done: Boolean,val csrf: String,val date: String)

class WidgetTaskAction : ActionCallback {
    companion object {
        internal val NONCE = ActionParameters.Key<String>("nonce")
        internal val ID = ActionParameters.Key<Long>("taskId")
        internal val DONE = ActionParameters.Key<Boolean>("expectedDone")
    }
    override suspend fun onAction(context: Context, glanceId: GlanceId, parameters: ActionParameters) {
        val nonce = parameters[NONCE] ?: return
        val id = parameters[ID] ?: return
        val expected = parameters[DONE] ?: return
        val app = context.applicationContext
        val request = WidgetRuntime.beginCompletion(app,nonce,id,expected) ?: return
        var result: String? = null
        var unauthorized = false
        try {
            val url = widgetPulseUrl(request.date)
            val cookie = withContext(Dispatchers.Main) { CookieManager.getInstance().getCookie(url) }
            if (cookie.isNullOrBlank() || !WidgetRuntime.matchesSession(request.ticket,cookie)) {
                unauthorized = true
                return
            }
            // Revalidate assignment, date, editable and the exact displayed completion state.
            val before = withContext(Dispatchers.IO) { exchange(url,cookie) }
            if (before.first != 200) { unauthorized = before.first in 300..399 || before.first in listOf(401,403,419); return }
            val fresh = decodeSnapshot(requireNotNull(before.second),request.date)
            val task = fresh.tasks.singleOrNull { it.taskId == id }
            if (task == null || !task.editable || task.done != expected) {
                result = before.second
                return
            }
            val current = withContext(Dispatchers.Main) { CookieManager.getInstance().getCookie(url) }
            if (!WidgetRuntime.matchesSession(request.ticket,current) || widgetCookieFingerprint(current) != widgetCookieFingerprint(cookie) ||
                request.date != romeDate()) { unauthorized = true; return }
            val post = withContext(Dispatchers.IO) {
                if (!WidgetRuntime.matchesSession(request.ticket,cookie)) return@withContext 403 to null
                exchange(WIDGET_ORIGIN + completionPath(id),cookie,request)
            }
            if (post.first != 200 || post.second?.let { JSONObject(it).optBoolean("ok") } != true) {
                unauthorized = post.first in 300..399 || post.first in listOf(401,403,419)
                return
            }
            val after = withContext(Dispatchers.IO) { exchange(url,cookie) }
            val afterCookie = withContext(Dispatchers.Main) { CookieManager.getInstance().getCookie(url) }
            if (!WidgetRuntime.matchesSession(request.ticket,afterCookie)) { unauthorized = true; return }
            if (after.first == 200) result = after.second
            else unauthorized = after.first in 300..399 || after.first in listOf(401,403,419)
        } catch (cancelled: CancellationException) {
            throw cancelled
        } catch (_: Exception) {
            // Never replay a possibly committed mutation. Reconcile with GET only.
        } finally {
            WidgetRuntime.finishCompletion(app,request.ticket,result,unauthorized)
        }
    }

    private fun exchange(target: String,cookie: String,mutation: WidgetCompletion? = null): Pair<Int,String?> {
        val connection = URL(target).openConnection(Proxy.NO_PROXY) as HttpURLConnection
        try {
            connection.instanceFollowRedirects = false
            connection.useCaches = false
            connection.connectTimeout = 8_000
            connection.readTimeout = 8_000
            connection.setRequestProperty("Accept","application/json")
            connection.setRequestProperty("Cookie",cookie)
            if (mutation != null) {
                connection.requestMethod = "POST"
                connection.doOutput = true
                connection.setRequestProperty("Content-Type","application/json")
                connection.setRequestProperty("X-CSRF-TOKEN",mutation.csrf)
                val bytes = JSONObject().put("done",mutation.done).toString().toByteArray(Charsets.UTF_8)
                connection.setFixedLengthStreamingMode(bytes.size)
                connection.outputStream.use { it.write(bytes) }
            }
            val status = connection.responseCode
            if (status != 200) return status to null
            require(connection.contentType?.startsWith("application/json",true) == true)
            val body = connection.inputStream.bufferedReader(Charsets.UTF_8).use { reader ->
                val buffer = CharArray(4096)
                val text = StringBuilder()
                while (true) {
                    val n = reader.read(buffer)
                    if (n < 0) break
                    require(text.length + n <= 1_000_000)
                    text.append(buffer,0,n)
                }
                text.toString()
            }
            return status to body
        } finally { connection.disconnect() }
    }
}
