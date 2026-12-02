package eu.trisservice.academy.widgets

import android.content.Context
import android.os.SystemClock
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import androidx.glance.appwidget.GlanceAppWidgetManager

/** DEV-only, in-memory projection. No credentials or snapshots persisted by widgets. */
object WidgetRuntime {
    internal val snapshot = MutableStateFlow<WidgetSnapshot?>(null)
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    private val renderLock = Mutex()
    private var expiry: Job? = null
    private var deadline = 0L
    private val gate = WidgetSessionGate()

    @JvmStatic @Synchronized
    fun publish(context: Context, source: String): Boolean {
        if (context.packageName != "eu.trisservice.academy.dev") return false
        val next = decode(source)
        if (next == null) {
            clear(context)
            return false
        }
        gate.authorize()
        show(context, next)
        WidgetSyncWorker.schedule(context)
        return true
    }

    @Synchronized internal fun backgroundTicket(): Long? = gate.ticket()

    @Synchronized internal fun clearIfUnauthorized(context: Context) {
        if (gate.ticket() == null) clear(context)
    }

    @Synchronized internal fun acceptBackground(context: Context, ticket: Long, source: String): Boolean {
        if (!gate.accepts(ticket)) return false
        val next = decode(source)
        if (next == null) {
            clear(context)
            return false
        }
        show(context, next)
        return true
    }

    @Synchronized internal fun rejectBackground(context: Context, ticket: Long, unauthorized: Boolean) {
        if (!gate.accepts(ticket)) return
        if (unauthorized) clear(context) else hide(context)
    }

    private fun decode(source: String): WidgetSnapshot? = runCatching {
        require(source.length <= 1_000_000)
        decodeSnapshot(source, romeDate())
    }.getOrNull()

    private fun show(context: Context, next: WidgetSnapshot) {
        expiry?.cancel()
        // This is a maximum age, not a guarantee of OS background execution.
        val ttl = 20 * 60 * 1000L
        deadline = SystemClock.elapsedRealtime() + ttl
        snapshot.value = next
        refresh(context)
        expiry = scope.launch {
            delay(ttl)
            expire(context.applicationContext)
        }
    }

    @Synchronized private fun expire(context: Context) {
        if (SystemClock.elapsedRealtime() >= deadline) hide(context)
    }

    @JvmStatic @Synchronized
    fun clear(context: Context) {
        gate.revoke()
        hide(context)
        WidgetSyncWorker.cancel(context)
    }

    private fun hide(context: Context) {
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
