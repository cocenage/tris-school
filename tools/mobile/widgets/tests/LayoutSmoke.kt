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
    println("PASS: three variants, section visibility, vertical capacity")
}
