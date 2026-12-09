package eu.trisservice.academy.widgets

fun main() {
    listOf("/home", "/home?widget=planner", "/tasks/42", "/shift-plan", "/admin").forEach {
        check(WidgetDestination.allowed(it) == it)
    }
    listOf(null, "https://example.com", "//example.com", "/logout", "/tasks/../logout",
        "/tasks/1?delete=1", "/tasks/0", "/home?widget=other", "/admin?foo=1", "/admin/users").forEach {
        check(WidgetDestination.allowed(it) == null)
    }
    println("Widget destinations smoke passed")
}
