package eu.trisservice.academy.widgets

import android.content.Context
import android.os.SystemClock
import android.webkit.CookieManager
import java.util.UUID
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
    private var sessionFingerprint: String? = null
    private var csrfToken: String? = null
    private var activeCompletion: Long? = null
    private var publicationBoundary = 0L

    @JvmStatic @Synchronized
    fun publish(context: Context, source: String, csrf: String?, startedAt: Long): Boolean {
        if (context.packageName != "eu.trisservice.academy.dev") return false
        val now = System.currentTimeMillis()
        if (startedAt <= publicationBoundary || startedAt > now + 5_000L || now - startedAt > 120_000L) return true
        val fingerprint = widgetCookieFingerprint(CookieManager.getInstance().getCookie(WIDGET_PULSE_URL))
        if (fingerprint == null) {
            clear(context)
            return false
        }
        // A foreground request begun before the write must not overwrite its result.
        if (activeCompletion != null) {
            if (sessionFingerprint != fingerprint) clear(context)
            return true
        }
        val next = decode(source)
        if (next == null) {
            clear(context)
            return false
        }
        sessionFingerprint = fingerprint
        csrfToken = csrf?.takeIf { it.length in 20..256 && it.none { c -> c.isISOControl() } }
        gate.authorize()
        show(context, next)
        WidgetSyncWorker.schedule(context)
        return true
    }

    @Synchronized internal fun backgroundTicket(): Long? = if (activeCompletion == null) gate.ticket() else null

    @Synchronized internal fun matchesSession(ticket: Long, cookie: String?): Boolean =
        gate.accepts(ticket) && sessionFingerprint != null && sessionFingerprint == widgetCookieFingerprint(cookie)

    @Synchronized internal fun beginCompletion(context: Context, nonce: String, id: Long, expectedDone: Boolean): WidgetCompletion? {
        val current = snapshot.value ?: return null
        if (activeCompletion != null || current.actionNonce != nonce || current.date != romeDate() ||
            SystemClock.elapsedRealtime() >= deadline || context.packageName != "eu.trisservice.academy.dev") return null
        val task = current.tasks.singleOrNull { it.taskId == id } ?: return null
        val csrf = csrfToken ?: return null
        if (!task.editable || task.done != expectedDone || sessionFingerprint == null) return null
        gate.authorize()
        val ticket = gate.ticket() ?: return null
        activeCompletion = ticket
        publicationBoundary = System.currentTimeMillis()
        snapshot.value = current.copy(actionNonce = null)
        refresh(context)
        return WidgetCompletion(ticket,id,!expectedDone,csrf,current.date)
    }

    @Synchronized internal fun finishCompletion(context: Context, ticket: Long, source: String?, unauthorized: Boolean) {
        if (activeCompletion != ticket || !gate.accepts(ticket)) return
        activeCompletion = null
        publicationBoundary = System.currentTimeMillis()
        if (unauthorized) { clear(context); return }
        val next = source?.let(::decode)
        if (next != null) {
            gate.authorize()
            show(context,next)
        } else {
            // An uncertain write is never retried automatically or shown as successful.
            hide(context)
            WidgetSyncWorker.refreshSoon(context)
        }
    }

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
        gate.authorize()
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
        snapshot.value = next.copy(actionNonce = if (csrfToken != null) UUID.randomUUID().toString() else null)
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
        publicationBoundary = System.currentTimeMillis()
        activeCompletion = null
        sessionFingerprint = null
        csrfToken = null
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
                runCatching {
                    val ids = android.appwidget.AppWidgetManager.getInstance(app)
                        .getAppWidgetIds(android.content.ComponentName(app, OperationsStatusReceiver::class.java))
                    for (id in ids) OperationsStatusWidget().update(app, manager.getGlanceIdBy(id))
                }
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
