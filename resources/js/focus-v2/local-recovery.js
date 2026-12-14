/**
 * Best-effort on-device recovery for unsynced form answers only.
 * Answer snapshots contain no file blobs. Photo backups are stored separately,
 * scoped by authenticated user/control/run, and removed on server confirmation.
 * The Laravel draft remains authoritative and its revision lock still applies.
 */
export const FOCUS_RECOVERY_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

export function recoveryScope(userId, controlId, schemaVersion) {
    if (!Number.isSafeInteger(Number(userId)) || Number(userId) < 1
        || !Number.isSafeInteger(Number(controlId)) || Number(controlId) < 1
        || !/^[a-f0-9]{64}$/i.test(String(schemaVersion))) {
        return null;
    }
    return ['focus-v2', String(userId), String(controlId), String(schemaVersion)].join(':');
}

function canonicalForm(value) {
    if (Array.isArray(value)) return value.map(canonicalForm);
    if (value && typeof value === 'object') return Object.fromEntries(
        Object.keys(value).sort().map(key => [key, canonicalForm(value[key])])
    );
    return value;
}
function sameForm(a, b) {
    return !!a && !!b
        && JSON.stringify(canonicalForm(a.setup)) === JSON.stringify(canonicalForm(b.setup))
        && JSON.stringify(canonicalForm(a.answers)) === JSON.stringify(canonicalForm(b.answers));
}

export function chooseLocalRecovery(record, server, now = Date.now()) {
    if (!record || record.scope !== server.scope
        || !Number.isFinite(record.saved_at) || record.saved_at > now + 60000
        || !record.run_id || !Number.isInteger(record.base_revision)
        || record.base_revision < 0 || !Array.isArray(record.answers)
        || !record.setup || typeof record.setup !== 'object') return 'none';

    if (now - record.saved_at > FOCUS_RECOVERY_MAX_AGE_MS) return 'expired';
    // Preserve the local run identity even when its answers are identical to
    // bootstrap: selected media may already be stored under that run ID.
    // A first, completely local run can continue only when the server has no active draft.
    if (record.draft_id == null && record.base_revision === 0
        && server.run?.draft_id == null && server.run?.revision === 0) return 'safe';
    if (sameForm(record, server)) return 'synced';

    const sameRun = record.run_id === server.run?.id
        && (record.draft_id === server.run?.draft_id
            || (record.draft_id == null && record.base_revision === 0 && server.run?.draft_id != null));
    if (sameRun && record.base_revision === server.run?.revision) return 'safe';

    // Attachment and deletion also increment the draft revision, even when
    // answers are unchanged. A lost save acknowledgement can do the same.
    // Rebase only when the complete server form matches a known base or the
    // exact write we issued; never guess from revision numbers alone.
    if (sameRun && server.run?.revision > record.base_revision
        && (sameForm(record.base_form, server) || sameForm(record.sent_form, server))) return 'safe';

    return 'conflict';
}

const DB_NAME = 'tris-focus-v2-recovery';
const STORE = 'drafts';
// Existing IndexedDB v2 store name remains unchanged for backwards compatibility.
const PHOTO_STORE = 'photos';
const PHOTO_MAX_BYTES = 10 * 1024 * 1024;
// Match the server's accepted size, including full-length inspection videos.
// A successful transaction, not the size check, is proof of a local backup.
export const VIDEO_RECOVERY_MAX_BYTES = 100 * 1024 * 1024;
const STORAGE_TIMEOUT_MS = 60_000;
export function canCacheFocusMedia(file) {
    const type = String(file?.type ?? '').toLowerCase();
    const limit = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'].includes(type) ? PHOTO_MAX_BYTES
        : ['video/mp4', 'video/quicktime', 'video/webm'].includes(type) ? VIDEO_RECOVERY_MAX_BYTES : 0;
    return limit > 0 && Number.isFinite(file?.size) && file.size > 0 && file.size <= limit;
}
let opening = null;

function openDatabase() {
    if (!globalThis.indexedDB) return Promise.reject(new Error('IndexedDB unavailable'));
    if (opening) return opening;
    opening = new Promise((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, 2);
        let expired = false;
        const timeout = setTimeout(() => {
            expired = true;
            reject(new Error('IndexedDB open timed out'));
        }, STORAGE_TIMEOUT_MS);
        request.onupgradeneeded = () => {
            if (!request.result.objectStoreNames.contains(STORE)) {
                request.result.createObjectStore(STORE, { keyPath: 'scope' });
            }
            if (!request.result.objectStoreNames.contains(PHOTO_STORE)) {
                const photos = request.result.createObjectStore(PHOTO_STORE, { keyPath: 'key' });
                photos.createIndex('by_scope', 'scope', { unique: false });
            }
        };
        request.onsuccess = () => {
            clearTimeout(timeout);
            const db = request.result;
            if (expired) { db.close(); return; }
            db.onversionchange = () => {
                db.close();
                opening = null;
            };
            resolve(db);
        };
        request.onerror = () => { clearTimeout(timeout); reject(request.error || new Error('IndexedDB open failed')); };
        request.onblocked = () => { expired = true; clearTimeout(timeout); reject(new Error('IndexedDB is blocked')); };
    }).catch(error => {
        opening = null;
        throw error;
    });
    return opening;
}

