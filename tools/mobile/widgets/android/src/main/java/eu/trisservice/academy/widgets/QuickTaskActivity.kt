package eu.trisservice.academy.widgets

import android.app.Activity
import android.app.AlertDialog
import android.os.Bundle
import android.text.InputFilter
import android.text.InputType
import android.view.WindowManager
import android.webkit.CookieManager
import android.widget.EditText
import kotlinx.coroutines.*
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL

/** Launcher widgets cannot host EditText. This dialog supplies the text editor. */
class QuickTaskActivity : Activity() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main)
    private val endpoint = "$WIDGET_ORIGIN/focus/tasks/quick"
    private var dialog: AlertDialog? = null

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        if (packageName != "eu.trisservice.academy.dev") { finish(); return }
        val cookie = CookieManager.getInstance().getCookie(endpoint)
        val session = WidgetRuntime.quickSession(cookie)
        if (session == null || cookie.isNullOrBlank()) {
            AlertDialog.Builder(this).setMessage("Откройте Академию и войдите, чтобы создать задачу.")
                .setPositiveButton("Закрыть") { _, _ -> finish() }
                .setOnCancelListener { finish() }.show()
            return
        }
        val input = EditText(this).apply {
            hint = "Текст задачи"
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_SENTENCES
            filters = arrayOf(InputFilter.LengthFilter(255))
            maxLines = 4
        }
        val pad = (20 * resources.displayMetrics.density).toInt()
        val box = android.widget.FrameLayout(this).apply {
            setPadding(pad, 0, pad, 0)
            addView(input)
        }
        val d = AlertDialog.Builder(this).setTitle("Новая задача").setView(box)
            .setNegativeButton("Отмена") { _, _ -> finish() }
            .setPositiveButton("Отправить", null)
            .setOnCancelListener { finish() }.create()
        dialog = d
        d.setOnShowListener {
            d.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener {
                val title = input.text.toString().trim()
                if (title.isEmpty()) { input.error = "Введите задачу"; return@setOnClickListener }
                val current = CookieManager.getInstance().getCookie(endpoint)
                if (current != cookie || !WidgetRuntime.matchesSession(session.first, current)) {
                    input.error = "Сессия изменилась. Откройте Академию."
                    return@setOnClickListener
                }
                d.getButton(AlertDialog.BUTTON_POSITIVE).isEnabled = false
                d.getButton(AlertDialog.BUTTON_NEGATIVE).isEnabled = false
                d.setCancelable(false)
                scope.launch {
                    val status = withContext(Dispatchers.IO) {
                        try { send(title, cookie, session.second, session.first) } catch (_: Exception) { 0 }
                    }
                    if (status == 201) {
                        WidgetSyncWorker.refreshSoon(applicationContext)
                        android.widget.Toast.makeText(this@QuickTaskActivity, "Задача создана", android.widget.Toast.LENGTH_SHORT).show()
                        d.dismiss()
                        finish()
                    } else {
                        val message = when (status) {
                            401, 403, 419 -> "Сессия истекла. Откройте Академию."
                            422 -> "Проверьте текст задачи."
                            else -> "Результат неизвестен. Проверьте планер перед повторной отправкой."
                        }
                        input.error = message
                        d.getButton(AlertDialog.BUTTON_NEGATIVE).isEnabled = true
                        d.setCancelable(true)
                        if (status == 422) d.getButton(AlertDialog.BUTTON_POSITIVE).isEnabled = true
                    }
                }
            }
            input.requestFocus()
            d.window?.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_VISIBLE)
        }
        d.show()
    }

    private fun send(title: String, cookie: String, csrf: String, ticket: Long): Int {
        if (!WidgetRuntime.matchesSession(ticket, cookie)) return 403
        val connection = URL(endpoint).openConnection(Proxy.NO_PROXY) as HttpURLConnection
        try {
            connection.instanceFollowRedirects = false
            connection.useCaches = false
            connection.connectTimeout = 8000
            connection.readTimeout = 8000
            connection.requestMethod = "POST"
            connection.doOutput = true
            connection.setRequestProperty("Accept", "application/json")
            connection.setRequestProperty("Content-Type", "application/json")
            connection.setRequestProperty("Cookie", cookie)
            connection.setRequestProperty("X-CSRF-TOKEN", csrf)
            val bytes = JSONObject().put("title", title).toString().toByteArray(Charsets.UTF_8)
            connection.setFixedLengthStreamingMode(bytes.size)
            connection.outputStream.use { it.write(bytes) }
            return connection.responseCode
        } finally { connection.disconnect() }
    }

    override fun onDestroy() {
        scope.cancel()
        dialog?.dismiss()
        super.onDestroy()
    }
}
