package eu.trisservice.academy.widgets

import org.json.JSONArray
import org.json.JSONObject

/** Presentation adapter for the existing authorized endpoint. */
internal data class WidgetSnapshot(
    val date: String, val greeting: String, val pulse: String,
    val tasks: List<WidgetItem>, val events: List<WidgetItem>
)
internal data class WidgetItem(
    val title: String, val typeLabel: String?, val time: String?,
    val done: Boolean?, val overdue: Boolean, val url: String?
)

internal fun decodeSnapshot(source: String, requestedDate: String): WidgetSnapshot {
    val root = JSONObject(source)
    require(root.getInt("schema_version") == 1)
    require(root.getString("date") == requestedDate)
    val focus = root.getJSONObject("focus")
    val planner = root.getJSONObject("planner")
    require(planner.getString("date") == requestedDate && planner.getString("scope") == "mine")
    val segments = root.getJSONArray("segments").objects()
    val greeting = segments.filter { it.optString("id") in listOf("greeting", "name") }.joinToString("") { it.getString("text") }.trim()
    val pulse = segments.filterNot { it.optString("id") in listOf("greeting", "name") }.joinToString("") { it.getString("text") }.trim()
    val tasks = focus.getJSONArray("tasks").objects().map { item ->
        val shift = item.optString("kind") == "shift_plan"
        WidgetItem(
            if (shift) "На завтра" else item.getString("title"),
            if (shift) item.getString("title") else item.nullableString("type_label"),
            item.nullableString("time"), item.getBoolean("done"), item.optBoolean("overdue"),
            WidgetDestination.allowed(item.nullableString("url"))
        )
    }
    val taskUrls = tasks.mapNotNull { it.url }.toSet()
    val events = planner.getJSONArray("events").objects().map { item ->
        WidgetItem(item.getString("title"), item.nullableString("label"), item.nullableString("time"),
            null, false, WidgetDestination.allowed(item.nullableString("url")))
    }.filterNot { it.url != null && it.url in taskUrls }
    return WidgetSnapshot(requestedDate, greeting, pulse, tasks, events)
}
private fun JSONArray.objects(): List<JSONObject> = (0 until length()).map { getJSONObject(it) }
private fun JSONObject.nullableString(key: String): String? = if (isNull(key)) null else getString(key)
