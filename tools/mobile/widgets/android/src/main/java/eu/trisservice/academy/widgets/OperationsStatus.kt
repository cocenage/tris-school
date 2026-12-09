package eu.trisservice.academy.widgets

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.LocalSize
import androidx.glance.action.ActionParameters
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.ActionCallback
import androidx.glance.appwidget.action.actionRunCallback
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.provideContent
import androidx.glance.ImageProvider
import androidx.glance.background
import androidx.glance.layout.*
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

internal data class OperationsStatus(
    val checkedAt: Long, val state: String, val summaries: Int, val oks: Int,
    val opening: String, val bots: List<String>, val coverage: Boolean
) {
    companion object {
        fun read(data: JSONObject): OperationsStatus {
            val checked = data.getLong("checked_at")
            require(checked > 0 && checked < System.currentTimeMillis() / 1000 + 300)
            val state = data.getString("state")
            require(state in listOf("ok", "warning", "incident"))
            val bots = data.getJSONObject("bots")
            return OperationsStatus(checked, state, data.getInt("summary_problems").coerceAtLeast(0),
                data.getInt("oks_problems").coerceAtLeast(0), data.getString("opening"),
                listOf("work", "analytics", "scheduled").map { bots.optString(it,"unknown") },
                data.getBoolean("coverage_complete"))
        }
    }
    fun fresh(): Boolean = System.currentTimeMillis() / 1000 - checkedAt in -300L..1200L
}

class OperationsStatusReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = OperationsStatusWidget()
    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        WidgetSyncWorker.refreshSoon(context)
    }
}

class OperationsRefresh : ActionCallback {
    override suspend fun onAction(context: Context, glanceId: GlanceId, parameters: ActionParameters) {
        WidgetSyncWorker.refreshSoon(context)
    }
}

internal class OperationsStatusWidget : GlanceAppWidget() {
    override val sizeMode = SizeMode.Exact
    override suspend fun provideGlance(context: Context, id: GlanceId) {
        provideContent {
            val data = WidgetRuntime.snapshot.collectAsState().value?.operations
            val current = data?.takeIf { it.fresh() }
            GlanceTheme {
                val tall = LocalSize.current.height.value >= 220
                val dark = (context.resources.configuration.uiMode and 0x30) == 0x20
                val tone = ColorProvider(when (current?.state) {
                    "ok" -> Color(if (dark) 0xFF86EFAC else 0xFF166534)
                    "incident" -> Color(if (dark) 0xFFFCA5A5 else 0xFFB91C1C)
                    else -> Color(if (dark) 0xFFFDE68A else 0xFF92400E)
                })
                val surface = GlanceModifier.fillMaxSize()
                    .background(ImageProvider(R.drawable.tris_widget_surface))
                    .appWidgetBackground().cornerRadius(R.dimen.tris_widget_radius).padding(14.dp)
                Column(modifier = surface) {
                    Row(modifier = GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                        Text("TRIS Status", modifier = GlanceModifier.defaultWeight()
                            .open(context, if (current == null) WidgetDestination.HOME else WidgetDestination.OPERATIONS),
                            style = TextStyle(color = GlanceTheme.colors.onSurface, fontSize = 14.sp, fontWeight = FontWeight.Bold))
                        Text("↻", modifier = GlanceModifier.clickable(actionRunCallback<OperationsRefresh>()).padding(8.dp),
                            style = TextStyle(color = GlanceTheme.colors.onSurface, fontSize = 18.sp))
                    }
                    val headline = when (current?.state) {
                        "ok" -> "Нет выявленных сбоев"
                        "incident" -> "Сбой доставки"
                        "warning" -> "Требуется проверка"
                        else -> "Нет актуальных данных"
                    }
                    Text(headline, modifier = GlanceModifier.fillMaxWidth()
                        .open(context, if (current == null) WidgetDestination.HOME else WidgetDestination.OPERATIONS),
                        style = TextStyle(color = tone, fontWeight = FontWeight.Bold, fontSize = 19.sp), maxLines = 1)
                    if (current == null) {
                        Small("Откройте Academy · доступ для админа")
                    } else {
                        Spacer(GlanceModifier.height(5.dp))
                        Row(modifier = GlanceModifier.fillMaxWidth().open(context, WidgetDestination.OPERATIONS)) {
                            Text("Сводки: " + current.summaries, modifier = GlanceModifier.defaultWeight(),
                                style = TextStyle(color = if (current.summaries > 0) tone else GlanceTheme.colors.onSurface, fontSize = 15.sp))
                            Text("ОКС: " + current.oks, style = TextStyle(color = if (current.oks > 0) tone else GlanceTheme.colors.onSurface, fontSize = 15.sp))
                        }
                        if (tall) {
                            Small("Открытие: " + when(current.opening) {
                                "complete" -> "отмечено"
                                "incomplete" -> "не заполнено"
                                "upcoming" -> "ожидается"
                                "not_planned" -> "не запланировано"
                                else -> "неизвестно"
                            })
                            listOf("Work", "Analytics", "Scheduled").forEachIndexed { index, name ->
                                Small(name + ": " + when(current.bots[index]) {
                                    "working" -> "работает"
                                    "partially_degraded" -> "нестабильно"
                                    "unavailable" -> "недоступен"
                                    else -> "нет данных"
                                })
                            }
                            if (!current.coverage) Small("Журнал: неполные данные")
                        }
                        val time = SimpleDateFormat("dd.MM HH:mm", Locale.US).apply {
                            timeZone = TimeZone.getTimeZone("Europe/Rome")
                        }.format(Date(current.checkedAt * 1000))
                        Small("Проверено " + time + " · IT")
                    }
                }
            }
        }
    }
}
@Composable private fun Small(value: String) {
    Text(value, style = TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = 12.sp), maxLines = 1)
}
