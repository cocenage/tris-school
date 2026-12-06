// Shared original sky artwork for web and Android. No network or third-party assets.
const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');
const W = 480, H = 600;
const scenes = {
    rain:   ['365D80','29496C','A0BDD4','243D5B',.43],
    storm:  ['34435C','252E45','7889AD','20293E',.38],
    snow:   ['6587A5','496985','DEEAF4','435B77',.44],
    fog:    ['899EAF','657B90','D8E2E9','718697',.33],
    cloud:  ['638BAD','426685','E1E9F0','526F91',.44],
    sun:    ['357BC1','70ACDE','F6F4E9','7EACD1',.63],
    dawn:   ['516C91','BE8490','FFD6AF','7D789E',.49],
    sunset: ['51577D','C28672','FFD6A8','786484',.48],
    night:  ['142B4D','203C60','A4B7D1','233756',.64],
};
const variants = ['rain','storm','snow','fog','cloud'];
const rgb = h => [0,2,4].map(i=>parseInt(h.slice(i,i+2),16));
const clamp = x=>Math.max(0,Math.min(1,x));
const smooth = x=>{x=clamp(x);return x*x*(3-2*x)};
const mix = (a,b,t)=>a.map((v,i)=>v+(b[i]-v)*clamp(t));
function hash(x,y,seed) {
    let n = Math.imul(x,374761393)+Math.imul(y,668265263)+Math.imul(seed,1013904223)|0;
    n = Math.imul(n^(n>>>13),1274126177);
    return ((n^(n>>>16))>>>0)/4294967295;
}
function noise(x,y,seed) {
    const ix=Math.floor(x),iy=Math.floor(y),u=smooth(x-ix),v=smooth(y-iy);
    const a=hash(ix,iy,seed),b=hash(ix+1,iy,seed),c=hash(ix,iy+1,seed),d=hash(ix+1,iy+1,seed);
    return (a+(b-a)*u)*(1-v)+(c+(d-c)*u)*v;
}
function fbm(x,y,seed) {
    let value=0, amplitude=.55;
    for(let i=0;i<5;i++){value+=amplitude*noise(x,y,seed+i*17); x=x*2.03+11.7;y=y*2.03+7.3;amplitude*=.47;}
    return value;
}
function sky(scene,night) {
    const [a,b,c,d,threshold]=scenes[scene];
    let top=rgb(a),bottom=rgb(b),light=rgb(c),shade=rgb(d);
    if(night && scene!=='night'){top=mix(top,rgb('102338'),.60);bottom=mix(bottom,rgb('17283F'),.63);light=mix(light,rgb('59748D'),.47);shade=mix(shade,rgb('142339'),.60)}
    const raw=Buffer.alloc((W*3+1)*H);
    for(let iy=0;iy<H;iy++)for(let ix=0;ix<W;ix++){
        const x=ix/(W-1),y=iy/(H-1);
        let color=mix(top,bottom,y);
        // Wide, diagonal cloud banks with soft sculpted edges and a second distant layer.
        const warp=fbm(x*2.2+3,y*2.4+5,91)-.5;
        const u=x*3.8+y*.9+warp*.74, v=y*5.2-x*.48+warp*.68;
        const density=fbm(u+13,v+8,31);
        const ridge=fbm(u-.08+13,v-.12+8,31)-density;
        const bank=.09*Math.sin(y*12-x*3+1.6)+.05*Math.sin(y*25+x*4);
        const cover=smooth((density+bank-threshold+.11)*4.4);
        const lit=smooth(.49+(ridge*7)+(density-.47)*1.5);
        const distant=smooth((fbm(x*3.0+25,y*4.2+4,73)-.43)*3.2);
        color=mix(color,light,distant*.19);
        color=mix(color,mix(shade,light,lit),cover*(scene==='fog'?.55:.82));
        if(scene==='fog') color=mix(color,light,.17+.16*smooth(Math.sin(y*16+warp*2)*.5+.5));
        if(['sun','dawn','sunset'].includes(scene)){
            const sy=scene==='sun'?.18:.77, distance=(x-.75)**2+(y-sy)**2*1.7;
            color=mix(color,rgb(scene==='sun'?'FFF4D6':'FFD6AA'),Math.exp(-distance*18)*.54*(1-cover*.46));
            color=mix(color,rgb('FFF6E0'),Math.exp(-distance*920)*.92);
        }
        if(scene==='night'){
            const dist=Math.hypot((x-.77)*W,(y-.18)*H);
            color=mix(color,rgb('C4D5EA'),Math.exp(-dist*dist/1800)*.22);
            const moon=smooth((18-dist)/2)*.88;
            color=mix(color,rgb('DDE5F0'),moon*(1-cover*.65));
            if(hash(ix,iy,122)>.99968 && y<.64)color=mix(color,rgb('D4E1F4'),.5*(1-cover));
        }
        // Calm lower third and restrained contrast for existing white type.
        color=mix(color,rgb('172B43'),.12+y*.17);
        const o=iy*(W*3+1)+1+ix*3;
        for(let i=0;i<3;i++) raw[o+i]=Math.round(Math.max(0,Math.min(255,color[i])));
    }
    const crcTable=Array.from({length:256},(_,i)=>{let c=i;for(let j=0;j<8;j++)c=c&1?0xedb88320^(c>>>1):c>>>1;return c>>>0});
    function chunk(type,data){const tag=Buffer.from(type);const payload=Buffer.concat([tag,data]);let crc=0xffffffff;for(const x of payload)crc=crcTable[(crc^x)&255]^(crc>>>8);const h=Buffer.alloc(4),tail=Buffer.alloc(4);h.writeUInt32BE(data.length);tail.writeUInt32BE((crc^0xffffffff)>>>0);return Buffer.concat([h,payload,tail])}
    const ihdr=Buffer.alloc(13);ihdr.writeUInt32BE(W,0);ihdr.writeUInt32BE(H,4);ihdr[8]=8;ihdr[9]=2;
    return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),chunk('IHDR',ihdr),chunk('IDAT',zlib.deflateSync(raw,{level:9})),chunk('IEND',Buffer.alloc(0))]);
}
function render(output){
    fs.mkdirSync(output,{recursive:true});
    const approvedRain=Buffer.from(fs.readFileSync(path.join(__dirname,'artwork/rain-approved.jpg.b64'),'utf8').trim(),'base64');
    const checksum=require('node:crypto').createHash('sha256').update(approvedRain).digest('hex');
    if(checksum!=='0094d10a3048b9a6dc51135081d772136aac40ce70a7d7538c4e931cee72959e') throw new Error('Approved rain artwork checksum mismatch');
    fs.writeFileSync(path.join(output,'rain-approved.jpg'),approvedRain);
    for(const scene of Object.keys(scenes)){
        if(scene!=='rain') fs.writeFileSync(path.join(output,scene+'.png'),sky(scene,false));
        if(variants.includes(scene))fs.writeFileSync(path.join(output,scene+'-night.png'),sky(scene,true));
    }
}
module.exports={render};
if(require.main===module)render(process.argv[2]||path.resolve(__dirname,'../../../public/images/atmosphere-v2'));
