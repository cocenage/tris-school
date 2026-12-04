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

private val digits = mapOf(
    '0' to "111/101/101/101/111", '1' to "010/110/010/010/111",
    '2' to "111/001/111/100/111", '3' to "111/001/111/001/111",
    '4' to "101/101/111/001/001", '5' to "111/100/111/001/111",
    '6' to "111/100/111/101/111", '7' to "111/001/010/010/010",
    '8' to "111/101/111/101/111", '9' to "111/101/111/001/111",
    '-' to "000/000/111/000/000")
private fun monitorImage(width: Float,height: Float,a: Probe,b: Probe,checked: Long): Bitmap {
    // Draw at 1.5x for sharp dots without embedding proprietary Nothing fonts.
    val bitmap = Bitmap.createBitmap((width*1.5f).roundToInt().coerceIn(1,600),
        (height*1.5f).roundToInt().coerceIn(1,600),Bitmap.Config.ARGB_8888)
    val canvas = Canvas(bitmap)
    canvas.scale(bitmap.width/width.coerceAtLeast(1f),bitmap.height/height.coerceAtLeast(1f))
    val p = Paint(Paint.ANTI_ALIAS_FLAG)
    val ink = Color.rgb(22,22,22)
    val muted = Color.rgb(112,112,112)
    val red = Color.rgb(215,32,32)
    fun text(s:String,x:Float,y:Float,size:Float,color:Int, right:Boolean=false) {
        p.color=color;p.textSize=size;p.typeface=Typeface.create("sans-serif-medium",Typeface.NORMAL)
        p.textAlign=if(right) Paint.Align.RIGHT else Paint.Align.LEFT
        canvas.drawText(s,x,y,p)
    }
    fun dot(x:Float,y:Float,r:Float,color:Int) { p.color=color;canvas.drawCircle(x,y,r,p) }
    val inset=14f
    val section=(height-35f)/2f
    fun row(name:String, v:Probe,y:Float) {
        val statusColor=when(v.status) { "LIVE" -> ink; "UNKNOWN","SET URL" -> muted; else -> red }
        text(name,inset,y+12f,11f,ink)
        dot(width-inset-3f,y+8f,3f,statusColor)
        val latency = v.millis?.toString()?.take(5) ?: "--"
        val step=(minOf(5f,(width-2*inset-28f)/ (latency.length*4f))).coerceAtLeast(2f)
        for ((i,c) in latency.withIndex()) digits[c]?.split("/")?.forEachIndexed { dy,line ->
            line.forEachIndexed { dx,d -> if(d=='1') dot(inset+(i*4+dx)*step+step/2,y+22f+dy*step,step*.39f,statusColor) }
        }
        text(if(v.millis!=null) "ms" else "",inset+latency.length*4*step+1,y+22f+4*step,9f,muted)
        text(v.status,width-inset,y+34f,9f,statusColor,true)
        if(section>=66f) {
            val metrics=listOf("CPU" to v.cpu,"RAM" to v.ram,"SSD" to v.disk)
            metrics.forEachIndexed { index,(label,value) ->
                val x=inset+index*(width-2*inset)/3f
                text("$label ${value?.let { "$it%" } ?: "–"}",x,y+section-5f,8f,muted)
            }
        }
    }
    row("SERVER",a,5f)
    p.color=Color.rgb(220,220,220);p.strokeWidth=1f
    canvas.drawLine(inset,section+5f,width-inset,section+5f,p)
    row("DOROTY",b,section+10f)
    val time=if(checked>0) java.text.SimpleDateFormat("HH:mm",java.util.Locale.getDefault()).format(java.util.Date(checked)) else "–"
    text("CHECK $time",inset,height-8f,8f,muted)
    text("↻",width-inset,height-8f,13f,ink,true)
    return bitmap
}
