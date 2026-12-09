package eu.trisservice.academy.widgets

/** Only existing read-only destinations. Laravel still enforces access after navigation. */
object WidgetDestination {
    const val HOME = "/home"
    const val OPERATIONS = "/admin"
    const val PLANNER = "/home?widget=planner"
    const val ACTION = "eu.trisservice.academy.dev.OPEN_WIDGET"

    @JvmStatic fun allowed(path: String?): String? = path?.takeIf {
        it == HOME || it == OPERATIONS || it == PLANNER || it == "/shift-plan" ||
            it.matches(Regex("/tasks/[1-9][0-9]{0,17}"))
    }
}
