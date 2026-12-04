package eu.trisservice.academy.widgets

internal enum class WidgetKind { FOCUS, PLANNER, COMBINED }

internal data class WidgetLayout(val focus: Boolean, val planner: Boolean, val pulseLines: Int, val plannerRows: Int,
    val dateHeight: Int, val pulseHeight: Int)
internal fun layoutFor(kind: WidgetKind, heightDp: Float, width: Int = 320): WidgetLayout {
    val focus = kind != WidgetKind.PLANNER
    val planner = kind != WidgetKind.FOCUS
    val dateHeight = if (focus) 82 else 0
    val lineHeight = ((width * .072f).coerceIn(26f,36f) * 1.25f).toInt() + 2
    val remaining = (heightDp.toInt() - 28 - dateHeight - if (kind == WidgetKind.COMBINED) 28 else 0).coerceAtLeast(0)
    val pulseLines = when (kind) {
        WidgetKind.PLANNER -> 0
        WidgetKind.FOCUS -> (remaining / lineHeight).coerceIn(0, 10)
        WidgetKind.COMBINED -> if (remaining >= 56 + lineHeight) ((remaining - 56) / lineHeight / 2).coerceIn(1, 4) else 0
    }
    val pulseHeight = pulseLines * lineHeight
    val rows = if (planner) ((remaining - pulseHeight - if (focus) 6 else 0) / 50).coerceIn(0, 8) else 0
    return WidgetLayout(focus,planner,pulseLines,rows,dateHeight,pulseHeight)
}
