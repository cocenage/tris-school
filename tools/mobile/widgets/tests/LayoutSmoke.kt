package eu.trisservice.academy.widgets

fun main() {
    for (kind in WidgetKind.entries) {
        val small = layoutFor(kind, 180f)
        val big = layoutFor(kind, 420f)
        check(small.focus == (kind != WidgetKind.PLANNER))
        check(small.planner == (kind != WidgetKind.FOCUS))
        check(big.pulseLines >= small.pulseLines)
        check(big.plannerRows >= small.plannerRows)
        check(big.plannerRows in 0..12)
    }
    check(layoutFor(WidgetKind.COMBINED, 420f).plannerRows > layoutFor(WidgetKind.COMBINED, 180f).plannerRows)
    check(layoutFor(WidgetKind.FOCUS, 160f).pulseLines >= 1)
    check(layoutFor(WidgetKind.PLANNER, 80f).plannerRows == 1)
    check(layoutFor(WidgetKind.PLANNER, 180f).plannerRows == 3)
    check(layoutFor(WidgetKind.PLANNER, 280f).plannerRows == 5)
    check(layoutFor(WidgetKind.PLANNER, 420f).dateHeight == 0)
    check(layoutFor(WidgetKind.FOCUS, 420f).dateHeight == 82)
    check(layoutFor(WidgetKind.COMBINED, 420f).dateHeight == 82)
    check(layoutFor(WidgetKind.COMBINED, 260f).plannerRows >= 1)
    check(layoutFor(WidgetKind.COMBINED, 260f).pulseLines >= 1)
    for (kind in WidgetKind.entries) for (height in listOf(160f,260f,420f,600f)) {
        val layout = layoutFor(kind,height)
        val used = 28 + layout.dateHeight + layout.pulseHeight + (if (layout.planner) (if (kind == WidgetKind.COMBINED) 28 else 0) + layout.plannerRows * 50 else 0) + (if (layout.focus && layout.planner) 6 else 0)
        if (height >= 260f) check(used <= height)
    }
    // Test actual row counts, empty states and compact launcher sizes.
    for (width in listOf(120,250,320,480,600)) {
        for (height in 28..1000) {
            val layout = layoutFor(WidgetKind.COMBINED, height.toFloat(), width)
            for (count in 0..15) {
                val p = combinedPlacement(layout, height.toFloat(), count)
                check(p.gap >= 0)
                check(p.rows in 0..layout.plannerRows)
                check(p.rows <= count.coerceAtLeast(1))
                check(28 + layout.dateHeight + layout.pulseHeight + p.gap + p.plannerHeight == height)
                if (p.plannerHeight > 0) {
                    check(p.gap >= 6)
                    check(p.plannerHeight == 28 + p.rows * 50)
                }
            }
        }
    }
    val compact = combinedPlacement(layoutFor(WidgetKind.COMBINED, 260f),260f,1)
    val expanded = combinedPlacement(layoutFor(WidgetKind.COMBINED, 600f),600f,1)
    check(expanded.gap > compact.gap)
    check(expanded.plannerHeight == compact.plannerHeight)
    println("PASS: three variants, section visibility, vertical capacity and bottom anchoring")
}
