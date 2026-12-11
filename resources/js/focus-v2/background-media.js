import { focusCsrfValue } from './session.js';

// DEV-only native transfer. A server reservation is required before enqueue;
// the native worker deliberately does not own the draft revision.
export function backgroundMediaPlugin() {
    const bridge = globalThis.Capacitor;
    return bridge?.isNativePlatform?.() && bridge?.getPlatform?.() === 'android'
        && bridge?.isPluginAvailable?.('TrisBackgroundMedia')
        ? bridge.Plugins?.TrisBackgroundMedia : null;
}

// The token is one-time, expires natively and is only an opaque picker
// capability. Never put draft identity, session cookies or CSRF in accept.
export async function armNativeControlPicker({ plugin, scope, run, control, room, question, limit, csrf, testMode }) {
    const result = await plugin.armPicker({
        scope, runId: run.id, draftId: run.draft_id,
        controlId: control.id, schemaVersion: control.schema_version,
        room, question, limit, csrf: focusCsrfValue(csrf), testMode: !!testMode,
    });
    if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(result?.token ?? '')) {
        throw new Error('Не удалось подготовить выбор материалов.');
    }
    return result.token;
}

export function nativeControlPickerAccept(accept, token) {
    return [...String(accept).split(',').filter(value => !value.trim().startsWith('application/x-tris-job-')),
        'application/x-tris-job-' + token].join(',');
}

function checkAbort(signal) {
    if (signal?.aborted) throw new DOMException('Cancelled', 'AbortError');
}
function encode(blob) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onerror = () => reject(reader.error || new Error('Не удалось прочитать файл.'));
        reader.onload = () => resolve(String(reader.result).split(',')[1] || '');
        reader.readAsDataURL(blob);
    });
}
function pause(ms, signal) {
    return new Promise((resolve, reject) => {
        if (signal?.aborted) { reject(new DOMException('Cancelled', 'AbortError')); return; }
        const abort = () => { clearTimeout(timer); reject(new DOMException('Cancelled', 'AbortError')); };
        const timer = setTimeout(() => { signal?.removeEventListener('abort', abort); resolve(); }, ms);
        signal?.addEventListener('abort', abort, { once: true });
    });
}

export async function stageBackgroundFile({ plugin, file, uploadId, csrf, signal, scope, registration }) {
    checkAbort(signal);
    const { offset } = await plugin.prepare({
        uploadId, size: file.size, csrf: focusCsrfValue(csrf),
        ...(registration ? { scope, registration: JSON.stringify(registration) } : {}),
    });
    if (!Number.isSafeInteger(offset) || offset < 0 || offset > file.size) throw new Error('Не удалось подготовить локальный файл.');
    for (let position = offset; position < file.size; position += 512 * 1024) {
        checkAbort(signal);
        const data = await encode(file.slice(position, Math.min(file.size, position + 512 * 1024)));
        checkAbort(signal);
        await plugin.append({ uploadId, offset: position, data });
    }
    checkAbort(signal);
    await plugin.enqueue({ uploadId });
}

export async function transferRegisteredInBackground({ plugin, file, uploadId, csrf, info, signal, request, onProgress, nativeStaged = false }) {
    if (!nativeStaged) {
        try {
            await stageBackgroundFile({ plugin, file, uploadId, csrf, signal });
        } catch (error) {
            checkAbort(signal);
            // An enqueue acknowledgement may have been lost. Only fall back
            // when the worker is known not to be active.
            const state = await plugin.status({ uploadId }).catch(() => null);
            if (!state || state.state === 'active') throw error;
            if (!['failed', 'missing', 'ready'].includes(state.state)) throw error;
            const unavailable = new Error('Фоновый модуль недоступен. Продолжаем загрузку в приложении.');
            unavailable.code = 'native_transport_unavailable';
            throw unavailable;
        }
    }

    let refreshedNative = false;
    // Poll the authoritative server receipt. The worker does not need this
    // loop to be alive, and the next page can inspect the same upload ID.
    for (;;) {
        checkAbort(signal);
        const latest = await request(info.urls.status, 'GET', undefined, csrf, signal);
        if (latest.status === 'ready' || latest.status === 'attached') {
            onProgress(100);
            return latest;
        }
        if (latest.status !== 'pending') throw new Error('Загрузка больше не активна.');
        const received = Array.isArray(latest.received) ? latest.received.length : 0;
        if (latest.total_chunks > 0) onProgress(Math.min(90, Math.round(85 * received / latest.total_chunks)));
        const native = await plugin.status({ uploadId });
        if (native.state === 'failed' && !refreshedNative && typeof csrf?.refresh === 'function' && typeof plugin.resume === 'function') {
            refreshedNative = true;
            await csrf.refresh();
            checkAbort(signal);
            const resumed = await plugin.resume({ uploadId, csrf: focusCsrfValue(csrf) });
            if (resumed?.resumed) { await pause(2500, signal); continue; }
        }
        if (['failed', 'missing', 'ready'].includes(native.state)) {
            const error = new Error('Фоновая загрузка приостановлена. Продолжаем в приложении.');
            error.code = 'native_transport_unavailable';
            throw error;
        }
        await pause(2500, signal);
    }
}

export async function cancelBackgroundMedia(uploadId) {
    const plugin = backgroundMediaPlugin();
    if (plugin) await plugin.cancel({ uploadId });
}
export async function discardCancelledBackgroundMedia(uploadId) {
    const plugin = backgroundMediaPlugin();
    if (plugin) await plugin.discardCancelled({ uploadId });
}
