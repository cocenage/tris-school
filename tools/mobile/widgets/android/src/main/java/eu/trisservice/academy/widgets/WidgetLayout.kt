package eu.trisservice.academy.widgets

internal enum class WidgetKind { FOCUS, PLANNER, COMBINED }

/** Presentation capacity only; no task, calendar, or Pulse business rules. */
internal data class WidgetLayout(val focus: Boolean, val planner: Boolean, val pulseLines: Int, val plannerRows: Int)

internal fun layoutFor(kind: WidgetKind, heightDp: Float): WidgetLayout {
    val focus = kind != WidgetKind.PLANNER
    val planner = kind != WidgetKind.FOCUS
    val pulseLines = if (!focus) 0 else when {
        heightDp < 180 -> 2
        heightDp < 280 -> 4
        else -> 6
    }
    val reserved = if (focus && planner) 60 + pulseLines * 18 else 52
    val rows = if (planner) ((heightDp - reserved) / 32).toInt().coerceIn(1, 12) else 0
    return WidgetLayout(focus, planner, pulseLines, rows)
}
