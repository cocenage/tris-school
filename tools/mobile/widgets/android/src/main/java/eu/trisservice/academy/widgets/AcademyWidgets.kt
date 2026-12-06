package eu.trisservice.academy.widgets

import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.remember
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.layout.ContentScale
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.action.actionParametersOf
import androidx.glance.appwidget.action.actionRunCallback
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.AndroidRemoteViews
import androidx.glance.layout.Box
import androidx.glance.unit.ColorProvider
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.provideContent
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.lazy.LazyColumn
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
                val size = LocalSize.current
                val width = (size.width.value.toInt() - 28).coerceIn(120,600)
                val layout = layoutFor(kind, size.height.value, width)
                val weather = snapshot?.weather?.takeIf { kind == WidgetKind.COMBINED && WidgetRuntime.atmosphereEnabled(context) && it.fresh() }
                val motion = weather != null && WidgetAtmosphereScene.motionEnabled(context)
                val weatherViews = remember(weather?.scene, weather?.night, size, motion) {
                    weather?.let { currentWeather ->
                        runCatching { WidgetAtmosphereScene.views(context,currentWeather,size.width.value.toInt(),size.height.value.toInt(),motion) }
                            .getOrElse { runCatching { WidgetAtmosphereScene.views(context,currentWeather,size.width.value.toInt(),size.height.value.toInt(),false) }.getOrNull() }
                    }
                }
                val atmospheric = weatherViews != null
                val design = remember(context, context.resources.configuration.uiMode, atmospheric) { SiteDesign(context,atmospheric) }
                val destination = if (kind == WidgetKind.PLANNER) WidgetDestination.PLANNER else WidgetDestination.HOME
                val contents: @Composable () -> Unit = {
                    if (snapshot == null) {
                        Column(modifier = GlanceModifier.fillMaxWidth().open(context, destination)) {
                            if (kind != WidgetKind.PLANNER) {
                                Label(if (kind == WidgetKind.FOCUS) "Фокус" else "Фокус + Планер")
                            }
                            Text("Откройте Academy для обновления", style = muted(14), maxLines = 2)
                        }
                    } else {
                        if (layout.dateHeight > 0) {
                            Image(ImageProvider(design.date(snapshot.date,width,layout.dateHeight,weather.takeIf { atmospheric })),
                                listOfNotNull(snapshot.date,weather?.takeIf { atmospheric }?.let { "${it.temperature}°, ${it.condition}" }).joinToString(", "),
                                modifier = GlanceModifier.fillMaxWidth().height(layout.dateHeight.dp).open(context,destination),
                                contentScale = ContentScale.Fit)
                        }
                        if (layout.focus && layout.pulseHeight > 0) {
                            Image(ImageProvider(design.pulse(snapshot.segments,width,layout.pulseHeight)),
                                snapshot.segments.joinToString("") { it.text },
                                modifier = GlanceModifier.fillMaxWidth().height(layout.pulseHeight.dp).open(context,WidgetDestination.HOME),
                                contentScale = ContentScale.Fit)
                        }
                        if (kind == WidgetKind.PLANNER) {
                            StandalonePlanner(context, snapshot, width, design)
                        } else if (kind == WidgetKind.COMBINED) {
                            val placement = combinedPlacement(layout, size.height.value, snapshot.tasks.size + snapshot.events.size)
                            // One bounded Planner child, rather than flattening every row
                            // into the root RemoteViews column (which has a child limit).
                            if (placement.gap > 0) Spacer(GlanceModifier.height(placement.gap.dp))
                            if (placement.plannerHeight > 0) {
                                Column(modifier = GlanceModifier.fillMaxWidth().height(placement.plannerHeight.dp)) {
                                    Planner(context, snapshot, placement.rows, width, design)
                                }
                            }
                        }
                    }
                }
                val surface = GlanceModifier.fillMaxSize()
                    .background(ImageProvider(R.drawable.tris_widget_surface))
                    .appWidgetBackground()
                    .cornerRadius(R.dimen.tris_widget_radius)
                if (weatherViews != null) {
                    Box(modifier = surface) {
                        AndroidRemoteViews(weatherViews, GlanceModifier.fillMaxSize())
                        Column(modifier = GlanceModifier.fillMaxSize().padding(14.dp)) { contents() }
                    }
                } else {
                    Column(modifier = surface.padding(14.dp)) { contents() }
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
    // Direct activity launch preserves the launcher's native open transition.
    // SINGLE_TOP delivers the destination to the existing WebView instead of recreating it.
    intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP)
    return clickable(actionStartActivity(intent))
}

