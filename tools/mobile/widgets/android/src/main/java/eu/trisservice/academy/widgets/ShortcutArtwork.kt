package eu.trisservice.academy.widgets

import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.RectF
import android.graphics.drawable.Icon
import com.caverock.androidsvg.SVG

/** Reuse the same design assets as the native widget and site. */
object ShortcutArtwork {
    @JvmStatic fun icon(context: Context, id: String): Icon? = runCatching {
        require(id in setOf("control","coaching","supervisor","admin","search"))
        val source = context.assets.open("tris-design/icons/$id.svg").bufferedReader().use { it.readText() }
        val svg = SVG.getFromString(source)
        val bitmap = Bitmap.createBitmap(96,96,Bitmap.Config.ARGB_8888)
        // The SVGs have an intrinsic 24px viewport. Draw at that size and
        // explicitly scale the canvas so intrinsic dimensions cannot shrink the glyph.
        val canvas = Canvas(bitmap)
        canvas.save()
        canvas.translate(4f,4f)
        canvas.scale(88f/24f,88f/24f)
        svg.renderToCanvas(canvas,RectF(0f,0f,24f,24f))
        canvas.restore()
        // Remove the source glyph's own transparent margin as well.
        var left = 96; var top = 96; var right = -1; var bottom = -1
        for (y in 0 until 96) for (x in 0 until 96) {
            if (android.graphics.Color.alpha(bitmap.getPixel(x,y)) > 8) {
                left = minOf(left,x); top = minOf(top,y)
                right = maxOf(right,x); bottom = maxOf(bottom,y)
            }
        }
        require(right >= left && bottom >= top)
        val crop = Bitmap.createBitmap(bitmap,left,top,right-left+1,bottom-top+1)
        val result = Bitmap.createBitmap(96,96,Bitmap.Config.ARGB_8888)
        val scale = 92f / maxOf(crop.width,crop.height)
        val w = crop.width * scale
        val h = crop.height * scale
        Canvas(result).drawBitmap(crop,null,RectF((96f-w)/2,(96f-h)/2,(96f+w)/2,(96f+h)/2),
            android.graphics.Paint(android.graphics.Paint.ANTI_ALIAS_FLAG or android.graphics.Paint.FILTER_BITMAP_FLAG))
        Icon.createWithBitmap(result)
    }.getOrNull()
}
