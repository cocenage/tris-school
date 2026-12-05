package eu.trisservice.academy.widgets

import android.content.Context
import android.webkit.CookieManager
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.concurrent.TimeUnit

internal fun romeDate(): String = SimpleDateFormat("yyyy-MM-dd", Locale.US).apply {
    timeZone = TimeZone.getTimeZone("Europe/Rome")
}.format(Date())

/** Only the existing local DEV session is used. No new login or bearer token. */
class WidgetSyncWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val app = applicationContext
        if (app.packageName != "eu.trisservice.academy.dev") return Result.success()
        // A restarted process is not authorized by stale WorkManager metadata.
        val ticket = WidgetRuntime.backgroundTicket()
        if (ticket == null) {
            WidgetRuntime.clearIfUnauthorized(app)
            return Result.success()
        }
        val target = widgetPulseUrl()
        try {
            val cookie = withContext(Dispatchers.Main) { CookieManager.getInstance().getCookie(target) }
            if (cookie.isNullOrBlank() || !WidgetRuntime.matchesSession(ticket,cookie)) {
                WidgetRuntime.rejectBackground(app, ticket, true)
                return Result.success()
            }
            val response = withContext(Dispatchers.IO) {
                val connection = URL(target).openConnection(Proxy.NO_PROXY) as HttpURLConnection
                try {
                    connection.instanceFollowRedirects = false
                    connection.useCaches = false
                    connection.connectTimeout = 8_000
                    connection.readTimeout = 8_000
                    connection.setRequestProperty("Accept", "application/json")
                    connection.setRequestProperty("Cookie", cookie)
                    val status = connection.responseCode
                    if (status != 200) status to null
                    else {
                        require(connection.contentType?.startsWith("application/json", ignoreCase = true) == true)
                        val body = connection.inputStream.bufferedReader(Charsets.UTF_8).use { reader ->
                            val buffer = CharArray(4096)
                            val text = StringBuilder()
                            while (true) {
                                val n = reader.read(buffer)
                                if (n < 0) break
                                require(text.length + n <= 1_000_000)
                                text.append(buffer, 0, n)
                            }
                            text.toString()
                        }
                        status to body
                    }
                } finally {
                    connection.disconnect()
                }
            }
            // Never install Set-Cookie headers from a background response.
            val current = withContext(Dispatchers.Main) { CookieManager.getInstance().getCookie(target) }
            if (current != cookie) {
                WidgetRuntime.rejectBackground(app, ticket, true)
                return Result.success()
            }
            if (response.second != null) {
                WidgetRuntime.acceptBackground(app, ticket, requireNotNull(response.second))
            } else {
                val unauthorized = response.first in 300..399 || response.first in listOf(401, 403, 419)
                WidgetRuntime.rejectBackground(app, ticket, unauthorized)
            }
            return Result.success()
        } catch (cancelled: CancellationException) {
            throw cancelled
        } catch (_: Exception) {
            WidgetRuntime.rejectBackground(app, ticket, false)
            return Result.success()
        }
    }

    companion object {
        private const val NAME = "tris-dev-widget-sync"
        internal fun schedule(context: Context) {
            if (context.packageName != "eu.trisservice.academy.dev") return
            val request = PeriodicWorkRequestBuilder<WidgetSyncWorker>(15, TimeUnit.MINUTES)
                .setInitialDelay(15, TimeUnit.MINUTES)
                .build()
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(NAME, ExistingPeriodicWorkPolicy.KEEP, request)
        }

        internal fun refreshSoon(context: Context) {
            if (context.packageName != "eu.trisservice.academy.dev") return
            WorkManager.getInstance(context).enqueueUniqueWork(NAME + "-now", ExistingWorkPolicy.REPLACE,
                OneTimeWorkRequestBuilder<WidgetSyncWorker>().build())
        }

        internal fun cancel(context: Context) {
            if (context.packageName == "eu.trisservice.academy.dev") {
                WorkManager.getInstance(context).cancelUniqueWork(NAME)
                WorkManager.getInstance(context).cancelUniqueWork(NAME + "-now")
            }
        }
    }
}
