package eu.trisservice.academy.widgets

internal enum class MonitorTone { NORMAL, UNKNOWN, ERROR }
internal data class MonitorVisual(val title: String, val tone: MonitorTone, val eye: List<String>)

internal val monitorServerDots = listOf(
    "111111111","100000001","100001011","111111111",
    "000000000","111111111","100000001","100001011","111111111"
)
internal val monitorEyeOpen = listOf(
    "0000111110000","0011000001100","0100011100010",
    "1000111110001","0100011100010","0011000001100","0000111110000"
)
internal val monitorEyeClosed = listOf(
    "0000000000000","0000000000000","1000000000001",
    "0110000000110","0001111111000","0000000000000","0000000000000"
)

internal fun monitorVisual(status: String): MonitorVisual = when(status) {
    "LIVE" -> MonitorVisual("Online", MonitorTone.NORMAL, monitorEyeOpen)
    "UNKNOWN", "SET URL" -> MonitorVisual("Unknown", MonitorTone.UNKNOWN, monitorEyeOpen)
    else -> MonitorVisual("Offline", MonitorTone.ERROR, monitorEyeClosed)
}
