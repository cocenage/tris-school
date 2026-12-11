package eu.trisservice.academy.widgets

import android.graphics.Bitmap
import android.graphics.Color
import kotlin.math.*

/** Same scalar field and seeded precipitation as the menu's Metamorphosis.
 * The launcher receives one bounded bitmap, not per-frame widget updates. */
internal object Metamorphosis {
    private const val W = 192
    private const val H = 256
    private val colors = mapOf(
        "rain" to "071449 103aaf 1475df 21c7ec b4f4ff",
        "snow" to "344c9c 7290db a7bced dbeaff fffaff",
        "storm" to "0b1039 25236c 4833aa 8364d6 e0a7f3",
        "wind" to "13396e 205caa 428abd 7ed3df c8f1f0",
        "sun" to "d76e21 ff982b ffc43a ffe596 fff4d8",
        "cloud" to "344c75 597ca8 91b0cd b8d2e8 e2e8ef",
        "fog" to "63708e 899ab0 b3c2d0 d0dbe4 efedf0",
        "dawn" to "615d9e a087c5 efabb7 ffc292 ffe4b9",
        "sunset" to "49265e 96366e de5651 ff943a ffda72",
        "night" to "070c28 101b48 23356f 44518f 8088ba"
    ).mapValues { (_, v) -> v.split(' ').map { Color.parseColor("#"+it) } }
    private data class Drop(val x:Double,val y:Double,val r:Double,val p:Double,val s:Double)
    private fun smooth(v:Double):Double { val x=v.coerceIn(0.0,1.0);return x*x*(3-2*x) }
    private fun sq(v:Double)=v*v

