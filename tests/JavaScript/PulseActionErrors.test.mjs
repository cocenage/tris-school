import test from 'node:test';
import assert from 'node:assert/strict';
import { actionErrorMessage, networkActionError } from '../../resources/js/pulse/action-errors.js';

test('expired sessions and permissions have different recovery guidance', () => {
    assert.match(actionErrorMessage(401, 'fallback'), /Сессия истекла/);
    assert.match(actionErrorMessage(419, 'fallback'), /Сессия истекла/);
    assert.match(actionErrorMessage(403, 'fallback'), /нет доступа/);
});
test('stale data, rate limit and validation are distinguished', () => {
    assert.match(actionErrorMessage(409, 'fallback'), /Обновите/);
    assert.match(actionErrorMessage(404, 'fallback'), /Обновите/);
    assert.match(actionErrorMessage(429, 'fallback'), /позже/);
    assert.equal(actionErrorMessage(422, 'fallback', {reason: ['Укажите причину.']}), 'Укажите причину.');
});
test('server exceptions are not shown to users and offline is explicit', () => {
    assert.equal(actionErrorMessage(500, 'fallback', {error:['SQLSTATE']}), 'fallback');
    assert.match(networkActionError(false, 'fallback'), /Нет интернета/);
    assert.equal(networkActionError(true, 'fallback'), 'fallback');
});
