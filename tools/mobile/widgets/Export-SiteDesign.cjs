// Exports the actual website assets, not a second hand-maintained icon library.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../../..');
const output = process.argv[2];
if (!output) throw new Error('Specify generated widget asset directory');
const read = p => fs.readFileSync(path.join(root,p),'utf8');
const mobile = 'resources/views/components/mobile/';
const task = read(mobile+'task-icon.blade.php');
const request = read(mobile+'request-icon.blade.php');
const dock = read(mobile+'dock-icon.blade.php');
const profile = read(mobile+'profile-data-icon.blade.php');
const history = read('resources/views/components/controls/history-icon.blade.php');
const pulse = read('resources/js/pulse/Pulse.vue');
const app = read('resources/css/app.css');
const home = read('resources/views/components/⚡page-home.blade.php');
assert.match(app,/family=Manrope:wght@/);
assert.match(task,/\['control', 'coaching', 'antigoccia'\]/);
assert.match(task,/'inventory' \? 'inventory' : 'schedule'/);
function branch(source,key) {
    const marker = key === 'default' ? '@default' : "@case('"+key+"')";
    const start = source.indexOf(marker);
    if(start < 0) throw new Error('Missing icon '+key);
    return source.slice(start + marker.length).split(/@break|@endswitch|@case\(|@default/)[0].trim();
}
function inner(source) {
    const match = source.replace(/\{\{[\s\S]*?\}\}/g,'').match(/<svg\b[\s\S]*?>([\s\S]*?)<\/svg>/);
    if(!match) throw new Error('Missing SVG');
    return match[1];
}
function svg(contents) {
    assert.ok(!/[{}@]/.test(contents), 'Unresolved Blade markup in icon');
    return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">'+contents.replaceAll('currentColor','#222')+'</svg>';
}
const icons = {
    search:inner(branch(dock,'search')), supervisor:branch(profile,'academic-cap'), admin:branch(profile,'shield-check'),
    general:inner(branch(dock,'clipboard')), done:inner(branch(dock,'approved')),
    cleaning:inner(task), control:branch(history,'control'), coaching:branch(history,'coaching'),
    antigoccia:branch(history,'default'), inventory:branch(request,'inventory'), shift_plan:branch(request,'schedule'),
    vacation:branch(request,'vacation'), day_off:branch(request,'day_off'), calendar:branch(request,'schedule'),
    finance:branch(request,'salary')
};
for(const name of ['birthday','anniversary','holiday','strike','peak']) {
    const marker='data-focus-icon="'+name+'"';
    const start=home.indexOf(marker);
    assert.ok(start>=0, 'Missing Pulse icon '+name);
    icons[name]=inner(home.slice(start).split('</template>')[0]);
}
function rule(selector) {
    const needle=selector.trim();
    const candidates=[needle+'{',needle+' {'];
    const index=candidates.map(x=>pulse.indexOf(x)).map((pos,i)=>({pos,i})).filter(x=>x.pos>=0).sort((a,b)=>a.pos-b.pos)[0]?.i ?? -1;
    if(index<0) throw new Error('Missing site style '+selector);
    const start=pulse.indexOf(candidates[index]);
    return pulse.slice(start+candidates[index].length).split('}')[0];
}
function value(css,key) {
    const match=css.match(new RegExp('(?:^|;)\\s*'+key+'\\s*:\\s*([^;]+)'));
    if(!match) throw new Error('Missing token '+key);
    return match[1].trim();
}
const focus=rule('.tris-pulse-mobile .tris-pulse-copy');
const date=rule('.tris-focus-date-button');
const colors=pulse.split('\n').find(line=>line.startsWith('.tris-pulse-mobile {') && line.includes('--pulse-ink:')).split('{')[1].split('}')[0];
const frame=rule('.tris-focus-frame ');
const tokens={
    ink:value(colors,'--pulse-ink'),
    muted:value(colors,'--pulse-muted'),
    background:value(frame,'background').match(/#[a-fA-F0-9]{6}/)[0],
    dateSize:parseInt(value(date,'font-size'),10),
    dateWeight:parseInt(value(date,'font-weight'),10),
    pulseMin:parseInt(value(focus,'font-size').match(/clamp\((\d+)px/)[1],10),
    pulseMax:parseInt(value(focus,'font-size').match(/,\s*(\d+)px\)/)[1],10),
    pulseWeight:parseInt(value(focus,'font-weight'),10),
    pulseAccentWeight:parseInt(value(rule('.tris-pulse-mobile .tris-pulse-accent '),'font-weight'),10),
    pulseLineHeight:parseFloat(value(focus,'line-height')),
    pulseIconSize:parseFloat(value(rule('.tris-pulse-mobile .tris-pulse-copy .tris-pulse-icon'),'width')),
    pulseIconGap:parseFloat(value(rule('.tris-pulse-mobile .tris-pulse-copy .tris-pulse-icon'),'margin-inline-end')),
    pulseIconBaseline:parseFloat(value(rule('.tris-pulse-mobile .tris-pulse-copy .tris-pulse-icon'),'vertical-align'))
};
fs.mkdirSync(path.join(output,'icons'),{recursive:true});
for(const [name,contents] of Object.entries(icons)) fs.writeFileSync(path.join(output,'icons',name+'.svg'),svg(contents));
fs.writeFileSync(path.join(output,'tokens.json'),JSON.stringify(tokens,null,2));
for(const file of ['journal-calm.webp','journal-alert.webp']) {
    fs.copyFileSync(path.join(root,'public/images/mascot',file),path.join(output,file));
}
require('./Render-Atmosphere.cjs').render(path.join(output,'atmosphere-v2'));
console.log('Exported '+Object.keys(icons).length+' original SVGs, mascot assets and Focus CSS tokens');
