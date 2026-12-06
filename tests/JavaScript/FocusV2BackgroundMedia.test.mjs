import test from 'node:test';
import assert from 'node:assert/strict';
import { backgroundMediaPlugin, stageBackgroundFile, transferRegisteredInBackground, armNativeControlPicker, nativeControlPickerAccept } from '../../resources/js/focus-v2/background-media.js';

test('native transfer is opt-in and Android-only', () => {
    const original = globalThis.Capacitor;
    const plugin = {};
    try {
        delete globalThis.Capacitor;
        assert.equal(backgroundMediaPlugin(), null);
        globalThis.Capacitor = {
            isNativePlatform: () => true,
            getPlatform: () => 'ios',
            isPluginAvailable: () => true,
            Plugins: { TrisBackgroundMedia: plugin },
        };
        assert.equal(backgroundMediaPlugin(), null);
        globalThis.Capacitor.getPlatform = () => 'android';
        assert.equal(backgroundMediaPlugin(), plugin);
        globalThis.Capacitor.isPluginAvailable = () => false;
        assert.equal(backgroundMediaPlugin(), null);
    } finally {
        if (original === undefined) delete globalThis.Capacitor;
        else globalThis.Capacitor = original;
    }
});

test('already staged bytes are not sent twice; success requires the server receipt', async () => {
    const calls = [];
    const file = new Blob(['abc']);
    const info = { urls: { status: '/status' } };
    const plugin = {
        prepare: async ({size}) => { calls.push('prepare'); return {offset: size}; },
        append: async () => assert.fail('Already staged'),
        enqueue: async () => { calls.push('enqueue'); },
        status: async () => assert.fail('Server receipt is authoritative'),
    };
    const result = await transferRegisteredInBackground({
        plugin, file, uploadId: 'id', csrf: 'token', info,
        signal: new AbortController().signal,
        request: async (url, method) => {
            calls.push('receipt');
            assert.equal(url, '/status');
            assert.equal(method, 'GET');
            return {status: 'ready'};
        },
        onProgress: value => calls.push(value),
    });
    assert.equal(result.status, 'ready');
    assert.deepEqual(calls, ['prepare', 'enqueue', 'receipt', 100]);
});

test('failed native job is not reported as successfully uploaded', async () => {
    const plugin = {
        prepare: async ({size}) => ({offset: size}),
        enqueue: async () => {},
        status: async () => ({state: 'failed'}),
    };
    await assert.rejects(transferRegisteredInBackground({
        plugin, file: new Blob(['abc']), uploadId: 'id', csrf: 'token',
        info: {urls: {status: '/status'}},
        signal: new AbortController().signal,
        request: async () => ({status: 'pending', received: [], total_chunks: 1}),
        onProgress: value => assert.notEqual(value, 100),
    }), /приостановлена/);
});

test('abort before enqueue does not schedule an unconfirmed file', async () => {
    const controller = new AbortController();
    controller.abort();
    await assert.rejects(transferRegisteredInBackground({
        plugin: {
            prepare: async ({size}) => ({offset: size}),
            enqueue: async () => assert.fail('Aborted'),
        },
        file: new Blob(['abc']), uploadId: 'id', csrf: 'token',
        info: {urls: {status: '/status'}},
        signal: controller.signal,
        request: async () => assert.fail('Aborted'),
        onProgress: () => assert.fail('Aborted'),
    }), error => error.name === 'AbortError');
});

test('native reservation metadata is staged before the network job is enqueued', async () => {
    const calls = [];
    const file = new Blob(['abc']);
    const registration = {upload_id: 'id', draft_id: 7, run_id: 'run', size: file.size};
    await stageBackgroundFile({
        plugin: {
            prepare: async value => {
                calls.push('prepare');
                assert.deepEqual(JSON.parse(value.registration), registration);
                assert.equal(value.scope, 'scope');
                return {offset: file.size};
            },
            append: async () => assert.fail('Already persisted'),
            enqueue: async () => { calls.push('enqueue'); },
        },
        file, uploadId: 'id', csrf: 'token', scope: 'scope', registration,
        signal: new AbortController().signal,
    });
    assert.deepEqual(calls, ['prepare', 'enqueue']);
});

test('foreground polling never copies a job that was already staged', async () => {
    const result = await transferRegisteredInBackground({
        plugin: { prepare: async () => assert.fail('Duplicate staging') },
        nativeStaged: true, file: new Blob(['abc']), uploadId: 'id', csrf: 'token',
        info: {urls: {status: '/status'}},
        signal: new AbortController().signal,
        request: async () => ({status: 'attached'}),
        onProgress: value => assert.equal(value, 100),
    });
    assert.equal(result.status, 'attached');
});


test('direct picker authorizes the exact run and question without exposing session metadata in accept', async () => {
    const token = '10000000-0000-4000-8000-000000000001';
    const run = {id: '20000000-0000-4000-8000-000000000001', draft_id: 7};
    const control = {id: 3, schema_version: 'a'.repeat(64)};
    const scope = 'focus-v2:1:3:' + control.schema_version;
    const value = await armNativeControlPicker({
        plugin: {armPicker: async request => {
            assert.deepEqual(request, {scope, runId: run.id, draftId: 7, controlId: 3,
                schemaVersion: control.schema_version, room: 2, question: 1, limit: 6,
                csrf: 'session-token', testMode: false});
            return {token};
        }}, scope, run, control, room: 2, question: 1, limit: 6, csrf: 'session-token', testMode: false,
    });
    const accept = nativeControlPickerAccept('application/x-tris-gallery-6,image/jpeg,application/x-tris-job-stale', value);
    assert.equal(accept, 'application/x-tris-gallery-6,image/jpeg,application/x-tris-job-' + token);
    assert.ok(!accept.includes('session-token'));
    assert.ok(!accept.includes(run.id));
    await assert.rejects(armNativeControlPicker({
        plugin: {armPicker: async () => ({token: 'invalid'})},
        scope, run, control, room: 2, question: 1, limit: 6, csrf: 'session-token',
    }), /подготовить/);
});
