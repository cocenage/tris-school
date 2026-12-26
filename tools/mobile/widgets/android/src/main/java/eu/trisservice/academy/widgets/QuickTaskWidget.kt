package eu.trisservice.academy.widgets

import android.content.Context
import android.content.Intent
import androidx.compose.ui.unit.dp
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
import androidx.glance.background
import androidx.glance.layout.Alignment
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.padding
import androidx.glance.layout.width
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import androidx.glance.text.FontWeight

class QuickTaskReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = QuickTaskWidget()
}

class QuickTaskWidget : GlanceAppWidget() {
    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val intent = Intent(context, QuickTaskActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
        provideContent {
            GlanceTheme {
                Column(GlanceModifier.fillMaxSize().background(GlanceTheme.colors.widgetBackground)
                    .appWidgetBackground().cornerRadius(R.dimen.tris_widget_radius).padding(14.dp),
                    verticalAlignment = Alignment.CenterVertically) {
                    Row(GlanceModifier.fillMaxWidth().clickable(actionStartActivity(intent)),
                        verticalAlignment = Alignment.CenterVertically) {
                        Text("Новая задача…", GlanceModifier.defaultWeight(),
                            style = TextStyle(color = GlanceTheme.colors.onSurfaceVariant), maxLines = 1)
                        Spacer(GlanceModifier.width(8.dp))
                        Text("Отправить", GlanceModifier,
                            style = TextStyle(color = GlanceTheme.colors.primary, fontWeight = FontWeight.Bold))
                    }
                }
            }
        }
    }
}
