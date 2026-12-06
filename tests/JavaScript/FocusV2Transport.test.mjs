import test from 'node:test';
import assert from 'node:assert/strict';
import {
    FOCUS_CHUNK_BYTES, allowedFocusFile, transferFocusFile,
} from '../../resources/js/focus-v2/media-upload.js';

const reply = (body, status = 200) => ({
    ok: status >= 200 && status < 300,
    status,
    async json() { return body; },
});

const fileOfSize = (size, name = 'evidence.mp4', type = 'video/mp4') => ({
    size, name, type,
    slice(start, end) { return { size: end - start }; },
});

const draft = {
    control_id: 4, draft_id: 15, run_id: '00000000-0000-4000-8000-000000000001',
    schema_version: 'a'.repeat(64),
};
const urls = {
    chunk_base: '/upload/chunks',
    complete: '/upload/complete',
    attach: '/upload/attach',
};
function transfer(file, extra = {}) {
    return transferFocusFile({
        file, startUrl: '/upload/start', uploadId: 'upload-17', draft,
        room: 1, question: 0, csrf: 'test-csrf',
        signal: new AbortController().signal,
        onProgress() {},
        ...extra,
    });
}

test('resume skips chunks acknowledged by server following an interrupted transfer', async () => {
    const original = globalThis.fetch;
    const file = fileOfSize(FOCUS_CHUNK_BYTES * 6 + 13);
    const received = new Set();
    const sent = [];
    let failedChunkAttempts = 0;
    globalThis.fetch = async (url, options) => {
        const path = String(url);
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'test-csrf');
        if (path === '/upload/start') {
            const data = JSON.parse(options.body);
            assert.equal(data.upload_id, 'upload-17');
            assert.equal(data.size, file.size);
            return reply({ status: 'pending', received: [...received], chunk_bytes: FOCUS_CHUNK_BYTES,
                total_chunks: 7, urls });
        }
        if (path.startsWith('/upload/chunks/')) {
            const index = Number(path.split('/').pop());
            assert.equal(options.method, 'PUT');
            assert.equal(options.body.size, Math.min(FOCUS_CHUNK_BYTES, file.size - index * FOCUS_CHUNK_BYTES));
            sent.push(index);
            if (index === 3 && failedChunkAttempts < 3) {
                failedChunkAttempts++;
                throw new TypeError('Network disconnected');
            }
            received.add(index);
            return reply({});
        }
        if (path === '/upload/complete') {
            assert.equal(received.size, 7);
            return reply({ status: 'ready', urls });
        }
        throw new Error('Unexpected URL: ' + path);
    };
    try {
        const progress = [];
        await assert.rejects(transfer(file, { onProgress: p => progress.push(p) }), /Network disconnected/);
        assert.deepEqual([...received], [0, 1, 2]);
        const result = await transfer(file, { onProgress: p => progress.push(p) });
        assert.equal(result.status, 'ready');
        assert.deepEqual(sent, [0, 1, 2, 3, 3, 3, 3, 4, 5, 6]);
        assert.equal(progress.at(-1), 100);
    } finally {
        globalThis.fetch = original;
    }
});

test('supports a 100 MiB video in 1 MiB requests without sending a 100 MiB POST', async () => {
    const original = globalThis.fetch;
    const file = fileOfSize(100 * 1024 * 1024);
    let parts = 0;
    let maxBody = 0;
    globalThis.fetch = async (url, options) => {
        if (url === '/upload/start') {
            assert.equal(options.method, 'POST');
            assert.equal(JSON.parse(options.body).size, file.size);
            return reply({ status: 'pending', received: [], chunk_bytes: FOCUS_CHUNK_BYTES,
                total_chunks: 100, urls });
        }
        if (String(url).startsWith('/upload/chunks/')) {
            parts++;
            maxBody = Math.max(maxBody, options.body.size);
            return reply({});
        }
        if (url === '/upload/complete') return reply({ status: 'ready', urls });
        throw new Error('Unexpected request');
    };
    try {
        assert.equal(allowedFocusFile(file), '');
        assert.equal((await transfer(file)).status, 'ready');
        assert.equal(parts, 100);
        assert.equal(maxBody, 1024 * 1024);
        assert.match(allowedFocusFile(fileOfSize(file.size + 1)), /100 МБ/);
    } finally {
        globalThis.fetch = original;
    }
});

