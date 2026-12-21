import test from 'node:test';
import assert from 'node:assert/strict';
import { canRetryFocusFile } from '../../resources/js/focus-v2/media-upload.js';

const file = { name: 'evidence.mp4', size: 1024, type: 'video/mp4' };

test('allows an editable draft to retry a failed transfer', () => {
    assert.equal(canRetryFocusFile({ id: 'new-upload', file, status: 'error' }, true, null), true);
});

test('allows a failed registered transfer to retry after sign-off', () => {
    const registered = { id: 'upload-1', file, status: 'error', info: { upload_id: 'upload-1' } };
    assert.equal(canRetryFocusFile(registered, false, 123), true);
    assert.equal(canRetryFocusFile(registered, false, null), false);
});

test('allows reselected deferred evidence to retry after reopening review', () => {
    const deferred = { id: 'upload-2', file, status: 'error', record: { upload_id: 'upload-2' } };
    assert.equal(canRetryFocusFile(deferred, false, 123), true);
});

test('rejects unknown, mismatched and non-failed uploads after sign-off', () => {
    assert.equal(canRetryFocusFile({ id: 'unknown', file, status: 'error' }, false, 123), false);
    assert.equal(canRetryFocusFile({ id: 'mismatch', file, status: 'error', record: { upload_id: 'other' } }, false, 123), false);
    assert.equal(canRetryFocusFile({ id: 'registered', file, status: 'cancelled', info: { upload_id: 'registered' } }, false, 123), false);
    assert.equal(canRetryFocusFile({ id: 'registered', status: 'error', info: { upload_id: 'registered' } }, false, 123), false);
});

import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { parse } from '@vue/compiler-sfc';

test('Focus V2 starts a queued photo and retries it after reconnecting', async () => {
    const source = readFileSync('resources/js/focus-v2/FocusV2App.vue', 'utf8');
    const script = parse(source).descriptor.scriptSetup.content;
    const queue = script.slice(script.indexOf('let activeTransfers'), script.indexOf('let attachQueue'));
    const fn = name => script.match(new RegExp('function ' + name + '\\([\\s\\S]*?\\n\\}'))[0];
    const photo = { id: 'a', status: 'queued', file: { type: 'image/jpeg', size: 1024 } };
    const calls = [];
    const context = vm.createContext({
        ref: value => ({ value }), uploads: { value: [photo] }, connectionOnline: { value: true },
        canEdit: { value: true }, resetting: { value: false }, stage: { value: 'editing' },
        outstandingMedia: { value: 1 }, finalResult: { value: null }, canRetryFocusFile,
        clearTimeout, setTimeout, autoAttachReadyDraftFiles() {},
        async sendOne(item) { calls.push(item.id); item.status = 'error'; },
    });
    vm.runInContext([queue, fn('pumpTransfers'), fn('clearPhotoRetry'), fn('retryFile')].join('\n'), context);
    context.pumpTransfers();
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(calls, ['a']);
    context.connectionOnline.value = false;
    context.retryFile(photo);
    assert.equal(photo.status, 'queued');
    context.connectionOnline.value = true;
    context.pumpTransfers();
    assert.deepEqual(calls, ['a', 'a']);
});
