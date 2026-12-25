export function plannerSwipeTarget({expanded, header, atTop, atBottom=false, calendar=false, fullMonth=false, week=false, direction, distance}) {
    if (Math.abs(distance)<36) return null;
    if (!expanded) return direction==='up' ? 'tasks' : null;
    if (direction==='down') {
        if (!header && !atTop) return null;
        return fullMonth ? 'month' : calendar ? 'tasks' : week ? 'hide-week' : 'home';
    }
    if (direction!=='up' || calendar || (!header && !atBottom)) return null;
    // Only advance at a scroll boundary or on the fixed header.
    return week || Math.abs(distance)>=140 ? 'calendar' : 'week';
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
        return distance<=64 ? distance/64 : clamp(1+(distance-64)/76);
    }
    return clamp(from-dy/(from===2?76:80));
}