test('automatically retries a single transient chunk error without asking for file reselection', async () => {
    const original = globalThis.fetch;
    const file = fileOfSize(FOCUS_CHUNK_BYTES + 7);
    let attempts = 0;
    const notices = [];
    globalThis.fetch = async url => {
        if (url === '/upload/start') return reply({
            status: 'pending', received: [], chunk_bytes: FOCUS_CHUNK_BYTES,
            total_chunks: 2, urls,
        });
        if (String(url).endsWith('/chunks/0')) {
            attempts++;
            return reply(attempts === 1 ? { message: 'Temporary gateway failure' } : {}, attempts === 1 ? 503 : 200);
        }
        if (String(url).endsWith('/chunks/1')) return reply({});
        if (url === '/upload/complete') return reply({ status: 'ready', urls });
        throw new Error('Unexpected request: ' + url);
    };
    try {
        const result = await transfer(file, { onRetry: notice => notices.push(notice) });
        assert.equal(result.status, 'ready');
        assert.equal(attempts, 2);
        assert.equal(notices.length, 1);
        assert.match(notices[0].label, /части/);
    } finally {
        globalThis.fetch = original;
    }
});

test('does not retry permission errors or permanently invalid media chunks', async () => {
    const original = globalThis.fetch;
    let requests = 0;
    globalThis.fetch = async url => {
        if (url === '/upload/start') {
            requests++;
            return reply({ message: 'Access denied' }, 403);
        }
        throw new Error('Unexpected request');
    };
    try {
        await assert.rejects(transfer(fileOfSize(FOCUS_CHUNK_BYTES)), { status: 403, message: 'У вас нет доступа к этому действию.' });
        assert.equal(requests, 1);
    } finally {
        globalThis.fetch = original;
    }
});

test('retries out-of-order receipts and never uploads already confirmed chunks', async () => {
    const original = globalThis.fetch;
    const file = fileOfSize(FOCUS_CHUNK_BYTES * 2 + 5);
    const sent = [];
    globalThis.fetch = async (url, options) => {
        if (url === '/upload/start') return reply({
            status: 'pending', received: [0, 2], chunk_bytes: FOCUS_CHUNK_BYTES,
            total_chunks: 3, urls,
        });
        if (String(url).startsWith('/upload/chunks/')) {
            sent.push(Number(String(url).split('/').pop()));
            return reply({});
        }
        if (url === '/upload/complete') return reply({ status: 'ready', urls });
        throw new Error('Unexpected request');
    };
    try {
        await transfer(file);
        assert.deepEqual(sent, [1]);
    } finally {
        globalThis.fetch = original;
    }
});

test('rejects inconsistent upload parameters and a failed final assembly', async () => {
    const original = globalThis.fetch;
    const file = fileOfSize(FOCUS_CHUNK_BYTES);
    try {
        globalThis.fetch = async () => reply({
            status: 'pending', received: [], chunk_bytes: FOCUS_CHUNK_BYTES,
            total_chunks: 99, urls,
        });
        await assert.rejects(transfer(file), /некорректные параметры/);
        globalThis.fetch = async (url) => {
            if (url === '/upload/start') return reply({
                status: 'pending', received: [0], chunk_bytes: FOCUS_CHUNK_BYTES,
                total_chunks: 1, urls,
            });
            if (url === '/upload/complete') return reply({ status: 'error', urls });
            throw new Error('Unexpected request');
        };
        await assert.rejects(transfer(file), /не подтвердил готовность/);
    } finally {
        globalThis.fetch = original;
    }
});

