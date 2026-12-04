package eu.trisservice.academy.widgets

import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Typeface
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.SystemClock
import androidx.compose.runtime.Composable
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalSize
import androidx.compose.ui.unit.dp
import androidx.glance.action.ActionParameters
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.ActionCallback
import androidx.glance.appwidget.action.actionRunCallback
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
import androidx.glance.appwidget.updateAll
import androidx.glance.background
import androidx.glance.layout.Box
import androidx.glance.layout.ContentScale
import androidx.glance.layout.fillMaxSize
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import org.json.JSONObject
import java.net.URI
import javax.net.ssl.HttpsURLConnection
import java.util.concurrent.TimeUnit
import kotlin.math.roundToInt

/** Optional personal DEV widget. No Academy session, account data or credentials. */
class PersonalMonitorReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = PersonalMonitorWidget()
    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        PersonalMonitorWorker.schedule(context)
        PersonalMonitorWorker.refresh(context)
    }
    override fun onDisabled(context: Context) {
        super.onDisabled(context)
        PersonalMonitorWorker.cancel(context)
    }
}

class PersonalMonitorRefresh : ActionCallback {
    override suspend fun onAction(context: Context, glanceId: GlanceId, parameters: ActionParameters) {
        PersonalMonitorWorker.refresh(context)
    }
}

private data class Probe(val status: String, val millis: Long? = null,
    val cpu: Int? = null, val ram: Int? = null, val disk: Int? = null) {
    fun json() = JSONObject().put("status",status).put("ms",millis ?: JSONObject.NULL)
        .put("cpu",cpu ?: JSONObject.NULL).put("ram",ram ?: JSONObject.NULL).put("disk",disk ?: JSONObject.NULL)
    companion object {
        fun read(value: JSONObject?) = if (value == null) Probe("UNKNOWN") else Probe(
            value.optString("status","UNKNOWN"), value.optLong("ms",-1).takeIf { it >= 0 },
            percent(value,"cpu"),percent(value,"ram"),percent(value,"disk"))
        fun percent(value: JSONObject, key: String): Int? =
            (value.opt(key) as? Number)?.toDouble()?.takeIf { it.isFinite() && it in 0.0..100.0 }?.roundToInt()
    }
}

private object MonitorStore {
    fun config(context: Context): JSONObject? = runCatching {
        JSONObject(context.assets.open("personal-monitor.json").bufferedReader().use { it.readText() })
    }.getOrNull()
    fun fingerprint(config: JSONObject): String = java.security.MessageDigest.getInstance("SHA-256")
        .digest((config.optString("server") + "\n" + config.optString("doroty")).toByteArray(Charsets.UTF_8))
        .joinToString("") { "%02x".format(it.toInt() and 255) }
    fun active(context: Context) = context.packageName == "eu.trisservice.academy.dev" &&
        config(context) != null && AppWidgetManager.getInstance(context)
            .getAppWidgetIds(ComponentName(context,PersonalMonitorReceiver::class.java)).isNotEmpty()
    private fun prefs(context: Context) = context.getSharedPreferences("personal-monitor",Context.MODE_PRIVATE)
    fun read(context: Context): JSONObject? = runCatching {
        JSONObject(prefs(context).getString("snapshot","") ?: "")
    }.getOrNull()
    fun write(context: Context, data: JSONObject) { prefs(context).edit().putString("snapshot",data.toString()).commit() }
    fun clear(context: Context) { prefs(context).edit().clear().commit() }
}

class PersonalMonitorWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context,params) {
    override suspend fun doWork(): Result = probeLock.withLock { withContext(Dispatchers.IO) {
        val ctx = applicationContext
        if (!MonitorStore.active(ctx)) return@withContext Result.success()
        val config = MonitorStore.config(ctx) ?: return@withContext Result.success()
        val network = ctx.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val connected = network.getNetworkCapabilities(network.activeNetwork)
            ?.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED) == true
        val results = coroutineScope {
            val a = async { probe(config.optString("server"),connected) }
            val b = async { probe(config.optString("doroty"),connected) }
            a.await() to b.await()
        }
        if (MonitorStore.active(ctx)) {
            MonitorStore.write(ctx,JSONObject().put("config",MonitorStore.fingerprint(config)).put("checked",System.currentTimeMillis())
                .put("server",results.first.json()).put("doroty",results.second.json()))
            PersonalMonitorWidget().updateAll(ctx)
        }
        Result.success()
    } }

    private fun probe(raw: String, connected: Boolean): Probe {
        if (raw.isBlank()) return Probe("SET URL")
        if (!connected) return Probe("UNKNOWN")
        val uri = runCatching { URI(raw) }.getOrNull() ?: return Probe("SET URL")
        if (uri.scheme != "https" || uri.host.isNullOrBlank() || uri.userInfo != null ||
            uri.rawQuery != null || uri.rawFragment != null) return Probe("SET URL")
        val start = SystemClock.elapsedRealtime()
        return try {
            val connection = uri.toURL().openConnection() as HttpsURLConnection
            try {
                connection.instanceFollowRedirects = false
                connection.connectTimeout = 5000
                connection.readTimeout = 5000
                connection.useCaches = false
                connection.setRequestProperty("Accept","application/json")
                val code = connection.responseCode
                val elapsed = SystemClock.elapsedRealtime() - start
                if (code !in 200..299) Probe("HTTP $code",elapsed)
                else {
                    // Optional documented public health payload. Do not infer metrics from HTML.
                    val data = if (connection.contentType?.startsWith("application/json",true) == true) {
                        runCatching {
                            connection.inputStream.use { input ->
                                val bytes = ByteArray(4097)
                                var total = 0
                                while (total < bytes.size) {
                                    val n = input.read(bytes,total,bytes.size-total)
                                    if (n <= 0) break
                                    total += n
                                }
                                require(total <= 4096)
                                JSONObject(String(bytes,0,total,Charsets.UTF_8))
                            }
                        }.getOrNull()
                    } else null
                    Probe("LIVE",elapsed,data?.let { Probe.percent(it,"cpu_percent") },
                        data?.let { Probe.percent(it,"ram_percent") },data?.let { Probe.percent(it,"disk_percent") })
                }
            } finally { connection.disconnect() }
        } catch (_: Exception) { Probe("NO REPLY") }
    }

    companion object {
        private val probeLock = Mutex()
        private const val PERIODIC = "tris-personal-monitor-periodic"
        private const val MANUAL = "tris-personal-monitor-manual"
        fun schedule(context: Context) {
            if (MonitorStore.config(context) == null) return
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(PERIODIC,ExistingPeriodicWorkPolicy.KEEP,
                PeriodicWorkRequestBuilder<PersonalMonitorWorker>(15,TimeUnit.MINUTES)
                    .setInitialDelay(15,TimeUnit.MINUTES).build())
        }
        fun refresh(context: Context) {
            if (MonitorStore.config(context) == null) return
            WorkManager.getInstance(context).enqueueUniqueWork(MANUAL,ExistingWorkPolicy.KEEP,
                OneTimeWorkRequestBuilder<PersonalMonitorWorker>().build())
        }
        fun cancel(context: Context) {
            WorkManager.getInstance(context).cancelUniqueWork(PERIODIC)
            WorkManager.getInstance(context).cancelUniqueWork(MANUAL)
            MonitorStore.clear(context)
        }
    }
}

internal class PersonalMonitorWidget : GlanceAppWidget() {
    override val sizeMode = SizeMode.Exact
    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val config = MonitorStore.config(context)
        val snapshot = MonitorStore.read(context)?.takeIf { config != null && it.optString("config") == MonitorStore.fingerprint(config) }
        val checked = snapshot?.optLong("checked",0) ?: 0
        val age = System.currentTimeMillis()-checked
        fun status(key: String): Probe = when {
            config?.optString(key).isNullOrBlank() -> Probe("SET URL")
            checked <= 0 || age !in 0..(25*60*1000L) -> Probe("UNKNOWN")
            else -> Probe.read(snapshot?.optJSONObject(key))
        }
        val server = status("server")
        val doroty = status("doroty")
        provideContent {
            val size = LocalSize.current
            val bitmap = monitorImage(size.width.value,size.height.value,server,doroty,checked)
            Box(modifier = GlanceModifier.fillMaxSize()
                .background(ImageProvider(R.drawable.tris_personal_surface))
                .appWidgetBackground().cornerRadius(28.dp)
                .clickable(actionRunCallback<PersonalMonitorRefresh>())) {
                Image(ImageProvider(bitmap),"SERVER ${server.status}, DOROTY ${doroty.status}. Tap to refresh.",
                    modifier = GlanceModifier.fillMaxSize(),contentScale = ContentScale.Fit)
            }
        }
    }
}

