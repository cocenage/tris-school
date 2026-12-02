package eu.trisservice.academy.widgets

/** Accessed only under WidgetRuntime's monitor; never persisted across process death. */
internal class WidgetSessionGate {
    private var generation = 0L
    private var enabled = false

    fun authorize() {
        generation++
        enabled = true
    }

    fun revoke() {
        generation++
        enabled = false
    }

    fun ticket(): Long? = if (enabled) generation else null
    fun accepts(ticket: Long): Boolean = enabled && generation == ticket
}