test('dock progress retains attached bytes when the queue removes a completed file', async () => {
    const { createDockTransferProgress } = await import('../../resources/js/focus-v2/dock-transfer-progress.mjs');
    const tracker = createDockTransferProgress();
    const a = { id: 'a', status: 'attaching', file: { size: 100 }, progress: 100 };
    const b = { id: 'b', status: 'uploading', file: { size: 100 }, progress: 20 };
    assert.deepEqual(tracker.read([a, b]), { count: 2, percent: 60 });
    tracker.complete(a);
    assert.deepEqual(tracker.read([b]), { count: 1, percent: 60 });
    b.progress = 60;
    assert.deepEqual(tracker.read([b]), { count: 1, percent: 80 });
    assert.deepEqual(tracker.read([]), { count: 0, percent: 0 });
    assert.deepEqual(tracker.read([{ ...b, progress: 20 }]), { count: 1, percent: 20 });
});

test('dock progress excludes cancelled files and never shows 100 before attachment', async () => {
    const { createDockTransferProgress } = await import('../../resources/js/focus-v2/dock-transfer-progress.mjs');
    const tracker = createDockTransferProgress();
    const a = { id: 'a', status: 'attaching', file: { size: 100 }, progress: 100 };
    const b = { id: 'b', status: 'cancelled', file: { size: 100 }, progress: 0 };
    assert.deepEqual(tracker.read([a, b]), { count: 1, percent: 99 });
    tracker.reset();
    assert.deepEqual(tracker.read([{ ...a, status: 'error', progress: 40 }]), { count: 1, percent: 40 });
});


test('419 refreshes CSRF once and replays the exact confirmed reset request', async () => {
    const { createFocusSession } = await import('../../resources/js/focus-v2/session.js');
    const requests = [];
    const body = JSON.stringify({ draft_id: 7, run_id: 'same-run', expected_revision: 4 });
    const csrf = createFocusSession({ token: 'old', endpoint: '/session', viewerId: 42, origin: 'https://academy.test',
        fetcher: async (url, opts) => {
            requests.push([url, opts.headers['X-CSRF-TOKEN'], opts.body]);
            if (url === '/session') return reply({ viewer_id: 42, csrf_token: 'fresh' });
            return opts.headers['X-CSRF-TOKEN'] === 'fresh' ? reply({ reset: true }) : reply({}, 419);
        } });
    assert.equal((await csrf.request('/reset', { method: 'POST', body })).status, 200);
    assert.deepEqual(requests, [['/reset', 'old', body], ['/session', undefined, undefined], ['/reset', 'fresh', body]]);
    assert.equal(csrf.value, 'fresh');
});

test('CSRF recovery never replays a draft after the account changed or logged out', async () => {
    const { createFocusSession } = await import('../../resources/js/focus-v2/session.js');
    for (const refreshReply of [reply({viewer_id: 43, csrf_token: 'fresh'}), reply({}, 401)]) {
        let writes = 0;
        const csrf = createFocusSession({ token: 'old', endpoint: '/session', viewerId: 42, origin: 'https://academy.test',
            fetcher: async url => url === '/session' ? refreshReply : (writes++, reply({}, 419)) });
        await assert.rejects(csrf.request('/reset', {method:'POST', body:'{}'}), {status:401});
        assert.equal(writes, 1);
    }
});

test('CSRF retry is bounded even when the fresh token is rejected', async () => {
    const { createFocusSession } = await import('../../resources/js/focus-v2/session.js');
    let writes = 0, refreshes = 0;
    const csrf = createFocusSession({ token: 'old', endpoint: '/session', viewerId: 42, origin: 'https://academy.test',
        fetcher: async url => url === '/session' ? (refreshes++, reply({viewer_id:42,csrf_token:'fresh'})) : (writes++,reply({},419)) });
    assert.equal((await csrf.request('/reset', {method:'POST'})).status,419);
    assert.equal(writes,2);
    assert.equal(refreshes,1);
});


