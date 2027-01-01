// The compact panel is a gesture surface. Once expanded, the list is a
// native scroll container; calendar levels are owned by plannerDockSwipe.
export function plannerSwipeTarget({expanded, direction, distance}) {
    if (expanded || direction!=='up' || Math.abs(distance)<36) return null;
    return 'tasks';
}

/** Render the weekday labels in a single place at a time. During the
 * first phase, the active date is carried by a shared moving glyph. */
export function plannerCalendarLabels(level) {
    const clamp=value=>Math.max(0,Math.min(1,value));
    const week=clamp(level),month=clamp(level-1);
    return {
        week:clamp((week-.55)/(1-.55))*clamp(1-month/.4),
        month:clamp((month-.4)/.6),
        largeDate:1-week,
        compactDate:month,
        neighbors:clamp((week-.72)/(1-.72)),
    };
}

/** The glyph follows the same center, size and color from day to week.
 * Geometry is measured from the real rendered text, not viewport guesses. */
export function plannerDateMorph(source,target,progress) {
    const p=Math.max(0,Math.min(1,progress));
    const travel=1-Math.pow(1-p,2);
    const mix=(a,b)=>a+(b-a)*p;
    return {
        x:source.x+(target.x-source.x)*travel,
        y:mix(source.y,target.y),
        size:mix(source.size,target.size),
        weight:mix(source.weight,target.weight),
        spacing:mix(source.spacing,target.spacing),
        line:mix(source.line,target.line),
        color:'rgb('+[17,17,17].map((n,i)=>Math.round(mix(n,[36,104,161][i]))).join(',')+')',
    };
}

export function plannerCalendarScope({scope, dx, canViewTeam}) {
    if (!canViewTeam || Math.abs(dx)<42) return null;
    if (dx<0 && scope!=='team') return 'team';
    if (dx>0 && scope==='team') return 'personal';
    return null;
}

export function plannerDateSwipe(dx, dy) {
    return Math.abs(dx)>45 && Math.abs(dx)>Math.abs(dy)*1.2 ? (dx<0 ? 1 : -1) : 0;
}

/** One deliberate swipe advances exactly one scale. There is no
 * intermediate month/day stop, even during a very long gesture. */
export function plannerTimelineProgress(from, dy) {
    const target=dy<0?Math.min(2,from+1):Math.max(0,from-1);
    const distance=Math.min(from,target)===0?94:168;
    const t=Math.max(0,Math.min(1,Math.abs(dy)/distance));
    return from+(target-from)*t;
}

/** A deliberate page drag or quick horizontal flick traverses one week. */
export function plannerWeekSwipe({dx,dy,elapsed,width}) {
    if (Math.abs(dx)<=Math.abs(dy)*1.2) return 0;
    const distance=Math.abs(dx);
    const threshold=Math.max(36,Math.min(96,width*.24));
    const flick=distance>=20 && distance/Math.max(16,elapsed)>=.45;
    return distance>=threshold||flick ? (dx<0?1:-1) : 0;
}

/** A week is always Monday-Sunday; adjacent pages select the nearest edge,
 * except the current week, which restores today. UTC avoids DST drift. */
export function plannerWeekPage(selected,today,direction=0) {
    const monday=value=>{
        const date=new Date(value+'T12:00:00Z');
        date.setUTCDate(date.getUTCDate()-(date.getUTCDay()+6)%7);
        return date;
    };
    const start=monday(selected);
    start.setUTCDate(start.getUTCDate()+direction*7);
    const key=value=>value.toISOString().slice(0,10);
    const current=key(start)===key(monday(today));
    const end=new Date(start);
    end.setUTCDate(end.getUTCDate()+6);
    return {start:key(start),target:direction===0?selected:current?today:direction>0?key(start):key(end)};
}

/** Axis lock for the entire bottom navigation area. A horizontal drag is
 * never promoted into a vertical navigation gesture. */
export function plannerDockAxis(dx,dy,previous=null) {
    if(previous)return previous;
    if(Math.max(Math.abs(dx),Math.abs(dy))<=8)return null;
    if(Math.abs(dy)>Math.abs(dx)*1.25)return 'y';
    if(Math.abs(dx)>Math.abs(dy)*1.25)return 'x';
    return null;
}

/** Keep list scrolling native while allowing the header to reveal the timeline. */
export function plannerVerticalOwner({open, header, atTop, dy}) {
    if (!dy) return null;
    if (open && dy<0 && header) return 'timeline';
    if ((!open && dy<0) || (open && dy>0 && header)) return 'panel';
    return null;
}
