package eu.trisservice.academy.widgets

import org.json.JSONArray
import org.json.JSONObject

/** Presentation adapter for the existing authorized endpoint. */
internal data class WidgetSnapshot(
    val date: String, val segments: List<WidgetSegment>,
    val tasks: List<WidgetItem>, val events: List<WidgetItem>, val actionNonce: String? = null,
    val operations: OperationsStatus? = null,
    val weather: WidgetWeather? = null
)
internal data class WidgetSegment(val text: String, val accent: Boolean, val icon: String? = null)
internal data class WidgetItem(
    val title: String, val typeLabel: String?, val time: String?,
    val done: Boolean?, val overdue: Boolean, val url: String?, val kind: String,
    val taskId: Long? = null, val editable: Boolean = false
)

internal fun decodeSnapshot(source: String, requestedDate: String): WidgetSnapshot {
    val root = JSONObject(source)
    require(root.getInt("schema_version") == 1)
    require(root.getString("date") == requestedDate)
    val focus = root.getJSONObject("focus")
    val planner = root.getJSONObject("planner")
    require(planner.getString("date") == requestedDate && planner.getString("scope") == "mine")
    val rawSegments = root.getJSONArray("segments").objects()
    val birthday = !focus.nullableString("birthday_key").isNullOrBlank()
    val segments = rawSegments.map {
        val text = if (birthday && it.optString("id") == "greeting") {
            if (rawSegments.any { s -> s.optString("id") == "name" }) "С днём рождения, " else "С днём рождения!"
        } else it.getString("text")
        WidgetSegment(text, it.optBoolean("accent"), it.nullableString("icon"))
    }
    val tasks = focus.getJSONArray("tasks").objects().map { item ->
        val shift = item.optString("kind") == "shift_plan"
        WidgetItem(
            if (shift) "На завтра" else item.getString("title"),
            if (shift) item.getString("title") else item.nullableString("type_label"),
            item.nullableString("time"), item.getBoolean("done"), item.optBoolean("overdue"),
            WidgetDestination.allowed(item.nullableString("url")), item.optString("kind", "general"),
            item.optLong("id",0).takeIf { it > 0 && item.optString("completion_url") == completionPath(it) },
            !shift && item.optBoolean("editable")
        )
    }
    val taskUrls = tasks.mapNotNull { it.url }.toSet()
    val events = planner.getJSONArray("events").objects().map { item ->
        WidgetItem(item.getString("title"), item.nullableString("label"), item.nullableString("time"),
            null, false, WidgetDestination.allowed(item.nullableString("url")), item.optString("type", "calendar"))
    }.filterNot { it.url != null && it.url in taskUrls }
    val demo = root.optJSONObject("widget_weather_demo")?.toString()?.let(::decodeWidgetWeather)
        ?.takeIf { it.condition.startsWith("Демо · ") }
    return WidgetSnapshot(requestedDate, segments, tasks, events,
        operations = root.optJSONObject("widget_status")?.let { runCatching { OperationsStatus.read(it) }.getOrNull() },
        weather = demo)
}
private fun JSONArray.objects(): List<JSONObject> = (0 until length()).map { getJSONObject(it) }
private fun JSONObject.nullableString(key: String): String? = if (isNull(key)) null else getString(key)
