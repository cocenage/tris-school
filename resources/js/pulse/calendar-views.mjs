const personalTypes = new Set(['tasks','personal_work','vacation','day_off']);
const absenceTypes = new Set(['vacation','day_off']);

export function calendarEventVisible(event, context, scope, layers, team = false) {
    if (!event) return false;
    if (team) return context === 'company' && !!layers.team && absenceTypes.has(event.type);
    if (context === 'personal') {
        if (scope !== 'mine') return false;
        if (event.type === 'tasks') return !!layers.tasks && String(event.id).startsWith('personal-task-');
        if (event.type === 'personal_work') return !!layers.personalWeek;
        return absenceTypes.has(event.type) && !!layers.schedule;
    }
    if (absenceTypes.has(event.type)) return scope === 'employee' && !!layers.employeeSchedule;
    return !personalTypes.has(event.type) && !!layers.work;
}

export function calendarScheduleVisible(context, scope, layers) {
    return context === 'personal' && scope === 'mine' ? !!layers.schedule : context === 'company' && scope === 'employee' && !!layers.employeeSchedule;
}

export function hourMinutes(value) {
    const match = /^(\d{2}):(\d{2})$/.exec(value ?? '');
    if (!match) return null;
    const hour = Number(match[1]), minute = Number(match[2]);
    return hour < 24 && minute < 60 ? hour * 60 + minute : null;
}

/** Assign overlapping events to separate columns; a point is a marker, not reserved time. */
export function placeScheduleItems(items) {
    const untimed = [], timed = [];
    for (const item of items) {
        const start = hourMinutes(item.time_start);
        if (start === null) { untimed.push(item); continue; }
        const end = hourMinutes(item.time_end);
        const finish = end !== null && end > start ? end : start;
        const displayEnd = Math.min(1440, Math.max(start + 30, finish));
        timed.push({...item,startMinute:start,endMinute:finish,displayEnd});
    }
    timed.sort((a,b)=>a.startMinute-b.startMinute||b.displayEnd-a.displayEnd||String(a.id).localeCompare(String(b.id)));
    // Background recurring work intervals do not consume columns for tasks.
    const blocks = timed.filter(e=>e.type==='personal_work');
    const tasks = timed.filter(e=>e.type!=='personal_work');
    let group=[], lanes=[], groupEnd=-1;
    const finishGroup=()=>{
        for (const e of group) e.columns=lanes.length;
        group=[];lanes=[];groupEnd=-1;
    };
    for (const task of tasks) {
        if (task.startMinute>=groupEnd) finishGroup();
        let lane=lanes.findIndex(end=>end<=task.startMinute);
        if(lane<0)lane=lanes.length;
        lanes[lane]=task.displayEnd;
        groupEnd=Math.max(groupEnd,task.displayEnd);
        task.column=lane;group.push(task);
    }
    finishGroup();
    return {untimed,timed:[...blocks,...tasks]};
}