private fun monitorImage(width: Float,height: Float,a: Probe,b: Probe,checked: Long): Bitmap {
    // Use a single logical design grid so proportions are preserved across launcher sizes.
    val bitmap = Bitmap.createBitmap((width*2f).roundToInt().coerceIn(1,600),
        (height*2f).roundToInt().coerceIn(1,600),Bitmap.Config.ARGB_8888)
    val canvas = Canvas(bitmap)
    val scale = minOf(bitmap.width/184f, bitmap.height/184f)
    canvas.translate((bitmap.width-184f*scale)/2f,(bitmap.height-184f*scale)/2f)
    canvas.scale(scale,scale)
    val p = Paint(Paint.ANTI_ALIAS_FLAG)
    val ink = Color.rgb(23,23,23)
    val muted = Color.rgb(133,133,133)
    val red = Color.rgb(227,38,38)
    fun text(s:String,x:Float,y:Float,size:Float,color:Int,medium:Boolean=false) {
        p.color=color
        p.textSize=size
        p.typeface=Typeface.create(if(medium) "sans-serif-medium" else "sans-serif",Typeface.NORMAL)
        p.textAlign=Paint.Align.LEFT
        canvas.drawText(s,x,y,p)
    }
    fun dots(pattern:List<String>, centerX:Float, centerY:Float, step:Float,color:Int) {
        val x0 = centerX-(pattern.first().length-1)*step/2
        val y0 = centerY-(pattern.size-1)*step/2
        p.color=color
        pattern.forEachIndexed { y,line ->
            line.forEachIndexed { x,bit ->
                if(bit=='1') canvas.drawCircle(x0+x*step,y0+y*step,step*.35f,p)
            }
        }
    }
    fun row(name:String,v:Probe,centerY:Float,eye:Boolean) {
        val visual = monitorVisual(v.status)
        val color = when(visual.tone) {
            MonitorTone.NORMAL -> ink
            MonitorTone.UNKNOWN -> muted
            MonitorTone.ERROR -> red
        }
        dots(if(eye) visual.eye else monitorServerDots,44f,centerY,if(eye) 4f else 5f,color)
        text(name,82f,centerY-17f,10f,muted)
        text(visual.title,82f,centerY+4f,19f,color,true)
        val detail = when(v.status) {
            "SET URL" -> "Set URL"
            "UNKNOWN" -> "Not checked"
            "NO REPLY" -> "No reply"
            "LIVE" -> v.millis?.let { "$it ms" } ?: "HTTP OK"
            else -> if(v.status.startsWith("HTTP ")) v.status else "Check failed"
        }
        text(detail,82f,centerY+21f,10f,muted)
    }
    row("SERVER",a,48f,false)
    row("DOROTY",b,118f,true)
    // Keep an absolute timestamp visible so a retained launcher bitmap is not mistaken for a fresh result.
    val time=if(checked>0) java.text.SimpleDateFormat("HH:mm",java.util.Locale.getDefault()).format(java.util.Date(checked)) else "–"
    text("CHECK $time",20f,165f,9f,muted)
    // Minimal refresh icon, with no extra action chrome.
    p.color=muted
    p.style=Paint.Style.STROKE
    p.strokeWidth=1.3f
    p.strokeCap=Paint.Cap.ROUND
    canvas.drawArc(153f,154f,164f,165f,40f,285f,false,p)
    canvas.drawLine(164f,154f,164f,158f,p)
    canvas.drawLine(164f,158f,160f,158f,p)
    p.style=Paint.Style.FILL
    return bitmap
}
