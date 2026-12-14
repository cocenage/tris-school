// A task's scheduled slot belongs to its start day in the Academy timezone.
// Completed/expired slots still delimit the timeline: never fall back to an
// earlier unfinished task when a later slot has already begun.
const dayFormat = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Rome' });
const timestamp = value => typeof value === 'string' && value ? Date.parse(value) : NaN;

export function isTaskOverdue(task, now) {
    if (task.done) return false;
    const deadline = timestamp(task.deadline_at);
    return Number.isFinite(deadline) ? deadline <= now : !!task.overdue;
}

export function activeTaskId(tasks, now) {
    const day = dayFormat.format(now);
    let latest = null;
    let latestStart = -Infinity;
    for (const task of tasks) {
        const start = timestamp(task.starts_at);
        if (!Number.isFinite(start) || start > now || dayFormat.format(start) !== day) continue;
        if (start > latestStart) {
            latest = task;
            latestStart = start;
        } else if (start === latestStart && latest && (latest.done || isTaskOverdue(latest, now)) && !task.done && !isTaskOverdue(task, now)) {
            // Simultaneous tasks may share a slot; prefer an actionable one.
            latest = task;
        }
    }
    return latest && !latest.done && !isTaskOverdue(latest, now) ? latest.id : null;
}

/** Earlier unfinished slots are behind the plan, even if their hard deadline
 * has not passed. This is a visual schedule signal, not a deadline mutation. */
export function latestStartedSlot(tasks, now) {
    const day = dayFormat.format(now);
    let latest = -Infinity;
    for (const task of tasks) {
        const start = timestamp(task.starts_at);
        if (Number.isFinite(start) && start <= now && dayFormat.format(start) === day) {
            latest = Math.max(latest, start);
        }
    }
    return latest;
}

export function isTaskBehindSchedule(task, now, latestSlot) {
    if (task.done || !Number.isFinite(latestSlot)) return false;
    const start = timestamp(task.starts_at);
    return Number.isFinite(start) && start < latestSlot && dayFormat.format(start) === dayFormat.format(now);
}
