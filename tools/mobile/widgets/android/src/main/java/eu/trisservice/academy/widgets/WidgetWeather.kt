package eu.trisservice.academy.widgets

import android.content.Context
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL

internal const val WIDGET_WEATHER_URL = "$WIDGET_ORIGIN/menu/atmosphere"

internal data class WidgetWeather(
    val scene: String, val night: Boolean, val temperature: Int,
    val condition: String, val observedAt: Long,
    val intensity: Int = if (scene in setOf("rain","snow","storm")) 60 else 100
) {
    fun fresh(now: Long = System.currentTimeMillis() / 1000L): Boolean =
        observedAt in (now - 3 * 3600)..(now + 300)
}

internal fun decodeWidgetWeather(source: String): WidgetWeather? = runCatching {
    val o = JSONObject(source)
    if (!o.optBoolean("available")) {
        val reason = o.optString("reason").takeIf { it in setOf("unsupported_city","missing_api_key","weather_unavailable") } ?: "unavailable"
        android.util.Log.i("TrisAtmosphere", "Weather unavailable: $reason")
        return null
    }
    val scene = o.getString("scene")
    val condition = o.getString("condition")
    val temperature = o.getInt("temperature")
    require(scene in setOf("sun","cloud","rain","fog","snow","storm","dawn","sunset","night","wind"))
    require(condition.length in 1..80 && condition.none { it.isISOControl() })
    require(temperature in -90..65)
    WidgetWeather(scene,o.getBoolean("night"),temperature,condition,o.getLong("observed_at"),
        o.optInt("intensity",if(scene in setOf("rain","snow","storm")) 60 else 100).coerceIn(0,100))
        .takeIf { it.fresh() }
}.getOrNull()

/** Optional, independent request: failures must never invalidate a task snapshot. */
internal fun fetchWidgetWeather(cookie: String): WidgetWeather? {
    val connection = URL(WIDGET_WEATHER_URL).openConnection(Proxy.NO_PROXY) as HttpURLConnection
    return try {
        connection.instanceFollowRedirects = false
        connection.useCaches = false
        connection.connectTimeout = 8_000
        connection.readTimeout = 18_000
        connection.setRequestProperty("Accept","application/json")
        connection.setRequestProperty("Cookie",cookie)
        if (connection.responseCode != 200 ||
            connection.contentType?.startsWith("application/json",true) != true) {
            android.util.Log.i("TrisAtmosphere", "Weather endpoint HTTP ${connection.responseCode}")
            return null
        }
        val body = connection.inputStream.bufferedReader(Charsets.UTF_8).use { reader ->
            val text = StringBuilder()
            val buffer = CharArray(1024)
            while (true) {
                val n = reader.read(buffer)
                if (n < 0) break
                require(text.length + n <= 16_384)
                text.append(buffer,0,n)
            }
            text.toString()
        }
        decodeWidgetWeather(body)
    } finally { connection.disconnect() }
}
