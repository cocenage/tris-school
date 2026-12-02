// Storage is scoped to the current account and Rome calendar day by the API key.
const seen = new Set();

export function claimBirthday(key, storage) {
    if (!key || seen.has(key)) return false;
    seen.add(key);
    try {
        const name = 'tris.focus.birthday.seen';
        const raw = JSON.parse(storage?.getItem(name) || '[]');
        const keys = Array.isArray(raw) ? raw : [];
        if (keys.includes(key)) return false;
        storage?.setItem(name, JSON.stringify([...keys.slice(-63), key]));
    } catch {
        // Private or restricted WebViews still celebrate only once per JS session.
    }
    return true;
}
