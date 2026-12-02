import { test } from 'node:test';
import assert from 'node:assert/strict';
import { claimBirthday } from '../../resources/js/pulse/birthday.js';

test('confetti runs once per celebration key, including across saved visits', () => {
    const data = new Map([['tris.focus.birthday.seen', JSON.stringify(['saved-account-day'])]]);
    const storage = { getItem: key => data.get(key), setItem: (key, value) => data.set(key, value) };
    assert.equal(claimBirthday(null, storage), false);
    assert.equal(claimBirthday('saved-account-day', storage), false);
    assert.equal(claimBirthday('account-a-year', storage), true);
    assert.equal(claimBirthday('account-a-year', storage), false);
    assert.equal(claimBirthday('account-b-year', storage), true);
    assert.ok(JSON.parse(data.get('tris.focus.birthday.seen')).includes('account-a-year'));
});

test('blocked storage does not replay confetti within the current session', () => {
    const storage = { getItem() { throw new Error('blocked'); } };
    assert.equal(claimBirthday('restricted', storage), true);
    assert.equal(claimBirthday('restricted', storage), false);
});
