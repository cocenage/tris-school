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
    check(layoutFor(WidgetKind.FOCUS, 130f).pulseLines >= 1)
    check(layoutFor(WidgetKind.PLANNER, 156f).plannerRows >= 1)
    check(layoutFor(WidgetKind.COMBINED, 216f).plannerRows >= 1)
    println("PASS: three variants, section visibility, vertical capacity")
}
