package eu.trisservice.academy.widgets

import android.content.Context
import android.os.SystemClock
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import androidx.glance.appwidget.GlanceAppWidgetManager

/** DEV-only, in-memory projection. Never stores cookies, tokens or personal data on disk. */
object WidgetRuntime {
    internal val snapshot = MutableStateFlow<WidgetSnapshot?>(null)
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private val renderLock = Mutex()
    private var expiry: Job? = null
    private var deadline = 0L

    @JvmStatic @Synchronized
    fun publish(context: Context, source: String): Boolean {
        if (context.packageName != "eu.trisservice.academy.dev") return false
        val next = runCatching {
            require(source.length <= 128_000)
            val date = java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.US).apply {
                timeZone = java.util.TimeZone.getTimeZone("Europe/Rome")
            }.format(java.util.Date())
            decodeSnapshot(source, date)
        }.getOrNull()
        if (next == null) {
            clear(context)
            return false
        }
        expiry?.cancel()
        deadline = SystemClock.elapsedRealtime() + 120_000
        snapshot.value = next
        refresh(context)
        expiry = scope.launch {
            delay(120_000)
            expire(context.applicationContext)
        }
        return true
    }

    @Synchronized private fun expire(context: Context) {
        if (SystemClock.elapsedRealtime() >= deadline) clear(context)
    }

    @JvmStatic @Synchronized
    fun clear(context: Context) {
        expiry?.cancel()
        expiry = null
        deadline = 0
        snapshot.value = null
        refresh(context)
    }

    private fun refresh(context: Context) {
        val app = context.applicationContext
        scope.launch {
            renderLock.withLock {
                val manager = GlanceAppWidgetManager(app)
                val providers = listOf(
                    FocusReceiver::class.java to WidgetKind.FOCUS,
                    PlannerReceiver::class.java to WidgetKind.PLANNER,
                    CombinedReceiver::class.java to WidgetKind.COMBINED
                )
                for ((receiver, kind) in providers) {
                    runCatching {
                        val ids = android.appwidget.AppWidgetManager.getInstance(app)
                            .getAppWidgetIds(android.content.ComponentName(app, receiver))
                        for (id in ids) AcademyWidget(kind).update(app, manager.getGlanceIdBy(id))
                    }
                }
            }
        }
    }
}
