import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const template = readFileSync(new URL('../../resources/views/components/tasks/⚡page-tasks.blade.php', import.meta.url), 'utf8');
const source = template.match(/x-data="(\{\s*settingsOpen: false,[\s\S]*?\n\s*\})"\s*>/)?.[1];

const fixtures = {
    '@js($peopleOptions)': [{ id: 1, name: 'Owner' }, { id: 2, name: 'Team' }],
    '@js((int) auth()->id())': 1,
    "@js(now('Europe/Rome')->toDateString())": '2027-01-02',
    "@js(now('Europe/Rome')->addDay()->toDateString())": '2027-01-03',
    '@js($taskTypes)': { general: 'Задача', event: 'Событие', control: 'Контроль' },
    '@js($weekdayLabels)': { 1: 'Пн', 2: 'Вт', 3: 'Ср', 4: 'Чт', 5: 'Пт', 6: 'Сб', 7: 'Вс' },
    '@js($repeatOptions)': { none: 'Не повторять', daily: 'Каждый день' },
};

function form(overrides = {}) {
    assert.ok(source, 'creation form contains its settings controller');
    let expression = source;
    for (const [needle, value] of Object.entries(fixtures)) {
        expression = expression.replace(needle, JSON.stringify(value));
    }
    const model = Function('return (' + expression + ')')();
    model.$wire = {
        type: 'general',
        deadlineDate: '',
        deadlineTime: '',
        plannedStart: null,
        durationMinutes: null,
        repeatRule: 'none',
        repeatWeekdays: [],
        reminderPolicy: 'auto',
        reminderAt: null,
        assigneeIds: [1],
        ...overrides,
    };
    return model;
}

test('reopens the shared sheet without clearing the selected task values', () => {
    const model = form({ deadlineDate: '2027-01-03', deadlineTime: '15:30' });
    model.openSetting('deadline');
    assert.equal(model.settingsOpen, true);
    assert.equal(model.deadlineLabel(), 'Завтра · 15:30');
    model.closeSetting();
    assert.equal(model.settingsOpen, false);
    model.openSetting('subtask', 2);
    assert.equal(model.subtaskIndex, 2);
    assert.equal(model.deadlineLabel(), 'Завтра · 15:30');
});

test('deadline and planned start display independent values', () => {
    const model = form({
        deadlineDate: '2027-01-03',
        plannedStart: '2027-01-02T10:00',
        durationMinutes: 90,
    });
    assert.equal(model.deadlineLabel(), 'Завтра');
    assert.equal(model.planningLabel(), 'Сегодня · 10:00 · 1 ч 30 мин');
    model.$wire.deadlineDate = '';
    assert.equal(model.deadlineLabel(), 'Без срока');
    model.$wire.type = 'event';
    model.$wire.plannedStart = null;
    model.$wire.durationMinutes = null;
    assert.equal(model.planningLabel(), 'Выбрать');
});

test('repeat and reminder settings use compact summaries', () => {
    const model = form({ repeatRule: 'custom', repeatWeekdays: ['5', '1', '3'] });
    assert.equal(model.repeatLabel(), 'Пн, Ср, Пт');
    assert.equal(model.reminderLabel(), 'Авто');
    model.$wire.reminderPolicy = 'custom';
    model.$wire.reminderAt = '2027-01-03T08:30';
    assert.equal(model.reminderLabel(), 'Завтра · 08:30');
});

test('assignee selection supports multiple people and updates its summary', () => {
    const model = form();
    assert.equal(model.assigneeLabel(), 'Я');
    model.toggleAssignee(2);
    assert.deepEqual(model.$wire.assigneeIds, [1, 2]);
    assert.equal(model.assigneeLabel(), 'Я +1');
    model.toggleAssignee(1);
    assert.equal(model.assigneeLabel(), 'Team');
    model.search = 'TEA';
    assert.equal(model.matches('Team'), true);
    assert.equal(model.matches('Owner'), false);
});

test('settings use the app bottom sheet, with only one task submit button', () => {
    const creation = template.slice(template.indexOf('<div wire:key="task-create-page">'), template.indexOf('    @else\n    <div class="min-h-0 flex-1', template.indexOf('<div wire:key="task-create-page">')));
    assert.match(creation, /<x-ui\.bottom-sheet x-model="settingsOpen"/);
    assert.equal((creation.match(/type="submit"/g) || []).length, 1);
    assert.doesNotMatch(creation, /<details\b/);
    assert.match(creation, /wire:model\.live="deadlineDate"/);
    assert.match(creation, /wire:model="plannedStart"/);
    assert.match(creation, /wire:model="repeatWeekdays"/);
    assert.match(creation, /wire:model="subtasks\.\{\{ \$index \}\}\.deadline_at"/);
});

test('settings use stable scalar keys and ordinary HTML wrappers for reactive icons', () => {
    const creation = template.slice(template.indexOf('<div wire:key="task-create-page">'), template.indexOf('    @else\n    <div class="min-h-0 flex-1', template.indexOf('<div wire:key="task-create-page">')));
    assert.match(creation, /wire:key="task-setting-\{\{ \$settingId \}\}"/);
    assert.doesNotMatch(creation, /<x-dynamic-component\b/);
    assert.match(creation, /<div wire:key="task-settings-sheet">\s*<x-ui\.bottom-sheet x-model="settingsOpen">/);
    assert.doesNotMatch(creation, /<x-[^>]+\bx-show="[^"]*@js\(/);
    assert.doesNotMatch(creation, /\$setting\['key'\]/);
});
