import test from 'node:test';
import assert from 'node:assert/strict';
import { backgroundMediaPlugin, transferRegisteredInBackground } from '../../resources/js/focus-v2/background-media.js';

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