test('failed Android worker falls back to the same reserved upload and only sends missing bytes', async () => {
    const originalFetch = globalThis.fetch;
    const originalBridge = globalThis.Capacitor;
    let reservations = 0;
    const chunks = [];
    globalThis.Capacitor = {
        isNativePlatform: () => true, getPlatform: () => 'android', isPluginAvailable: () => true,
        Plugins: { TrisBackgroundMedia: { status: async () => ({state:'failed'}) } },
    };
    globalThis.fetch = async (url, options) => {
        if (url === '/upload/start') {
            reservations++;
            assert.equal(JSON.parse(options.body).upload_id, 'upload-17');
            return reply({status:'pending', received: reservations > 1 ? [0] : [], chunk_bytes: FOCUS_CHUNK_BYTES,
                total_chunks:2, urls:{...urls,status:'/upload/status'}});
        }
        if (url === '/upload/status') return reply({status:'pending',received:[0],total_chunks:2});
        if (String(url).startsWith('/upload/chunks/')) { chunks.push(url); return reply({}); }
        if (url === '/upload/complete') return reply({status:'ready',urls});
        throw new Error('Unexpected request '+url);
    };
    try {
        const result = await transfer(fileOfSize(FOCUS_CHUNK_BYTES+7), {nativeStaged:true});
        assert.equal(result.status,'ready');
        assert.equal(reservations,2);
        assert.deepEqual(chunks,['/upload/chunks/1']);
    } finally {
        globalThis.fetch = originalFetch;
        if (originalBridge === undefined) delete globalThis.Capacitor; else globalThis.Capacitor = originalBridge;
    }
});

test('native transfer does not fall back after server permission failure', async () => {
    const originalFetch = globalThis.fetch;
    const originalBridge = globalThis.Capacitor;
    let reservations=0;
    globalThis.Capacitor = {
        isNativePlatform: () => true, getPlatform: () => 'android', isPluginAvailable: () => true,
        Plugins: {TrisBackgroundMedia:{status:async()=>({state:'failed'})}},
    };
    globalThis.fetch = async url => {
        if(url==='/upload/start') { reservations++; return reply({status:'pending',urls:{...urls,status:'/upload/status'}}); }
        return reply({},403);
    };
    try {
        await assert.rejects(transfer(fileOfSize(100),{nativeStaged:true}),{status:403});
        assert.equal(reservations,1);
    } finally {
        globalThis.fetch=originalFetch;
        if(originalBridge===undefined) delete globalThis.Capacitor; else globalThis.Capacitor=originalBridge;
    }
});


test('media chunk rejected with 419 refreshes the session and sends identical bytes once', async () => {
    const { createFocusSession } = await import('../../resources/js/focus-v2/session.js');
    const sent = [];
    let refreshes = 0;
    const session = createFocusSession({token:'old', endpoint:'/session', viewerId:42, origin:'https://academy.test',
        fetcher: async (url, opts) => {
            if (url === '/session') { refreshes++; return reply({viewer_id:42,csrf_token:'fresh'}); }
            if (url === '/upload/start') return reply({status:'pending',received:[],chunk_bytes:FOCUS_CHUNK_BYTES,total_chunks:1,urls});
            if (url === '/upload/chunks/0') {
                sent.push({body:opts.body, token:opts.headers['X-CSRF-TOKEN']});
                return reply({},sent.length===1?419:200);
            }
            if (url === '/upload/complete') return reply({status:'ready',urls});
            throw new Error('Unexpected request '+url);
        }});
    const result = await transfer(fileOfSize(100),{csrf:session});
    assert.equal(result.status,'ready');
    assert.equal(refreshes,1);
    assert.deepEqual(sent.map(v=>v.token),['old','fresh']);
    assert.equal(sent[0].body,sent[1].body);
});
