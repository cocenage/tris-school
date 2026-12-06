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
        svg.renderToCanvas(Canvas(bitmap),RectF(12f,12f,84f,84f))
        Icon.createWithBitmap(bitmap)
    }.getOrNull()
}
