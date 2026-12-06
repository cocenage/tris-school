package eu.trisservice.academy.widgets

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.LinearGradient
import android.graphics.Shader
import android.graphics.RectF
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.provider.Settings
import android.util.LruCache
import android.widget.RemoteViews
import kotlin.math.*

/** Original low-resolution atmospheric art; no Apple assets or background animation service.
 * Frames are played by the launcher, not transmitted for every animation tick.
 * DEV experiment: launcher compatibility and visual quality still require device verification.
 */
internal object WidgetAtmosphereScene {
    private const val FRAMES = 16
    private const val MAX_PIXELS = 18_000
    private val cache = LruCache<String, List<Bitmap>>(3)
    private data class Palette(val top: Int, val bottom: Int, val cloud: Int, val shade: Int)
    private fun rgb(s: String) = Color.parseColor("#" + s)
    private fun palette(scene: String, night: Boolean): Palette {
        val colors = when {
            scene == "dawn" -> listOf("35496B","DB978F","EBC5AE","786C88")
            scene == "sunset" -> listOf("494E78","E09A72","F5BD95","80657F")
            scene == "storm" -> listOf("242C42","56677D","8995A5","293649")
            scene == "rain" && night -> listOf("172438","455567","63768A","293B51")
            scene == "rain" -> listOf("344D66","8096AB","ACBBCB","455A70")
            scene == "fog" && night -> listOf("263444","697987","98A7AE","4A5E70")
            scene == "fog" -> listOf("667F93","A7B9C1","CFD7D8","8599A6")
            scene == "snow" && night -> listOf("23374F","627A92","B1C3D0","40566E")
            scene == "snow" -> listOf("56738F","A1B5CA","DFE7EC","788FA5")
            scene == "night" || night -> listOf("09152F","24446A","657B9C","203959")
            scene == "cloud" -> listOf("426B96","95B3CB","E8EDF2","758FAE")
            else -> listOf("2167B5","8BC2EB","F7FBFF","90BADB")
        }
        return Palette(rgb(colors[0]),rgb(colors[1]),rgb(colors[2]),rgb(colors[3]))
    }
    fun motionEnabled(context: Context): Boolean = runCatching {
        Settings.Global.getFloat(context.contentResolver,Settings.Global.ANIMATOR_DURATION_SCALE,1f) > 0f
    }.getOrDefault(false)

    /** Standard launcher bitmap. The sky is identical to the web artwork;
     * precipitation is rendered on top without moving the widget's content. */
    @Synchronized fun still(context: Context, weather: WidgetWeather, width: Int, height: Int): Bitmap {
        val ratio = (width.coerceAtLeast(1).toFloat() / height.coerceAtLeast(1)).coerceIn(.25f,4f)
        val w = sqrt(120_000f * ratio).toInt().coerceIn(120,600)
        val h = (120_000 / w).coerceIn(120,650)
        val suffix = if (weather.night && weather.scene in setOf("rain","storm","snow","fog","cloud")) "-night" else ""
        val key = "v2:${weather.scene}:$suffix:$w:$h"
        cache.get(key)?.firstOrNull()?.let { return it }
        val approvedRain = weather.scene == "rain" && !weather.night
        val asset = if (approvedRain) "rain-approved.jpg" else "${weather.scene}$suffix.png"
        val sky = runCatching {
            context.assets.open("tris-design/atmosphere-v2/$asset").use {
                requireNotNull(BitmapFactory.decodeStream(it))
            }
        }.getOrElse { return frames(weather,width,height,false).first() }
        val result = Bitmap.createBitmap(w,h,Bitmap.Config.ARGB_8888)
        val canvas = Canvas(result)
        val paint = Paint(Paint.ANTI_ALIAS_FLAG or Paint.FILTER_BITMAP_FLAG)
        val factor = max(w.toFloat()/sky.width,h.toFloat()/sky.height)
        val sw=sky.width*factor; val sh=sky.height*factor
        val left=(w-sw)/2f; val top=(h-sh)*.25f
        canvas.drawBitmap(sky,null,RectF(left,top,left+sw,top+sh),paint)
        sky.recycle()
        if (approvedRain) {
            // Subtle scrim for the existing white text, without adding artificial rain.
            canvas.drawColor(Color.argb(26,12,25,42))
        } else if (weather.scene in setOf("rain","storm","snow")) {
            val snow=weather.scene=="snow"
            val count=if(snow) 52 else if(weather.scene=="storm") 90 else 64
            for (i in 0 until count) {
                val depth=random(i,71)
                val x=random(i,39)*w; val y=random(i,18)*h
                val alpha=(22+depth*94).toInt()
                if(snow) {
                    paint.color=Color.argb(alpha,238,247,255)
                    canvas.drawCircle(x,y,.5f+depth*1.6f,paint)
                } else {
                    val length=(.026f+depth*.060f)*h
                    val dx=length*.23f
                    paint.strokeWidth=.55f+depth*1.05f
                    paint.strokeCap=Paint.Cap.ROUND
                    paint.shader=LinearGradient(x,y,x-dx,y+length,
                        intArrayOf(Color.TRANSPARENT,Color.argb(alpha,219,235,255),Color.TRANSPARENT),
                        floatArrayOf(0f,.78f,1f),Shader.TileMode.CLAMP)
                    canvas.drawLine(x,y,x-dx,y+length,paint)
                    paint.shader=null
                }
            }
        }
        cache.put(key,listOf(result))
        return result
    }

