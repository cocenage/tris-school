import test from 'node:test';
import assert from 'node:assert/strict';
import { readWorkPosition, saveWorkPosition, clearWorkPosition } from '../../resources/js/focus-v2/work-position.js';

function storage() {
    const data = new Map();
    return {getItem: key => data.get(key), setItem: (key, value) => data.set(key, value), removeItem: key => data.delete(key)};
}
const rooms = [{items: [{}, {}]}];
const position = {stage: 'questions', room: 0, question: 1};
test('resume the same run and user, not another account or draft', () => {
    const store = storage();
    saveWorkPosition(store, 'user-1', 'run-1', position, 1000);
    assert.deepEqual(readWorkPosition(store, 'user-1', 'run-1', rooms, 1001), position);
    assert.equal(readWorkPosition(store, 'user-2', 'run-1', rooms, 1001), null);
    assert.equal(readWorkPosition(store, 'user-1', 'run-2', rooms, 1001), null);
});
test('ignore coordinates from an incompatible schema or expired run', () => {
    const store = storage();
    saveWorkPosition(store, 'user-1', 'run-1', position, 1000);
    assert.equal(readWorkPosition(store, 'user-1', 'run-1', [{items: [{}]}], 1001), null);
    assert.equal(readWorkPosition(store, 'user-1', 'run-1', rooms, 1000 + 8 * 86400000), null);
});
test('clear only the matching run, and tolerate unavailable storage', () => {
    const store = storage();
    saveWorkPosition(store, 'user-1', 'run-1', position, 1000);
    clearWorkPosition(store, 'user-1', 'run-2');
    assert.deepEqual(readWorkPosition(store, 'user-1', 'run-1', rooms, 1001), position);
    clearWorkPosition(store, 'user-1', 'run-1');
    assert.equal(readWorkPosition(store, 'user-1', 'run-1', rooms, 1001), null);
    const unavailable = {getItem() { throw new Error('storage'); }, setItem() { throw new Error('storage'); }};
    assert.doesNotThrow(() => saveWorkPosition(unavailable, 'user-1', 'run-1', position));
    assert.equal(readWorkPosition(unavailable, 'user-1', 'run-1', rooms), null);
});
