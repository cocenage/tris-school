export function plannerSwipeTarget({expanded, header, atTop, direction, distance}) {
    if (Math.abs(distance)<36) return null;
    if (!expanded) return direction==='up' ? 'tasks' : null;
    return direction==='down' && (header || atTop) ? 'home' : null;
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