    fun views(context: Context, weather: WidgetWeather, width: Int, height: Int, motion: Boolean): RemoteViews {
        val frames = frames(weather,width,height,motion)
        fun image(bitmap: Bitmap) = RemoteViews(context.packageName,R.layout.tris_weather_frame).apply {
            setImageViewBitmap(R.id.tris_weather_image,bitmap)
        }
        if (!motion) return image(frames.first())
        return RemoteViews(context.packageName,R.layout.tris_weather_flipper).apply {
            for (frame in frames) addView(R.id.tris_weather_frames,image(frame))
        }
    }

    @Synchronized private fun frames(weather: WidgetWeather, width: Int, height: Int, motion: Boolean): List<Bitmap> {
        val ratio = (width.coerceAtLeast(1).toFloat() / height.coerceAtLeast(1)).coerceIn(.25f,4f)
        val w = sqrt(MAX_PIXELS * ratio).toInt().coerceIn(48,260)
        val h = (MAX_PIXELS / w).coerceIn(48,260)
        val key = "${weather.scene}:${weather.night}:$w:$h:$motion"
        cache.get(key)?.let { return it }
        return List(if(motion) FRAMES else 1) { frame ->
            draw(weather,w,h,frame.toFloat()/FRAMES)
        }.also { cache.put(key,it) }
    }

