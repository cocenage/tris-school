import test from 'node:test';
import assert from 'node:assert/strict';
import { academySearch } from '../../resources/js/academy-search.js';

// Older Node releases do not expose the browser navigator global.
if (typeof globalThis.navigator === 'undefined') {
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true });
}

function setup() {
    const search = academySearch({ allowHistory: false });
    search.scrollToResults = () => {};
    search.saveQuery = () => {};
    const requests = [];
    search.$wire = { $call: (...args) => new Promise(resolve => requests.push({ args, resolve })) };
    return { search, requests };
}

test('deduplicates an in-flight query and does not repeat completed search', async () => {
    const { search, requests } = setup();
    search.query = 'контроль';
    const first = search.runSearch();
    await search.runSearch();
    assert.equal(requests.length, 1);
    requests[0].resolve({ ok: true });
    await first;
    await search.runSearch();
    assert.equal(requests.length, 1);
    clearTimeout(search.historyTimer);
    clearTimeout(search.loadingTimer);
    clearTimeout(search.requestTimeout);
    clearTimeout(search.debounce);
});

test('keeps accepted results during loading and rejects mismatched server results', async () => {
    const { search, requests } = setup();
    search.query = 'отпуск';
    const first = search.runSearch();
    requests[0].resolve({ ok: true });
    await first;
    assert.equal(search.canShowResults('отпуск', ''), true);
    search.queueSearch('выходной');
    const second = search.runSearch();
    assert.equal(search.canShowResults('отпуск', ''), true);
    assert.equal(search.canShowResults('выходной', ''), false);
    requests[1].resolve({ ok: true });
    await second;
    assert.equal(search.canShowResults('отпуск', ''), false);
    assert.equal(search.canShowResults('выходной', ''), true);
    clearTimeout(search.historyTimer);
    clearTimeout(search.loadingTimer);
    clearTimeout(search.requestTimeout);
    clearTimeout(search.debounce);
});

test('clearing a query invalidates old results even if a response arrives later', async () => {
    const { search, requests } = setup();
    search.query = 'отпуск';
    const first = search.runSearch();
    search.focused = true;
    search.queueSearch('');
    requests[0].resolve({ ok: true });
    await first;
    assert.equal(search.pending, false);
    assert.equal(search.canShowResults('отпуск', ''), false);
    clearTimeout(search.historyTimer);
    clearTimeout(search.loadingTimer);
    clearTimeout(search.requestTimeout);
    clearTimeout(search.debounce);
});


test('expands a category and returns to all results for the same query', async () => {
    const { search, requests } = setup();
    search.query = 'контроль';

    const initial = search.runSearch();
    requests[0].resolve({ ok: true });
    await initial;
    assert.equal(search.canShowResults('контроль', ''), true);

    const expanded = search.runSearch('controls');
    assert.equal(requests[1].args[2], 'controls');
    assert.equal(search.canShowResults('контроль', ''), true);
    requests[1].resolve({ ok: true });
    await expanded;
    assert.equal(search.pending, false);
    assert.equal(search.canShowResults('контроль', 'controls'), true);
    assert.equal(search.canShowResults('контроль', ''), false);

    const all = search.runSearch();
    assert.equal(requests[2].args[2], '');
    requests[2].resolve({ ok: true });
    await all;
    assert.equal(search.canShowResults('контроль', ''), true);
    assert.equal(search.canShowResults('контроль', 'controls'), false);

    clearTimeout(search.historyTimer);
    clearTimeout(search.loadingTimer);
    clearTimeout(search.requestTimeout);
    clearTimeout(search.debounce);
});


test('explicit Menu tap exits search without clearing history or focusing the input', async () => {
    const { search, requests } = setup();
    search.history = ['контроль'];
    search.focused = true;
    search.query = 'контроль';
    let blurred = false;
    search.$refs = { searchInput: { blur: () => { blurred = true; } } };
    search.startTyping = () => {};
    const inFlight = search.runSearch();
    search.resetMenu();
    requests[0].resolve({ ok: true });
    await inFlight;
    assert.equal(search.query, '');
    assert.equal(search.focused, false);
    assert.equal(search.pending, false);
    assert.equal(search.canShowResults('контроль', ''), false);
    assert.equal(blurred, true);
    assert.deepEqual(search.history, ['контроль']);
    clearTimeout(search.historyTimer);
    clearTimeout(search.loadingTimer);
    clearTimeout(search.requestTimeout);
    clearTimeout(search.debounce);
});
