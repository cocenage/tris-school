import test from 'node:test';
import assert from 'node:assert/strict';
import { focusResponseError, focusErrorMessage } from '../../resources/js/focus-v2/errors.js';

test('localizes Laravel validation with the actual field name', () => {
    const error = focusResponseError(422, {errors: {'setup.apartment_id': ['The setup.apartment id field is required.']}});
    assert.equal(error.message, 'Заполните поле «квартира».');
    assert.equal(error.status, 422);
    assert.ok(error.fields['setup.apartment_id']);
});
test('retains existing Russian validation and conflict codes', () => {
    assert.equal(focusResponseError(422, {errors: {'answers.0.0': ['Ответьте на обязательный вопрос.']}}).message, 'Ответьте на обязательный вопрос.');
    assert.equal(focusResponseError(409, {error: 'schema_changed', message: 'Шаблон изменился.'}).code, 'schema_changed');
});
test('does not expose server exceptions or English network errors', () => {
    assert.match(focusResponseError(500, {message: 'SQLSTATE error'}).message, /Ошибка на сервере/);
    assert.match(focusErrorMessage(new TypeError('Failed to fetch')), /Нет связи/);
    assert.match(focusResponseError(419, {message:'CSRF token mismatch.'}).message, /Токен страницы устарел \(419\)/);
});

test('distinguishes login expiry from stale page credentials', () => {
    assert.match(focusResponseError(401).message, /Вход не подтверждён \(401\)/);
    assert.match(focusResponseError(419).message, /Откройте контроль заново/);
});