    private fun random(x: Int, y: Int): Float {
        var n = x * 374761393 + y * 668265263
        n = (n xor (n ushr 13)) * 1274126177
        return ((n xor (n ushr 16)) and 0x7fffffff) / 2147483647f
    }
    private fun lerp(a: Float,b: Float,t: Float) = a + (b-a)*t
    private fun smooth(t: Float): Float = t.coerceIn(0f,1f).let { it*it*(3f-2f*it) }
    private fun noise(x: Float,y: Float): Float {
        val ix = floor(x).toInt(); val iy = floor(y).toInt()
        val u = smooth(x-ix); val v = smooth(y-iy)
        return lerp(lerp(random(ix,iy),random(ix+1,iy),u),lerp(random(ix,iy+1),random(ix+1,iy+1),u),v)
    }
    private fun clouds(x: Float,y: Float): Float {
        var result=0f; var amplitude=.52f; var frequency=1f
        repeat(5) {
            result += noise(x*frequency,y*frequency)*amplitude
            frequency*=2.02f; amplitude*=.49f
        }
        return result
    }
    private fun mix(a: Int,b: Int,t: Float): Int {
        val s=t.coerceIn(0f,1f)
        return Color.rgb(lerp(Color.red(a).toFloat(),Color.red(b).toFloat(),s).toInt(),
            lerp(Color.green(a).toFloat(),Color.green(b).toFloat(),s).toInt(),
            lerp(Color.blue(a).toFloat(),Color.blue(b).toFloat(),s).toInt())
    }
    private fun draw(weather: WidgetWeather,w: Int,h: Int,phase: Float): Bitmap {
        val scene=weather.scene
        val palette=palette(scene,weather.night)
        val angle=phase*2f*PI.toFloat()
        val dx=sin(angle)*.12f
        val dy=cos(angle)*.04f
        val pixels=IntArray(w*h)
        val glowColor = if(scene=="sun") rgb("FFF6D6") else rgb("FFE0A1")
        val sunColor = rgb("FFF9E8")
        val veil = rgb("101A2B")
        val threshold=when(scene) {
            "cloud" -> .39f; "rain","storm" -> .31f; "snow" -> .40f
            "fog" -> .35f; "sun" -> .61f; "night" -> .62f
            else -> .49f
        }
        for (iy in 0 until h) for (ix in 0 until w) {
            val x=ix.toFloat()/w; val y=iy.toFloat()/h
            var color=mix(palette.top,palette.bottom,y)
            val field=clouds(x*4.2f+8f+dx,y*3.1f+11f+dy)
            val bias=if (scene=="sun" || scene=="night") (y-.45f)*.16f else 0f
            val density=smooth((field+bias-threshold)*4.3f)
            val highlight=smooth((clouds(x*4.2f+7.86f+dx,y*3.1f+10.85f+dy)-.34f)*3.2f)
            val cloud=mix(palette.shade,palette.cloud,highlight)
            color=mix(color,cloud,density*.9f)
            if (scene=="sun" || scene=="dawn" || scene=="sunset") {
                val sy=if(scene=="sun") .14f else .78f
                val distance=((x-.79f)*(x-.79f)+(y-sy)*(y-sy)*1.6f)
                val glow=exp(-distance*19f)*(.35f+.035f*sin(angle))
                color=mix(color,glowColor,glow)
                color=mix(color,sunColor,exp(-distance*310f)*.8f)
            }
            if(scene=="fog") color=mix(color,palette.cloud,(.25f+sin(y*11f+dx)*.10f).coerceIn(0f,1f))
            // A restrained optical veil keeps the existing white typography readable.
            pixels[iy*w+ix]=mix(color,veil,.24f)
        }
        val bitmap=Bitmap.createBitmap(pixels,w,h,Bitmap.Config.ARGB_8888)
        val c=Canvas(bitmap)
        val p=Paint(Paint.ANTI_ALIAS_FLAG)
        if(scene=="night") {
            for(i in 0 until 36) {
                val x=random(i,43)*w; val y=random(i,92)*h*.66f
                p.color=Color.argb((90+random(i,25)*90).toInt(),230,239,255)
                c.drawCircle(x,y,.35f+random(i,35)*.45f,p)
            }
            p.color=Color.rgb(220,230,242)
            c.drawCircle(w*.78f,h*.18f,w*.036f,p)
        }
        if(scene=="rain" || scene=="storm" || scene=="snow") {
            val snow=scene=="snow"
            val count=if(snow) 68 else if(scene=="storm") 105 else 75
            for(i in 0 until count) {
                val depth=random(i,71)
                val speed=if(snow) 1 else if(depth>.5f) 3 else 2
                val y=((random(i,18)+phase*speed)%1f)*h
                val x=((random(i,39)+1f+sin(angle+depth*6f)*.018f)%1f)*w
                p.color=Color.argb((35+depth*100).toInt(),224,238,250)
                if(snow) c.drawCircle(x,y,.45f+depth*1.35f,p)
                else {
                    p.strokeWidth=.35f+depth*.45f
                    c.drawLine(x,y,x-1f-depth*2f,y+4f+depth*8f,p)
                }
            }
        }
        return bitmap
    }
}