@Composable private fun ink(size: Int, bold: Boolean = false, atmospheric: Boolean = false) =
    TextStyle(color = if (atmospheric) ColorProvider(androidx.compose.ui.graphics.Color.White) else GlanceTheme.colors.onSurface, fontSize = size.sp,
        fontWeight = if (bold) FontWeight.Bold else FontWeight.Medium)
@Composable private fun muted(size: Int, atmospheric: Boolean = false) =
    TextStyle(color = if (atmospheric) ColorProvider(androidx.compose.ui.graphics.Color(0xFFDFE9F4)) else GlanceTheme.colors.onSurfaceVariant, fontSize = size.sp)
@Composable private fun Label(text: String) {
    Text(text, style = ink(15, true), maxLines = 1)
}

@Composable private fun Planner(context: Context, snapshot: WidgetSnapshot, capacity: Int, width: Int, design: SiteDesign) {
    val items = snapshot.tasks + snapshot.events
    Row(modifier = GlanceModifier.fillMaxWidth().height(28.dp).open(context, WidgetDestination.PLANNER),
        verticalAlignment = Alignment.CenterVertically) {
        Text("Планер", modifier = GlanceModifier.defaultWeight(), style = ink(15, true, design.atmospheric), maxLines = 1)
        Text("›", style = muted(20, design.atmospheric), maxLines = 1)
    }
    if (items.isEmpty()) {
        if (capacity > 0) {
            Row(modifier = GlanceModifier.fillMaxWidth().height(50.dp).open(context, WidgetDestination.PLANNER),
                verticalAlignment = Alignment.CenterVertically) {
                Text("Нет запланированных событий", style = muted(13, design.atmospheric), maxLines = 1)
            }
        }
        return
    }
    for (item in items.take(capacity)) {
        PlannerItem(context, item, width, design, snapshot.actionNonce)
    }
}

/** Standalone Planner: no Focus header, no duplicated title, no height-based truncation. */
@Composable private fun StandalonePlanner(context: Context, snapshot: WidgetSnapshot, width: Int, design: SiteDesign) {
    val entries = snapshot.tasks + snapshot.events
    if (entries.isEmpty()) {
        Text("Нет запланированных событий",
            modifier = GlanceModifier.fillMaxWidth().open(context, WidgetDestination.PLANNER),
            style = muted(13), maxLines = 2)
        return
    }
    LazyColumn(modifier = GlanceModifier.fillMaxSize()) {
        items(entries.size) { index ->
            PlannerItem(context, entries[index], width, design, snapshot.actionNonce)
        }
    }
}

@Composable private fun PlannerItem(context: Context, item: WidgetItem, width: Int, design: SiteDesign, nonce: String?) {
    val description = listOfNotNull(item.typeLabel,item.title,item.time,if(item.done==true) "Выполнено" else null).joinToString(", ")
    val destination = item.url ?: WidgetDestination.PLANNER
    if (nonce != null && item.editable && item.taskId != null && item.done != null) {
        val (icon,body) = design.rowParts(item,width,50)
        Row(modifier = GlanceModifier.fillMaxWidth().height(50.dp), verticalAlignment = Alignment.CenterVertically) {
            Image(ImageProvider(icon),if(item.done) "Снять отметку: ${item.title}" else "Выполнить: ${item.title}",
                modifier = GlanceModifier.width(44.dp).height(50.dp).clickable(actionRunCallback<WidgetTaskAction>(
                    actionParametersOf(WidgetTaskAction.NONCE to nonce,WidgetTaskAction.ID to item.taskId,WidgetTaskAction.DONE to item.done))),
                contentScale = ContentScale.Fit)
            Image(ImageProvider(body),description,modifier = GlanceModifier.defaultWeight().height(50.dp).open(context,destination),
                contentScale = ContentScale.Fit)
        }
    } else {
        Image(ImageProvider(design.row(item,width,50)), description,
            modifier = GlanceModifier.fillMaxWidth().height(50.dp).open(context,destination),contentScale = ContentScale.Fit)
    }
}
