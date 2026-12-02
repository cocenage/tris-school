package eu.trisservice.academy.widgets

import org.json.JSONArray
import org.json.JSONObject

/** Read-only adapter for existing GET /focus/pulse?focus=1&planner_date=YYYY-MM-DD&scope=mine.
 * This adapter only projects fields; authentication remains on the existing server endpoint.
 */
internal data class WidgetSnapshot(val date: String, val pulse: String, val tasks: List<WidgetItem>, val events: List<WidgetItem>)
internal data class WidgetItem(val title: String, val time: String?, val done: Boolean?)

internal fun decodeSnapshot(source: String, requestedDate: String): WidgetSnapshot {
    val root = JSONObject(source)
    require(root.getInt("schema_version") == 1)
    require(root.getString("date") == requestedDate)
    val focus = root.getJSONObject("focus")
    val planner = root.getJSONObject("planner")
    require(planner.getString("date") == requestedDate && planner.getString("scope") == "mine")
    val pulse = root.getJSONArray("segments").objects().joinToString("") { it.getString("text") }
    val tasks = focus.getJSONArray("tasks").objects().map { item ->
        WidgetItem(item.getString("title"), item.nullableString("time"), item.getBoolean("done"))
    }
    val events = planner.getJSONArray("events").objects().map { item ->
        WidgetItem(item.getString("title"), item.nullableString("time"), null)
    }
    return WidgetSnapshot(requestedDate, pulse, tasks, events)
}
private fun JSONArray.objects(): List<JSONObject> = (0 until length()).map { getJSONObject(it) }
private fun JSONObject.nullableString(key: String): String? = if (isNull(key)) null else getString(key)
