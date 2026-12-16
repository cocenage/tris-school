export function validPlannerDate(value) {
    if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value) || value < '2000-01-01' || value > '2100-12-31') return null;
    const date = new Date(value + 'T12:00:00Z');
    return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value ? value : null;
}

export function readPlannerEntry(search) {
    const params = new URLSearchParams(search);
    if (params.get('planner') === 'tasks') return {mode:'tasks', fromShift:validPlannerDate(params.get('from_shift'))};
    if (params.get('planner') !== 'calendar') return null;
    const raw = params.get('employee');
    if (raw !== null && (!/^\d+$/.test(raw) || !Number.isSafeInteger(Number(raw)) || Number(raw) < 1)) return null;
    return {mode:'calendar', employee:raw === null ? null : Number(raw), day:validPlannerDate(params.get('day'))};
}

export function calendarEntryAllowed(entry, focus) {
    if (!entry || entry.mode !== 'calendar' || !focus) return false;
    return entry.employee === null ? !!focus.calendar
        : !!focus.can_view_team && (focus.calendar_people || []).some(person => Number(person.id) === entry.employee);
}
