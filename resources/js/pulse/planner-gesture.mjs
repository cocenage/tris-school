// The compact panel is a gesture surface. Once expanded, the list is a
// native scroll container; calendar levels are owned by plannerDockSwipe.
export function plannerSwipeTarget({expanded, direction, distance}) {
    if (expanded || direction!=='up' || Math.abs(distance)<36) return null;
    return 'tasks';
}

/** Separate fixed label positions, with no phase where labels pass the dates. */
export function plannerCalendarLabels(level) {
    const clamp=value=>Math.max(0,Math.min(1,value));
    const month=clamp(level-1);
    return {
        week:clamp(level)*clamp(1-month/.4),
        month:clamp((month-.4)/.6),
        largeDate:clamp(1-level/.45),
        compactDate:month,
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

/** Interpolate the same grid through hidden (0), week (1), month (2).
 * The commit thresholds are separate; a cancelled gesture settles to its original level. */
export function plannerTimelineProgress(from, dy) {
    const clamp=value=>Math.max(0,Math.min(2,value));
    if (from===0 && dy<0) {
        const distance=-dy;
        // A week occupies about 64 px; the additional month rows need much
        // more space. Stretch the second phase to avoid a fast height jump.
        return distance<=72 ? distance/72 : clamp(1+(distance-72)/160);
    }
    return clamp(from-dy/(from===2?120:dy<0?160:72));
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
