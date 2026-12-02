package eu.trisservice.academy.widgets

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.provideContent
import androidx.glance.background
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle

class FocusReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = AcademyWidget(WidgetKind.FOCUS)
}
class PlannerReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = AcademyWidget(WidgetKind.PLANNER)
}
class CombinedReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = AcademyWidget(WidgetKind.COMBINED)
}

internal class AcademyWidget(private val kind: WidgetKind) : GlanceAppWidget() {
    override val sizeMode = SizeMode.Exact
    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val launch = context.packageManager.getLaunchIntentForPackage(context.packageName)
        provideContent {
            val snapshot = WidgetRuntime.snapshot.collectAsState().value
            GlanceTheme {
                val layout = layoutFor(kind, LocalSize.current.height.value)
                val base = GlanceModifier.fillMaxSize().background(GlanceTheme.colors.surface).padding(12.dp)
                Column(modifier = if (launch != null) base.clickable(actionStartActivity(launch)) else base) {
                    if (snapshot == null) {
                        Heading(when (kind) {
                            WidgetKind.FOCUS -> "Фокус"
                            WidgetKind.PLANNER -> "Планер"
                            WidgetKind.COMBINED -> "Фокус + Планер"
                        })
                        Spacer(GlanceModifier.height(4.dp))
                        Body("Откройте Academy для обновления", 2)
                    } else {
                        Heading(formatDate(snapshot.date))
                        Spacer(GlanceModifier.height(4.dp))
                        if (layout.focus) Body(snapshot.pulse, layout.pulseLines)
                        if (layout.focus && layout.planner) Spacer(GlanceModifier.height(8.dp))
                        if (layout.planner) Planner(snapshot, layout.plannerRows)
                    }
                }
            }
        }
    }
}
private fun formatDate(date: String): String = runCatching {
    val parsed = java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.US).parse(date)
    java.text.SimpleDateFormat("d MMMM", java.util.Locale("ru")).format(requireNotNull(parsed))
}.getOrDefault(date)

@Composable private fun Heading(text: String) {
    Text(text, style = TextStyle(color = GlanceTheme.colors.onSurface, fontSize = 24.sp, fontWeight = FontWeight.Medium), maxLines = 1)
}
@Composable private fun Body(text: String, lines: Int) {
    Text(text, style = TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = 14.sp), maxLines = lines.coerceAtLeast(1))
}
@Composable private fun Planner(snapshot: WidgetSnapshot, capacity: Int) {
    val items = snapshot.tasks + snapshot.events
    if (items.isEmpty()) {
        Body("Нет запланированных событий", 2)
    } else {
        for (item in items.take(capacity.coerceAtMost(8))) {
            Row(modifier = GlanceModifier.fillMaxWidth().padding(vertical = 3.dp)) {
                val prefix = if (item.done == true) "✓  " else ""
                Text(prefix + item.title, modifier = GlanceModifier.defaultWeight(),
                    style = TextStyle(color = if (item.done == true) GlanceTheme.colors.onSurfaceVariant else GlanceTheme.colors.onSurface, fontSize = 13.sp), maxLines = 1)
                if (item.time != null) Text(item.time, style = TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = 12.sp), maxLines = 1)
            }
        }
        if (items.size > capacity.coerceAtMost(8)) Body("Ещё в Academy", 1)
    }
}