async function transaction(mode, operation, storeName = STORE) {
    const db = await openDatabase();
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, mode);
        let request;
        try { request = operation(tx.objectStore(storeName)); }
        catch (error) { try { tx.abort(); } catch (_) {} reject(error); return; }
        let value;
        const timeout = setTimeout(() => {
            try { tx.abort(); } catch (_) {}
            reject(new Error('IndexedDB transaction timed out'));
        }, STORAGE_TIMEOUT_MS);
        request.onsuccess = () => { value = request.result; };
        tx.oncomplete = () => { clearTimeout(timeout); resolve(value); };
        tx.onerror = () => { clearTimeout(timeout); reject(tx.error || new Error('IndexedDB transaction failed')); };
        tx.onabort = () => { clearTimeout(timeout); reject(tx.error || new Error('IndexedDB transaction aborted')); };
    });
}

export async function readLocalRecovery(scope) {
    return transaction('readonly', store => store.get(scope));
}

export async function writeLocalRecovery(record) {
    return transaction('readwrite', store => store.put(record));
}

export async function deleteLocalRecovery(scope) {
    return transaction('readwrite', store => store.delete(scope));
}

/**
 * Coalesce rapid typing: an in-flight write is followed by only the newest
 * snapshot or delete. The order guarantees that a server acknowledgement's
 * delete cannot be overwritten by an older pending write.
 */
export function createLocalRecoveryQueue(writer) {
    let pending = null;
    let active = null;
    return function enqueue(operation) {
        pending = operation;
        if (active) return active;
        active = (async () => {
            while (pending !== null) {
                const next = pending;
                pending = null;
                await writer(next);
            }
        })().finally(() => { active = null; });
        return active;
    };
}


/**
 * Best-effort caching for all accepted photos and videos (up to 100 MiB).
 * Write one original at a time; quota and storage errors are not success.
 * A File/Blob is structured-cloned into IndexedDB, not base64/localStorage.
 *
 * Telegram WebView may evict its origin storage; callers MUST treat errors
 * here as a warning, not as proof that an unsent photo is safe.
 */
let photoWriteTail = Promise.resolve();
export function cacheFocusPhoto(options) {
    const write = photoWriteTail.then(() => writeFocusPhoto(options));
    photoWriteTail = write.catch(() => {});
    return write;
}
async function writeFocusPhoto({ scope, uploadId, runId, file, room, question }) {
    if (!scope || !/^[0-9a-f-]{36}$/i.test(uploadId) || !runId
        || !canCacheFocusMedia(file)
        || !Number.isInteger(room) || room < 0
        || !Number.isInteger(question) || question < 0) {
        throw new Error('Невозможно сохранить локальную копию этого медиафайла.');
    }
    const record = {
        key: scope + ':' + uploadId, scope, upload_id: uploadId, run_id: runId,
        room, question, name: String(file.name || 'photo.jpg'),
        mime: file.type, size: file.size, saved_at: Date.now(),
        // Safari/WebKit can reject structured-cloning File objects in
        // IndexedDB even when a plain Blob is supported. Store a slice of
        // the same bytes and preserve name/MIME separately for restoration.
        blob: file.slice(0, file.size, file.type),
    };
    await transaction('readwrite', store => store.put(record), PHOTO_STORE);
    return record;
}

export async function readCachedFocusPhotos(scope, now = Date.now(), activeRunId = null) {
    if (!scope) return [];
    const records = await transaction('readonly', store =>
        store.index('by_scope').getAll(scope), PHOTO_STORE);
    const valid = [];
    for (const record of records ?? []) {
        if (!record || !record.blob || record.blob.size !== record.size
            || !Number.isFinite(record.saved_at)
            || record.saved_at > now + 60000
            || (record.run_id !== activeRunId && now - record.saved_at > FOCUS_RECOVERY_MAX_AGE_MS)) {
            if (record?.upload_id) await forgetCachedFocusPhoto(scope, record.upload_id);
        } else {
            valid.push(record);
        }
    }
    return valid;
}

export async function forgetCachedFocusPhoto(scope, uploadId) {
    if (!scope || !uploadId) return;
    await transaction('readwrite', store => store.delete(scope + ':' + uploadId), PHOTO_STORE);
}
