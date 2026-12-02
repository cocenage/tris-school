package eu.trisservice.academy.widgets

fun main() {
    val gate = WidgetSessionGate()
    check(gate.ticket() == null)
    gate.authorize()
    val first = requireNotNull(gate.ticket())
    check(gate.accepts(first))
    gate.revoke()
    check(!gate.accepts(first))
    check(gate.ticket() == null)
    gate.authorize()
    val second = requireNotNull(gate.ticket())
    check(second != first && gate.accepts(second))
    gate.authorize()
    check(!gate.accepts(second))
    check(WidgetSessionGate().ticket() == null)
    println("Widget session gate smoke passed")
}
