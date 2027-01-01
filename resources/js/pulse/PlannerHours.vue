<script setup>
import { computed, onMounted, ref } from 'vue';
import { placeScheduleItems } from './calendar-views.mjs';

const props = defineProps({ days:Array, selected:String, today:String, clock:Date, loading:Boolean, error:String, workWeekUrl:String });
const emit=defineEmits(['step','select','navigate']);
const grid=ref(null);
const columns=computed(()=>props.days.map(day=>({...day,...placeScheduleItems(day.items)})));
const hours=Array.from({length:24},(_,i)=>String(i).padStart(2,'0')+':00');
const weekday=date=>new Intl.DateTimeFormat('ru-RU',{weekday:'short',timeZone:'UTC'}).format(new Date(date+'T12:00:00Z'));
const minuteNow=computed(()=>{
    const parts=new Intl.DateTimeFormat('en-GB',{timeZone:'Europe/Rome',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).formatToParts(props.clock??new Date());
    return Number(parts.find(p=>p.type==='hour').value)*60+Number(parts.find(p=>p.type==='minute').value);
});
function styleFor(item){
    const work=item.type==='personal_work', cols=item.columns||1, col=item.column||0;
    return {top:item.startMinute/60*44+'px',height:Math.max(4,(item.displayEnd-item.startMinute)/60*44)+'px',
        left:work?'2px':'calc('+col*100/cols+'% + 3px)',width:work?'calc(100% - 4px)':'calc('+100/cols+'% - 5px)'};
}
function open(event,item){
    const url=item.type==='personal_work'?props.workWeekUrl:item.url;
    if(url)emit('navigate',event,url);
}
onMounted(()=>{if(grid.value)grid.value.scrollTop=7*44;});
let touch=null;
function touchStart(event){
    if(event.touches.length!==1){touch=null;return;}
    const t=event.touches[0];touch={x:t.clientX,y:t.clientY};
}
function touchEnd(event){
    if(!touch)return;
    const t=event.changedTouches[0],dx=t.clientX-touch.x,dy=t.clientY-touch.y;
    touch=null;
    if(Math.abs(dx)>55&&Math.abs(dx)>Math.abs(dy)*1.5)emit('step',dx<0?1:-1);
}
</script>

<template>
    <section class="planner-hours" aria-label="Расписание" @touchstart.passive="touchStart" @touchend="touchEnd" @touchcancel="touch=null">
        <div class="planner-hours-nav">
            <button type="button" aria-label="Предыдущие три дня" @click="emit('step',-1)">‹</button>
            <div>{{ days[0]?.date?.slice(8) }}–{{ days[days.length-1]?.date?.slice(8) }}</div>
            <button type="button" aria-label="Следующие три дня" @click="emit('step',1)">›</button>
        </div>
        <div class="planner-hours-days">
            <span></span>
            <button v-for="day in columns" :key="day.date" type="button" :aria-pressed="day.date===selected" @click="emit('select',day.date)">
                <small>{{ weekday(day.date) }}</small><b>{{ Number(day.date.slice(8)) }}</b>
                <span v-if="day.state" class="planner-hours-status" :data-state="day.state" :title="day.stateLabel"></span>
            </button>
        </div>
        <div v-if="columns.some(day=>day.untimed.length)" class="planner-hours-all-day">
            <small>Весь день</small>
            <div v-for="day in columns" :key="day.date">
                <button v-for="item in day.untimed" :key="item.id" type="button" :disabled="!item.url" @click="open($event,item)">{{ item.title }}</button>
            </div>
        </div>
        <p v-if="loading||error" class="planner-hours-message" role="status">{{ error||'Загрузка расписания…' }}</p>
        <div ref="grid" class="planner-hours-scroll">
            <div class="planner-hours-grid">
                <div class="planner-hours-labels"><span v-for="hour in hours" :key="hour">{{ hour }}</span></div>
                <div v-for="day in columns" :key="day.date" class="planner-hours-column">
                    <button v-for="item in day.timed" :key="item.id" type="button" :class="['planner-hours-event',{'is-work':item.type==='personal_work','is-point':item.endMinute===item.startMinute}]" :style="styleFor(item)" :title="item.title+' · '+item.time_start+(item.time_end?'–'+item.time_end:'')" :disabled="item.type==='personal_work'?!workWeekUrl:!item.url" @click="open($event,item)">
                        <strong>{{ item.title }}</strong><small>{{ item.time_start }}<template v-if="item.time_end">–{{ item.time_end }}</template></small>
                    </button>
                    <div v-if="day.date===today" class="planner-hours-now" :style="{top:minuteNow/60*44+'px'}" aria-hidden="true"></div>
                </div>
            </div>
        </div>
        <a v-if="workWeekUrl" :href="workWeekUrl" class="planner-hours-settings" @click="emit('navigate',$event,workWeekUrl)">Настроить рабочую неделю</a>
    </section>
</template>

<style scoped>
.planner-hours{padding-inline:var(--focus-gutter,22px);touch-action:pan-y}
.planner-hours-nav{display:flex;align-items:center;justify-content:space-between;color:#858585;font-size:13px;font-variant-numeric:tabular-nums}
.planner-hours-nav button{width:44px;height:36px;border:0;background:none;color:#555;font-size:24px}
.planner-hours-days,.planner-hours-all-day,.planner-hours-grid{display:grid;grid-template-columns:42px repeat(3,minmax(0,1fr))}
.planner-hours-days button{position:relative;display:flex;align-items:center;flex-direction:column;gap:3px;min-height:54px;border:0;border-radius:12px;background:none;color:#757575;padding:5px;font:inherit}
.planner-hours-days button small{font-size:10px;text-transform:uppercase}
.planner-hours-days button b{font-size:21px;line-height:1.1;font-weight:600}
.planner-hours-days button[aria-pressed=true]{background:#e5f1fc;color:#2468a1}
.planner-hours-status{height:4px;width:4px;border-radius:50%;background:#aaa}
.planner-hours-status[data-state=planned_work]{background:#6b9d79}
.planner-hours-status[data-state=regular_day_off]{background:#d98787}
.planner-hours-status[data-state=approved_absence]{background:#d5ac48}
.planner-hours-all-day{align-items:start;gap:1px;padding-block:4px;border-bottom:1px solid #eee}
.planner-hours-all-day>small{font-size:9px;color:#8b8b8b;padding-top:5px}
.planner-hours-all-day>div{display:grid;gap:3px;min-width:0;max-height:110px;overflow:auto}
.planner-hours-all-day button{min-height:23px;padding:3px;border:0;background:#eef2f6;color:#45566a;border-radius:5px;text-align:left;font-size:10px;overflow-wrap:anywhere}
.planner-hours-scroll{max-height:min(48dvh,460px);min-height:180px;overflow-y:auto;overscroll-behavior:contain;scrollbar-width:none;touch-action:pan-y}
.planner-hours-labels{display:grid;grid-template-rows:repeat(24,44px)}
.planner-hours-labels span{font-size:10px;color:#999;padding-top:3px;font-variant-numeric:tabular-nums}
.planner-hours-column{position:relative;border-left:1px solid #e8e8e8;background:repeating-linear-gradient(to bottom,transparent 0,transparent 43px,#eaeaea 43px,#eaeaea 44px)}
.planner-hours-event{position:absolute;z-index:1;display:flex;flex-direction:column;gap:0;align-items:flex-start;overflow:hidden;border:0;border-radius:5px;background:#dce9fa;color:#315b9a;padding:3px;text-align:left;font:inherit;font-size:11px;line-height:1.1;box-sizing:border-box}
.planner-hours-event strong{display:block;max-width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600}
.planner-hours-event small{font-size:9px;white-space:nowrap}
.planner-hours-event.is-work{z-index:0;background:#eef3f8;color:#7b94b2}
.planner-hours-event.is-point{border-left:2px solid #4788d6}
.planner-hours-now{position:absolute;z-index:2;left:0;right:0;border-top:1px solid #317ab4;pointer-events:none}
.planner-hours-settings{display:block;padding:14px 0;color:#315b9a;font-size:13px}
.planner-hours-message{font-size:12px;color:#888;text-align:center}
</style>
