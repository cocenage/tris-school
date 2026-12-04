package eu.trisservice.academy.widgets

fun main() {
    check(monitorVisual("LIVE") == MonitorVisual("Online", MonitorTone.NORMAL, monitorEyeOpen))
    for (status in listOf("UNKNOWN","SET URL")) {
        check(monitorVisual(status).tone == MonitorTone.UNKNOWN)
        check(monitorVisual(status).eye == monitorEyeOpen)
    }
    for (status in listOf("NO REPLY","HTTP 500","HTTP 403")) {
        check(monitorVisual(status).tone == MonitorTone.ERROR)
        check(monitorVisual(status).eye == monitorEyeClosed)
    }
    check(monitorEyeOpen != monitorEyeClosed)
    check(monitorServerDots.size == 9 && monitorServerDots.all { it.length == 9 })
    for (pattern in listOf(monitorEyeOpen,monitorEyeClosed)) {
        check(pattern.size == 7 && pattern.all { it.length == 13 && it.all { c -> c == '0' || c == '1' } })
    }
    println("PASS: round-dot monitor icon patterns and status mapping")
}
