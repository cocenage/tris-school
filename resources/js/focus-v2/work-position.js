// Only navigation coordinates; never store answers, personal names or media.
const key = scope => 'tris.focus-position.v1:' + scope;
const maxAge = 7 * 24 * 60 * 60 * 1000;

export function readWorkPosition(storage, scope, runId, rooms, now = Date.now()) {
    if (!scope || !runId || !Array.isArray(rooms)) return null;
    try {
        const value = JSON.parse(storage.getItem(key(scope)) || 'null');
        if (!value || value.runId !== runId || !Number.isFinite(value.savedAt)
            || value.savedAt > now + 60_000 || now - value.savedAt > maxAge
            || !['setup', 'questions', 'review'].includes(value.stage)) return null;
        if (value.stage === 'setup') return {stage: 'setup', room: 0, question: 0};
        if (!Number.isInteger(value.room) || !Number.isInteger(value.question)
            || value.room < 0 || value.question < 0
            || !rooms[value.room]?.items?.[value.question]) return null;
        return {stage: value.stage, room: value.room, question: value.question};
    } catch (_) { return null; }
}

export function saveWorkPosition(storage, scope, runId, position, now = Date.now()) {
    if (!scope || !runId || !['setup', 'questions', 'review'].includes(position?.stage)) return;
    try {
        storage.setItem(key(scope), JSON.stringify({
            runId, stage: position.stage, room: position.room,
            question: position.question, savedAt: now,
        }));
    } catch (_) { /* Navigation recovery is optional; never block actual saving. */ }
}

export function clearWorkPosition(storage, scope, runId) {
    if (!scope || !runId) return;
    try {
        const value = JSON.parse(storage.getItem(key(scope)) || 'null');
        if (value?.runId === runId) storage.removeItem(key(scope));
    } catch (_) {}
}