    fun render(weather:WidgetWeather,width:Int,height:Int):Bitmap {
        val scene=weather.scene
        val wet=scene=="rain"||scene=="storm"
        val snow=scene=="snow"
        val f=weather.intensity.coerceIn(0,100)/100.0
        val effects=DoubleArray(W*H)
        val warp=DoubleArray(W*H)
        val liquid=scene=="rain"||snow
        var seed=414L
        fun rnd():Double {
            seed=(seed*1664525L+1013904223L) and 0xffffffffL
            return seed/4294967296.0
        }
        val drops=MutableList(160){Drop(rnd(),rnd(),rnd(),rnd()*6.283,rnd())}
        // Match the web prototype's seeded sequence, including its grain texture.
        repeat(192*192*2){rnd()}
        repeat(600){drops.add(Drop(rnd(),rnd(),rnd(),rnd()*6.283,rnd()))}
        // Same initial phase as the interactive preview. Size and density are
        // independent: even a downpour keeps small, gradient-only droplets.
        if(liquid) {
            val count=(f*(if(snow)750 else 590)).roundToInt()
            for(i in 0 until count){
                val p=drops[i]
                val r=(.65+p.r*1.25)*.55*(if(snow)1.25 else 1.0)
                val yy=(p.y-.06)*H
                val xx=((p.x+(if(snow).034 else .006)*sin(p.p)+10)%1)*W
                val pulse=1+.22*sin(p.p)
                val rx=r*pulse
                val ry=r*(if(snow)1.25 else 2.9+p.s*2.7)/pulse
                for(y in max(0,floor(yy-ry*3.1).toInt()) until min(H,ceil(yy+ry*2).toInt())){
                    val dy=(y-yy)/ry
                    val center=xx+sin(dy*.95+p.p)*rx*(if(snow).4 else .18)
                    for(x in max(0,floor(center-rx*2.2).toInt()) until min(W,ceil(center+rx*2.2).toInt())){
                        val dx=(x-center)/rx
                        val k=y*W+x
                        val dist=dx*dx+dy*dy
                        if(snow){
                            val bloom=exp(-dist*1.25)
                            val shadow=exp(-(sq(dx+.2)+sq(dy+.2))*.85)
                            val glint=exp(-(sq(dx-.25)+sq(dy-.3))*3.1)
                            effects[k]+=bloom*.20-shadow*.11+glint*.25
                            warp[k]+=bloom*.08
                        }else{
                            val body=exp(-dist*1.45)
                            val edge=exp(-sq(sqrt(dist)-.8)*10)*exp(-dist*.40)
                            val shade=exp(-(sq(dx+.3)+sq(dy+.28))*1.6)
                            val tail=if(dy<0)exp(-dx*dx*4+dy*1.6) else 0.0
                            effects[k]+=edge*.24-body*.24-shade*.12+tail*.06
                            warp[k]+=body*.18
                        }
                    }
                }
            }
        }else if(wet) {
            val count=(f*(if(snow)76 else 64)).roundToInt()
            for(i in 0 until count){
                val p=drops[i]
                val r=(3+p.r*6.5)*.4*(if(snow)1.12 else 1.0)
                val yy=(p.y-.17)*H
                val xx=(p.x+.035*sin(p.p)+.013*sin(yy*.04+p.p))*W
                val pulse=1+.22*sin(p.p)
                val rx=r*pulse
                val ry=r*(if(snow)1.1 else 1.75+p.s*.9)/pulse
                val tail=if(snow)0.0 else ry*(2.5+p.s*3)
                for(y in max(0,floor(yy-tail-ry*2).toInt()) until min(H,ceil(yy+ry*2).toInt())){
                    val dy=(y-yy)/ry
                    val center=xx+(if(wet)sin(dy*.7+p.p)*rx*.24 else 0.0)
                    for(x in max(0,floor(center-rx*2).toInt()) until min(W,ceil(center+rx*2).toInt())){
                        val dx=(x-center)/rx
                        val body=exp(-(dx*dx+dy*dy)*1.25)
                        effects[y*W+x]+=if(wet){
                            val trail=if(dy<0)exp(-dx*dx*(2.4+abs(dy)*.8))*exp(dy/(2.2+p.s*2)) else 0.0
                            val rim=exp(-(sq(dx-.14)+sq(dy-.68))*3.2)
                            val shade=exp(-(sq(dx+.16)+sq(dy+.25))*1.8)
                            body*.24+trail*.20+rim*.57-shade*.43
                        }else{
                            val cross=exp(-abs(dx)*3.2-dy*dy*.64)+exp(-abs(dy)*3.2-dx*dx*.64)
                            (body*.42+cross*.13)*(.8+.2*sin(p.p))
                        }
                    }
                }
            }
        }
        val pal=colors[scene]?:colors.getValue("rain")
        val dark=if(weather.night && scene !in setOf("night","dawn","sunset")) .77 else 1.0
        val pixels=IntArray(W*H)
        for(iy in 0 until H)for(ix in 0 until W){
            val k=iy*W+ix
            val x=ix.toDouble()/(W-1);val y=iy.toDouble()/(H-1);val m=if(liquid)warp[k] else effects[k]*.8
            val u=x*2.7+y*(if(scene=="wind")3.8 else if(wet)1.4 else 1.9)+.55*sin(y*5.2)+m
            val v=y*2.3-x*1.1+.45*sin(x*5)-(if(liquid)m*.35 else effects[k]*.35)
            var z=.47+.22*sin(u*2.2+sin(v*2.4)*1.5)+.143*cos(v*3.1-u*.9)+.09*sin(x*7-y*4)
            if(scene=="fog")z=.25+z*.55
            if(snow)z=.12+z*.83
            if(wet||snow)z+=effects[k]
            val q=z.coerceIn(0.0,1.0)*4
            val j=min(3,floor(q).toInt())
            val b=smooth(q-j)
            val aColor=pal[j];val bColor=pal[j+1]
            fun mix(a:Int,c:Int)=((a*(1-b)+c*b)*dark).roundToInt().coerceIn(0,255)
            pixels[k]=Color.rgb(mix(Color.red(aColor),Color.red(bColor)),mix(Color.green(aColor),Color.green(bColor)),mix(Color.blue(aColor),Color.blue(bColor)))
        }
        val source=Bitmap.createBitmap(pixels,W,H,Bitmap.Config.ARGB_8888)
        val ratio=(width.coerceAtLeast(1).toDouble()/height.coerceAtLeast(1)).coerceIn(.25,4.0)
        val w=sqrt(120000*ratio).toInt().coerceIn(120,600)
        val h=(120000/w).coerceIn(120,650)
        val resized=Bitmap.createScaledBitmap(source,w,h,true)
        val output=IntArray(w*h)
        resized.getPixels(output,0,w,0,0,w,h)
        // Fine grain at output resolution, with a gentle readability scrim
        // for the original white Focus and Planner typography.
        for(i in output.indices){
            val c=output[i]
            val y=(i/w).toDouble()/max(1,h-1)
            val scrim=.78+.10*sin(y*PI)
            val noise=(rnd()-.5)*12
            fun channel(v:Int)=(v*scrim+noise).roundToInt().coerceIn(0,255)
            output[i]=Color.rgb(channel(Color.red(c)),channel(Color.green(c)),channel(Color.blue(c)))
        }
        if(resized!==source)resized.recycle()
        source.recycle()
        return Bitmap.createBitmap(output,w,h,Bitmap.Config.ARGB_8888)
    }
}
