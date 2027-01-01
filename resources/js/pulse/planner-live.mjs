// Pure presentation rules. Dates and deadlines remain owned by the backend.
const dayFormat = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Rome' });
const timestamp = value => typeof value === 'string' && value ? Date.parse(value) : NaN;
const startOf = task => timestamp(task.starts_at);
const deadlineOf = task => timestamp(task.deadline_at);
const orderTime = task => Number.isFinite(startOf(task)) ? startOf(task) : Number.isFinite(deadlineOf(task)) ? deadlineOf(task) : Infinity;

export function plannerTaskState(task, now) {
    if (task.done || task.archived) return 'closed';
    // Daily forms have their own authoritative opening/expiry window.
    if (task.daily_state === 'active') return 'active';
    const start = startOf(task), deadline = deadlineOf(task);
    if (task.deadline_has_time === false && Number.isFinite(deadline)) {
        if (dayFormat.format(deadline) < dayFormat.format(now)) return 'overdue';
        if (!Number.isFinite(start)) return 'untimed';
    }
    if (Number.isFinite(deadline) ? task.deadline_has_time !== false && deadline <= now : !!task.overdue) return 'overdue';
    if (!Number.isFinite(deadline) && Number.isFinite(start) && dayFormat.format(start) < dayFormat.format(now)) return 'overdue';
    if (['onboarding', 'control_recommendations'].includes(task.kind)) return 'active';
    if (Number.isFinite(start) && start <= now) {
        // A planned block ending does not turn a separate future deadline into an overdue task.
        if (Number.isFinite(deadline) && task.duration_minutes > 0 && start + task.duration_minutes * 60000 <= now) return 'untimed';
        return 'active';
    }
    if (Number.isFinite(start) || Number.isFinite(deadline)) return 'upcoming';
    return 'untimed';
}

export function groupPlannerTasks(tasks, now) {
    const groups = {active: [], upcoming: [], untimed: [], overdue: [], closed: []};
    for (const task of tasks) groups[plannerTaskState(task, now)].push(task);
    groups.active.sort((a,b) => (Number.isFinite(startOf(b)) ? startOf(b) : -Infinity) - (Number.isFinite(startOf(a)) ? startOf(a) : -Infinity));
    groups.upcoming.sort((a,b) => orderTime(a)-orderTime(b));
    groups.overdue.sort((a,b) => orderTime(b)-orderTime(a));
    return groups;
}

export function compactPlannerTasks(groups) {
    return [...groups.active, ...groups.upcoming.slice(0,1)];
}

/** One readable task name, with essential type/day context only. */
export function plannerTaskTitle(task) {
    const title = [task.title, task.type_label, 'Задача'].map(value => String(value ?? '').trim()).find(Boolean);
    const folded = value => String(value ?? '').trim().toLocaleLowerCase('ru');
    const type = String(task.type_label ?? '').trim();
    const subtitle = String(task.subtitle || (task.kind === 'shift_plan' ? 'На завтра' : '')).trim();
    const needsType = !['onboarding', 'general', 'request_workflow'].includes(task.kind) && type && !folded(title).includes(folded(type));
    let label = needsType ? type + ' · ' + title : title;
    // The form's day is part of the task identity, not an optional description.
    if (['shift_plan', 'shift_close'].includes(task.kind) && subtitle && !folded(label).includes(folded(subtitle))) {
        label += ' ' + subtitle.charAt(0).toLocaleLowerCase('ru') + subtitle.slice(1);
    }
    if (task.archived) label += task.daily_state === 'expired' ? ' · Пропущено по сроку' : ' · Пропущено';
    return label;
}
export function plannerTaskContext(task) {
    const subtitle = String(task.subtitle ?? '').trim();
    const label = plannerTaskTitle(task).toLocaleLowerCase('ru');
    const context = subtitle && !label.includes(subtitle.toLocaleLowerCase('ru')) ? subtitle : '';
    return [context, task.partners?.length ? 'Вместе с: ' + task.partners.join(', ') : ''].filter(Boolean).join(' · ');
}

export function plannerOverdueLabel(task, now) {
    const time = deadlineOf(task), start = startOf(task);
    const date = Number.isFinite(time) ? time : start;
    if (Number.isFinite(date)) {
        const days = Math.round((Date.parse(dayFormat.format(now)) - Date.parse(dayFormat.format(date))) / 86400000);
        if (days === 1) return 'Вчера';
        if (days > 1) return days + ' дн. назад';
    }
    return task.time || 'Просрочено';
}

// A dock drag is distance-based; normal scrolling and button taps do not enter it.
export function plannerDockSwipe({dx, dy, month, week=false}) {
    if (Math.abs(dy) < 36 || Math.abs(dy) <= Math.abs(dx) * 1.25) return null;
    if (dy > 0) return month ? 'tasks' : week ? 'hide-week' : 'home';
    if (month) return null;
    return week || dy <= -140 ? 'calendar' : 'week';
}

/** The selected date carries the exact date once; the calendar only needs its month. */
export function plannerDateHeader(date, reference, timeZone = 'Europe/Rome') {
    const format = (value, options) => new Intl.DateTimeFormat('ru-RU',{...options,timeZone}).format(value);
    const year = format(date,{year:'numeric'});
    return {
        weekday:format(date,{weekday:'long'}),
        day:format(date,{day:'numeric',month:'long'}),
        month:format(date,{month:'long'}),
        year,
        showYear:year!==format(reference,{year:'numeric'}),
    };
}

/** Return null for ordinary types, preserving their default and status colors. */
export function plannerTaskIconTone(kind) {
    if (kind==='tea') return 'amber';
    if (kind==='shift_close') return 'violet';
    return null;
}
