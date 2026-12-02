package eu.trisservice.academy.widgets

import android.content.Context
import androidx.compose.runtime.Composable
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
            GlanceTheme {
                val layout = layoutFor(kind, LocalSize.current.height.value)
                val base = GlanceModifier.fillMaxSize().background(GlanceTheme.colors.surface).padding(12.dp)
                Column(modifier = if (launch != null) base.clickable(actionStartActivity(launch)) else base) {
                    if (layout.focus) Section("Фокус", layout.pulseLines)
                    if (layout.focus && layout.planner) Spacer(GlanceModifier.height(8.dp))
                    if (layout.planner) Section("Планер", layout.plannerRows)
                }
            }
        }
    }
}

/** W.1: a deliberately non-personal empty state until session synchronization is verified. */
@Composable
private fun Section(title: String, capacity: Int) {
    Column(modifier = GlanceModifier.fillMaxWidth()) {
        Text(title, style = TextStyle(color = GlanceTheme.colors.onSurface, fontSize = 18.sp, fontWeight = FontWeight.Medium), maxLines = 1)
        Spacer(GlanceModifier.height(4.dp))
        Text("Откройте Academy", style = TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = 13.sp), maxLines = capacity.coerceAtLeast(1))
    }
}
