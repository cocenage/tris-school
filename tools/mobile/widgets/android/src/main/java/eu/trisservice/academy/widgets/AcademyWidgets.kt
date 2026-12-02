package eu.trisservice.academy.widgets

import android.content.Context
import android.content.Intent
import android.net.Uri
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
import androidx.glance.layout.Alignment
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.width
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
        provideContent {
            val snapshot = WidgetRuntime.snapshot.collectAsState().value
            GlanceTheme {
                val layout = layoutFor(kind, LocalSize.current.height.value)
                val destination = if (kind == WidgetKind.PLANNER) WidgetDestination.PLANNER else WidgetDestination.HOME
                Column(modifier = GlanceModifier.fillMaxSize().background(GlanceTheme.colors.surface).padding(14.dp)) {
                    if (snapshot == null) {
                        Column(modifier = GlanceModifier.fillMaxWidth().open(context, destination)) {
                            Label(when (kind) {
                                WidgetKind.FOCUS -> "Фокус"
                                WidgetKind.PLANNER -> "Планер"
                                WidgetKind.COMBINED -> "Фокус + Планер"
                            })
                            Text("Откройте Academy для обновления", style = muted(14), maxLines = 2)
                        }
                    } else {
                        DateHeader(context, snapshot.date, destination)
                        if (layout.focus) {
                            Column(modifier = GlanceModifier.fillMaxWidth().open(context, WidgetDestination.HOME)) {
                                if (snapshot.greeting.isNotBlank()) Text(snapshot.greeting, style = ink(18, true), maxLines = 1)
                                if (snapshot.pulse.isNotBlank()) Text(snapshot.pulse, style = muted(16), maxLines = layout.pulseLines.coerceAtLeast(1))
                            }
                        }
                        if (layout.focus && layout.planner) Spacer(GlanceModifier.height(6.dp))
                        if (layout.planner) Planner(context, snapshot, layout.plannerRows)
                    }
                }
            }
        }
    }
}

private fun GlanceModifier.open(context: Context, path: String): GlanceModifier {
    val target = WidgetDestination.allowed(path) ?: return this
    val intent = context.packageManager.getLaunchIntentForPackage(context.packageName) ?: return this
    intent.action = WidgetDestination.ACTION
    intent.data = Uri.Builder().scheme("tris-widget").authority("open").appendQueryParameter("path", target).build()
    intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
    return clickable(actionStartActivity(intent))
}

@Composable private fun ink(size: Int, bold: Boolean = false) =
    TextStyle(color = GlanceTheme.colors.onSurface, fontSize = size.sp,
        fontWeight = if (bold) FontWeight.Bold else FontWeight.Medium)
@Composable private fun muted(size: Int) =
    TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = size.sp)
@Composable private fun Label(text: String) {
    Text(text, style = ink(15, true), maxLines = 1)
}

@Composable private fun DateHeader(context: Context, date: String, destination: String) {
    val locale = java.util.Locale("ru")
    val parsed = runCatching { java.text.SimpleDateFormat("yyyy-MM-dd", java.util.Locale.US).parse(date) }.getOrNull()
    val month = parsed?.let { java.text.SimpleDateFormat("LLLL", locale).format(it) } ?: ""
    val weekday = parsed?.let { java.text.SimpleDateFormat("EEEE", locale).format(it) } ?: ""
    Row(modifier = GlanceModifier.fillMaxWidth().open(context, destination), verticalAlignment = Alignment.CenterVertically) {
        Text(date.takeLast(2), style = ink(46, true), maxLines = 1)
        Spacer(GlanceModifier.width(10.dp))
        Column {
            Text(month, style = ink(17, true), maxLines = 1)
            Text(weekday, style = muted(13), maxLines = 1)
        }
    }
}

@Composable private fun Planner(context: Context, snapshot: WidgetSnapshot, capacity: Int) {
    val items = snapshot.tasks + snapshot.events
    Row(modifier = GlanceModifier.fillMaxWidth().open(context, WidgetDestination.PLANNER),
        verticalAlignment = Alignment.CenterVertically) {
        Text("Планер", modifier = GlanceModifier.defaultWeight(), style = ink(15, true), maxLines = 1)
        Text("›", style = muted(20), maxLines = 1)
    }
    if (items.isEmpty()) {
        if (capacity > 0) Text("Нет запланированных событий", style = muted(13), maxLines = 1)
        return
    }
    for (item in items.take(capacity)) {
        Row(modifier = GlanceModifier.fillMaxWidth().padding(vertical = 3.dp).open(context, item.url ?: WidgetDestination.PLANNER),
            verticalAlignment = Alignment.CenterVertically) {
            Text(if (item.done == true) "✓" else if (item.overdue) "!" else "○",
                style = if (item.done == true) muted(17) else ink(17), maxLines = 1)
            Spacer(GlanceModifier.width(8.dp))
            Column(modifier = GlanceModifier.defaultWeight()) {
                Text(item.typeLabel ?: item.title, style = if (item.done == true) muted(13) else ink(13, true), maxLines = 1)
                if (item.typeLabel != null) Text(item.title, style = muted(12), maxLines = 1)
            }
            if (item.time != null) Text(item.time, style = muted(12), maxLines = 1)
        }
    }
}
