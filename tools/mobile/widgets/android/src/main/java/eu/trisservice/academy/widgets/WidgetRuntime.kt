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
    private var weatherOwner: String? = null
    private var weatherEpoch = 0L
    private var weatherJob: Job? = null
    private var weatherRetryAt = 0L

    @JvmStatic fun atmosphereEnabled(context: Context): Boolean =
        context.getSharedPreferences("tris_widget_appearance", Context.MODE_PRIVATE).getBoolean("weather",false)

    @JvmStatic @Synchronized fun setAtmosphereEnabled(context: Context, enabled: Boolean) {
        if (context.packageName != "eu.trisservice.academy.dev") return
        context.getSharedPreferences("tris_widget_appearance", Context.MODE_PRIVATE).edit().putBoolean("weather",enabled).apply()
        if (!enabled) {
            resetWeather()
            refresh(context, combinedOnly = true)
        } else {
            weatherOwner = sessionFingerprint
            refresh(context, combinedOnly = true)
            refreshWeather(context)
        }
    }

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

    @Synchronized internal fun quickSession(cookie: String?): Pair<Long, String>? {
        val ticket = gate.ticket() ?: return null
        val csrf = csrfToken ?: return null
        if (SystemClock.elapsedRealtime() >= deadline || !matchesSession(ticket, cookie)) return null
        return ticket to csrf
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
        if (weatherOwner != sessionFingerprint) resetWeather()
        weatherOwner = sessionFingerprint
        val priorWeather = snapshot.value?.weather?.takeIf { it.fresh() && weatherOwner != null && !it.condition.startsWith("Демо · ") }
        snapshot.value = next.copy(actionNonce = if (csrfToken != null) UUID.randomUUID().toString() else null,
            weather = next.weather ?: priorWeather)
        refresh(context)
        refreshWeather(context)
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
        resetWeather()
        snapshot.value = null
        refresh(context)
    }

    // Weather is optional and cannot refresh the task TTL or grant authorization.
    // Every result is fenced by the session fingerprint and independent weather generation.
    private fun resetWeather() {
        weatherEpoch++
        weatherJob?.cancel()
        weatherJob = null
        weatherOwner = null
        weatherRetryAt = 0L
        snapshot.value = snapshot.value?.copy(weather = null)
    }

    private fun refreshWeather(context: Context) {
        val app = context.applicationContext
        val owner = sessionFingerprint ?: return
        if (!atmosphereEnabled(app) || weatherOwner != owner || gate.ticket() == null ||
            snapshot.value?.weather?.let { it.condition.startsWith("Демо · ") && it.fresh() } == true ||
            weatherJob?.isActive == true || SystemClock.elapsedRealtime() < weatherRetryAt) return
        val installed = runCatching {
            android.appwidget.AppWidgetManager.getInstance(app).getAppWidgetIds(
                android.content.ComponentName(app, CombinedReceiver::class.java)).isNotEmpty()
        }.getOrDefault(false)
        if (!installed) return
        val epoch = weatherEpoch
        weatherRetryAt = SystemClock.elapsedRealtime() + 120_000L
        weatherJob = scope.launch {
            val result = try {
                val cookie = withContext(Dispatchers.Main) {
                    CookieManager.getInstance().getCookie(WIDGET_WEATHER_URL)
                }
                if (cookie.isNullOrBlank() || widgetCookieFingerprint(cookie) != owner) {
                    android.util.Log.i("TrisAtmosphere", "Weather session fingerprint changed")
                    null
                }
                else withContext(Dispatchers.IO) { fetchWidgetWeather(cookie) }
            } catch (cancelled: CancellationException) {
                throw cancelled
            } catch (error: Exception) {
                android.util.Log.w("TrisAtmosphere", "Weather fetch failed: " + error.javaClass.simpleName)
                null
            }
            val current = withContext(Dispatchers.Main) {
                CookieManager.getInstance().getCookie(WIDGET_PULSE_URL)
            }
            finishWeather(app, epoch, owner, current, result)
        }
    }

    @Synchronized private fun finishWeather(context: Context, epoch: Long, owner: String, cookie: String?, result: WidgetWeather?) {
        if (!atmosphereEnabled(context) || epoch != weatherEpoch || weatherOwner != owner || sessionFingerprint != owner ||
            widgetCookieFingerprint(cookie) != owner || gate.ticket() == null ||
            SystemClock.elapsedRealtime() >= deadline) return
        val current = snapshot.value ?: return
        weatherJob = null
        if (current.weather?.let { it.condition.startsWith("Демо · ") && it.fresh() } == true) return
        val weather = result?.takeIf { it.fresh() }
        weatherRetryAt = SystemClock.elapsedRealtime() + if (weather != null) 600_000L else 120_000L
        if (weather != current.weather) {
            snapshot.value = current.copy(weather = weather)
            refresh(context, combinedOnly = true)
        }
    }

    private fun refresh(context: Context, combinedOnly: Boolean = false) {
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
                    if (combinedOnly && kind != WidgetKind.COMBINED) continue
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
