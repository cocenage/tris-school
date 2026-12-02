package eu.trisservice.academy.widgets

internal enum class WidgetKind { FOCUS, PLANNER, COMBINED }

/** Conservative dp budgets for the date, greeting, pulse and two-line planner rows. */
internal data class WidgetLayout(val focus: Boolean, val planner: Boolean, val pulseLines: Int, val plannerRows: Int)
internal fun layoutFor(kind: WidgetKind, heightDp: Float): WidgetLayout {
    val focus = kind != WidgetKind.PLANNER
    val planner = kind != WidgetKind.FOCUS
    val pulseLines = when (kind) {
        WidgetKind.PLANNER -> 0
        WidgetKind.FOCUS -> ((heightDp - 94) / 20).toInt().coerceIn(1, 16)
        WidgetKind.COMBINED -> ((heightDp - 174) / 36).toInt().coerceIn(1, 6)
    }
    val reserved = 88 + if (focus && planner) 32 + pulseLines * 20 else 0
    val rows = if (planner) ((heightDp - reserved) / 46).toInt().coerceIn(0, 8) else 0
    return WidgetLayout(focus, planner, pulseLines, rows)
}
