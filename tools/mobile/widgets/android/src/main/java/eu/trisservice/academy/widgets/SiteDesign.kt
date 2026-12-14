package eu.trisservice.academy.widgets

import android.content.Context
import android.content.res.Configuration
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Typeface
import android.os.Build
import android.text.Layout
import android.text.SpannableStringBuilder
import android.text.StaticLayout
import android.text.TextPaint
import android.text.TextUtils
import android.text.style.ForegroundColorSpan
import android.text.style.MetricAffectingSpan
import android.text.style.ReplacementSpan
import android.graphics.RectF
import android.text.Spanned
import com.caverock.androidsvg.SVG
import org.json.JSONObject
import java.util.Locale
import kotlin.math.roundToInt

/** Native drawing of exported site resources; no WebView or network in the renderer. */
internal class SiteDesign(private val context: Context, val atmospheric: Boolean = false) {
    private val tokens = JSONObject(context.assets.open("tris-design/tokens.json").bufferedReader().use { it.readText() })
    private val dark = (context.resources.configuration.uiMode and Configuration.UI_MODE_NIGHT_MASK) == Configuration.UI_MODE_NIGHT_YES
    val ink = if (atmospheric) Color.WHITE else if (dark) Color.rgb(244,244,244) else Color.parseColor(tokens.getString("ink"))
    val muted = if (atmospheric) Color.rgb(223,233,244) else if (dark) Color.rgb(174,174,174) else Color.parseColor(tokens.getString("muted"))
    val background = if (dark) Color.rgb(28,28,30) else Color.parseColor(tokens.getString("background"))
    private val done = if (atmospheric) Color.rgb(174,194,214) else if (dark) Color.rgb(143,143,143) else Color.rgb(165,165,165)
    private val scale = context.resources.displayMetrics.density.coerceIn(1f, 1.5f)
    private val font = HashMap<Int, Typeface>()
    private fun face(weight: Int): Typeface = font.getOrPut(weight) {
        if (Build.VERSION.SDK_INT >= 26) {
            Typeface.Builder(context.assets, "tris-design/manrope.ttf")
                .setFontVariationSettings("'wght' $weight").build()
        } else Typeface.createFromAsset(context.assets, "tris-design/manrope.ttf")
    }

    private fun paint(size: Float, color: Int, weight: Int) = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
        textSize = size * scale
        this.color = color
        typeface = face(weight)
        if (atmospheric) setShadowLayer(1.4f*scale,0f,.65f*scale,Color.argb(150,0,0,0))
    }

    private fun bitmap(width: Int, height: Int): Bitmap =
        Bitmap.createBitmap((width.coerceIn(1, 600) * scale).roundToInt(),
            (height.coerceIn(1, 600) * scale).roundToInt(), Bitmap.Config.ARGB_8888)

    private fun Canvas.line(text: String, x: Float, top: Float, size: Float, color: Int, weight: Int, right: Boolean = false, maxWidth: Float? = null) {
        val p = paint(size, color, weight)
        p.textAlign = if (right) Paint.Align.RIGHT else Paint.Align.LEFT
        val safe = if (maxWidth == null) text else TextUtils.ellipsize(text, p, (maxWidth * scale).coerceAtLeast(1f), TextUtils.TruncateAt.END).toString()
        drawText(safe, x * scale, top * scale - p.ascent(), p)
    }

    fun date(date: String, width: Int, height: Int): Bitmap {
        val b = bitmap(width, height)
        val canvas = Canvas(b)
        val parsed = java.text.SimpleDateFormat("yyyy-MM-dd", Locale.US).parse(date)
        val ru = Locale("ru")
        val month = parsed?.let { java.text.SimpleDateFormat("LLLL", ru).format(it) }.orEmpty()
        val weekday = parsed?.let { java.text.SimpleDateFormat("EEEE", ru).format(it) }.orEmpty()
        val max = tokens.getInt("dateSize").toFloat()
        canvas.line(date.takeLast(2), 0f, 0f, minOf(max, height * .88f), ink, tokens.getInt("dateWeight"))
        val metaSize = 21f
        val metaWeight = 600
        val metaLineHeight = metaSize * 1.2f
        val metaTop = (height - metaLineHeight * 2f).coerceAtLeast(0f) / 2f
        val monthColor = if (atmospheric) Color.WHITE else if (dark) Color.rgb(174,174,174) else Color.rgb(133,133,133)
        val weekdayColor = if (atmospheric) muted else if (dark) Color.rgb(133,133,133) else Color.rgb(181,181,181)
        canvas.line(month.replaceFirstChar { it.titlecase(ru) }, width.toFloat(), metaTop, metaSize, monthColor, metaWeight, true)
        canvas.line(weekday.replaceFirstChar { it.titlecase(ru) }, width.toFloat(), metaTop + metaLineHeight, metaSize, weekdayColor, metaWeight, true)
        return b
    }

    fun pulseSize(width: Int): Float = (width * .072f).coerceIn(tokens.getInt("pulseMin").toFloat(), tokens.getInt("pulseMax").toFloat())
    fun pulseLineHeight(width: Int): Int = (pulseSize(width) * tokens.getDouble("pulseLineHeight")).roundToInt()

    fun pulse(segments: List<WidgetSegment>, width: Int, height: Int): Bitmap {
        val b = bitmap(width,height)
        val size = pulseSize(width)
        val regular = tokens.getInt("pulseWeight")
        val accent = tokens.getInt("pulseAccentWeight")
        val text = SpannableStringBuilder()
        for (segment in segments) {
            if (segment.text.isEmpty()) continue
            val start = text.length
            val iconKey = if (segment.accent) pulseIconKey(segment.icon) else null
            val artwork = iconKey?.let { runCatching { pulseSvg(it) }.getOrNull() }
            if (artwork != null) {
                val iconStart = text.length
                text.append('\uFFFC')
                text.setSpan(PulseIconSpan(artwork), iconStart, text.length, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
                // Keep the icon attached to the following accent rather than leaving it at the line end.
                text.append('\u2060')
            }
            text.append(segment.text)
            if (segment.accent) {
                text.setSpan(ForegroundColorSpan(ink),start,text.length,Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
                val typeface = face(accent)
                text.setSpan(object : MetricAffectingSpan() {
                    override fun updateDrawState(tp: TextPaint) { tp.typeface = typeface }
                    override fun updateMeasureState(tp: TextPaint) { tp.typeface = typeface }
                },start,text.length,Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
            }
        }
        val textPaint = paint(size,muted,regular)
        var lines = (height / pulseLineHeight(width)).coerceAtLeast(1)
        fun measure(maxLines: Int) = StaticLayout.Builder.obtain(text,0,text.length,textPaint,b.width)
            .setAlignment(Layout.Alignment.ALIGN_NORMAL).setIncludePad(false)
            .setLineSpacing(0f,tokens.getDouble("pulseLineHeight").toFloat())
            .setEllipsize(TextUtils.TruncateAt.END).setMaxLines(maxLines).build()
        var layout = measure(lines)
        // The font's actual metrics, including spacing and accent weights, can
        // exceed the estimated height. Only render fully visible lines.
        while (layout.height > b.height && lines > 1) {
            layout = measure(--lines)
        }
        if (layout.height <= b.height) layout.draw(Canvas(b))
        return b
    }

    // The exported artwork and em-based metrics are shared with the web Pulse.
    // Unknown server icons are omitted rather than replaced with misleading symbols.
    private fun pulseIconKey(icon: String?): String? = when (icon) {
        "task", "control" -> "done"
        "request" -> "general"
        "sun" -> "day_off"
        "calendar", "day_off", "vacation", "inventory", "finance",
        "birthday", "anniversary", "holiday", "strike", "peak" -> icon
        else -> null
    }

    private val pulseIcons = HashMap<String, SVG>()
    private fun pulseSvg(key: String): SVG = pulseIcons.getOrPut(key) {
        val source = context.assets.open("tris-design/icons/$key.svg").bufferedReader().use { it.readText() }
        SVG.getFromString(if (dark || atmospheric) source.replace("#222", "#E5E5E5").replace("#B5B5B5", "#777777") else source)
    }

    private inner class PulseIconSpan(private val svg: SVG) : ReplacementSpan() {
        private fun size(paint: Paint) = paint.textSize * tokens.optDouble("pulseIconSize", 1.1).toFloat()
        private fun baselineOffset(paint: Paint) = -paint.textSize * tokens.optDouble("pulseIconBaseline", -.18).toFloat()

        override fun getSize(paint: Paint, text: CharSequence, start: Int, end: Int, fm: Paint.FontMetricsInt?): Int {
            val side = size(paint)
            val baselineBottom = baselineOffset(paint)
            if (fm != null) {
                val original = paint.fontMetricsInt
                fm.ascent = minOf(original.ascent, kotlin.math.floor(baselineBottom - side).toInt())
                fm.descent = maxOf(original.descent, kotlin.math.ceil(baselineBottom).toInt())
                fm.top = minOf(original.top, fm.ascent)
                fm.bottom = maxOf(original.bottom, fm.descent)
            }
            return kotlin.math.ceil(side + paint.textSize * tokens.optDouble("pulseIconGap", .12).toFloat()).toInt()
        }

        override fun draw(canvas: Canvas, text: CharSequence, start: Int, end: Int, x: Float, top: Int, y: Int, bottom: Int, paint: Paint) {
            val side = size(paint)
            val lower = y + baselineOffset(paint)
            svg.renderToCanvas(canvas, RectF(x, lower - side, x + side, lower))
        }
    }

    private fun icon(canvas: Canvas, name: String, x: Float, y: Float, faded: Boolean) {
        val supported = setOf("general","done","cleaning","control","coaching","antigoccia","inventory","shift_plan",
            "vacation","day_off","calendar","finance","birthday","anniversary","holiday","strike","peak")
        val key = if (name in supported) name else "general"
        val svgText = context.assets.open("tris-design/icons/$key.svg").bufferedReader().use { it.readText() }
            .let { if (dark || atmospheric) it.replace("#222","#E5E5E5").replace("#B5B5B5","#777777") else it }
        val svg = SVG.getFromString(svgText)
        canvas.save()
        canvas.translate(x*scale,y*scale)
        canvas.scale(scale,scale)
        if (faded) canvas.saveLayerAlpha(0f,0f,24f,24f,130)
        svg.renderToCanvas(canvas, android.graphics.RectF(0f,0f,21f,21f))
        if (faded) canvas.restore()
        canvas.restore()
    }

    fun row(item: WidgetItem, width: Int, height: Int): Bitmap {
        val b = bitmap(width,height)
        val canvas = Canvas(b)
        icon(canvas, if (item.done == true) "done" else item.kind, 11f, (height-21)/2f,item.done == true)
        val primary = if (item.done == true) done else ink
        val secondary = if (item.done == true) done else muted
        val right = width.toFloat() - 3
        val timeWidth = if (item.time != null) 50f else 4f
        val available = (width-47f-timeWidth).coerceAtLeast(1f)
        if (item.typeLabel != null) {
            canvas.line(item.typeLabel,44f,5f,15f,primary,600,maxWidth=available)
            canvas.line(item.title,44f,25f,13f,secondary,400,maxWidth=available)
        } else canvas.line(item.title,44f,13f,15f,primary,500,maxWidth=available)
        item.time?.let { canvas.line(it,right,13f,13f,secondary,400,true) }
        val p = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            color = if (atmospheric) Color.argb(75,255,255,255) else if (dark) Color.rgb(70,70,70) else Color.rgb(217,217,217)
            strokeWidth = scale
            pathEffect = android.graphics.DashPathEffect(floatArrayOf(3*scale,3*scale),0f)
        }
        canvas.drawLine(0f,b.height-1f,b.width.toFloat(),b.height-1f,p)
        return b
    }
    fun rowParts(item: WidgetItem,width: Int,height: Int): Pair<Bitmap,Bitmap> {
        val b = row(item,width,height)
        val split = (44f * scale).roundToInt().coerceIn(1,b.width-1)
        return Bitmap.createBitmap(b,0,0,split,b.height) to
            Bitmap.createBitmap(b,split,0,b.width-split,b.height)
    }
}
