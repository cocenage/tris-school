import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';
import { chromium, webkit } from 'playwright';

const base = 'http://127.0.0.1:4178';
const fixture = base + '/focus-v2-browser-smoke.html';
const image = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR5kAAAAASUVORK5CYII=', 'base64');
const dataUrl = 'data:image/png;base64,' + image.toString('base64');
const videoDataUrl = 'data:video/mp4;base64,' + Buffer.from('smoke-video-placeholder').toString('base64');
const runId = '00000000-0000-4000-8000-000000000001';
const schemaVersion = 'a'.repeat(64);
const rooms = [{
    title: 'Кухня',
    is_optional: false,
    items: [{
        question: 'Раковина чистая?',
        answer_type: 'options',
        answer_options_scored: [
            { value: 'yes', label: 'Да', points: 1 },
            { value: 'no', label: 'Нет', points: 0 },
        ],
    }],
}];
const initialSetup = () => ({
    cleaner_id: 8, apartment_id: 10, cleaning_date: '2026-11-24',
    inspection_date: '2026-11-24', is_assigned: false, previous_cleaner: '', comment: '',
});
const initialAnswers = () => [[{
    selected: '', custom: '', corrective: { repeats: null, action: '', recheck: null },
}]];

class FakeFocusBackend {
    constructor() {
        this.draftId = null;
        this.revision = 0;
        this.setup = initialSetup();
        this.answers = initialAnswers();
        this.media = [[[]]];
        this.sessions = new Map();
        this.startRequests = 0;
        this.chunkRequests = 0;
        this.failChunksRemaining = 0;
        this.realWrites = 0;
        this.testWrites = 0;
        this.test = {
            draftId: null, revision: 0, runId: '00000000-0000-4000-8000-000000000002',
            setup: { ...initialSetup(), cleaner_id: '__test__' },
            answers: initialAnswers(), media: [[[]]], sessions: new Map(), state: 'sandbox',
        };
    }

    bootstrap(sandbox = false) {
        if (sandbox && this.test.state === 'sandbox_complete') {
            this.test = {
                draftId: null, revision: 0,
                runId: '00000000-0000-4000-8000-000000000003',
                setup: { ...initialSetup(), cleaner_id: '__test__' },
                answers: initialAnswers(), media: [[[]]], sessions: new Map(), state: 'sandbox',
            };
        }
        const state = sandbox ? this.test : this;
        const currentRunId = sandbox ? state.runId : runId;
        return {
            viewer: { id: 100, role: 'admin' },
            test_mode: sandbox,
            control: { id: 1, name: 'Smoke Focus', schema_version: schemaVersion },
            rooms,
            run: {
                id: currentRunId, draft_id: state.draftId, revision: state.revision,
                schema_conflict: false,
            },
            setup: state.setup,
            answers: state.answers,
            media: state.media,
            pending_uploads: [...state.sessions.values()].filter(session => ['pending', 'ready'].includes(session.status))
                .map(session => ({
                    upload_id: session.id, status: session.status, status_url: '/focus-api/media/' + session.id,
                    control_id: 1, draft_id: state.draftId, run_id: currentRunId,
                    schema_version: schemaVersion, room_index: session.room,
                    question_index: session.question, original_name: session.name,
                    size: session.size, mime: session.mime,
                })),
            people: [{ id: 8, name: 'Настоящий сотрудник', thumbnail: null }],
            apartments: [{ id: 10, name: 'Квартира 10', thumbnail: null }],
        };
    }

    describe(session) {
        const basePath = '/focus-api/media/' + session.id;
        return {
            upload_id: session.id, status: session.status,
            chunk_bytes: 1048576, total_chunks: Math.ceil(session.size / 1048576),
            received: [...session.received],
            urls: {
                status: basePath, chunk_base: basePath + '/chunks',
                complete: basePath + '/complete', attach: basePath + '/attach',
                cancel: basePath,
            },
        };
    }

    async wire(page) {
        await page.route('**/focus-api/**', async route => {
            const req = route.request();
            const path = new URL(req.url()).pathname;
            const segments = path.split('/').filter(Boolean);
            const json = () => req.postDataJSON();
            const reply = (data, status = 200) => route.fulfill({
                status, contentType: 'application/json', body: JSON.stringify(data),
            });
            try {
                if (path === '/focus-api/bootstrap') {
                    const sandbox = new URL(req.url()).searchParams.get('test_mode') === '1';
                    return reply(this.bootstrap(sandbox));
                }
                if (path === '/focus-api/draft') {
                    const snapshot = json();
                    const sandbox = snapshot.test_mode === true;
                    const state = sandbox ? this.test : this;
                    if (state.draftId !== null && snapshot.expected_revision !== state.revision) {
                        return reply({ message: 'Conflict', error: 'revision_conflict' }, 409);
                    }
                    state.draftId ??= sandbox ? 91 : 51;
                    state.revision += 1;
                    if (sandbox) this.testWrites += 1;
                    else this.realWrites += 1;
                    state.setup = snapshot.setup;
                    state.answers = snapshot.answers;
                    return reply({ run: {
                        id: sandbox ? state.runId : runId,
                        draft_id: state.draftId, revision: state.revision,
                    } });
                }
                if (/^\/focus-api\/drafts\/\d+\/recommendation-media$/.test(path) && req.method() === 'GET') {
                    return reply({media: this.recommendationMedia ?? [], partial: false});
                }
                if (/^\/focus-api\/drafts\/\d+\/recommendation-media\/chunks\/[a-f0-9-]+\/0$/.test(path) && req.method() === 'PUT') {
                    this.recommendationMedia = [{id:1,name:'instruction.png',mime:'image/png',url:dataUrl,delete_url:'/focus-api/drafts/51/recommendation-media/1'}];
                    return reply({complete:true,media:this.recommendationMedia});
                }
                if (path === '/focus-api/submit') {
                    const sandbox = json().test_mode === true;
                    const state = sandbox ? this.test : this;
                    if ([...state.sessions.values()].some(s => s.status !== 'attached' && s.status !== 'cancelled')) {
                        return reply({ message: 'Incomplete upload' }, 422);
                    }
                    if (sandbox) { this.testWrites += 1; state.state = 'sandbox_complete'; }
                    else this.realWrites += 1;
                    return reply({
                        submitted: true, test_mode: sandbox,
                        ...(!sandbox ? { result_url: '/result' } : {}),
                        score_percent: 0, total_points: 0, max_points: 1, result_zone: 'yellow',
                        media: { state: 'complete', uploads: [], attached: state.media[0][0].length },
                    });
                }
                if (path === '/focus-api/media' && req.method() === 'POST') {
                    const payload = json();
                    const sandbox = payload.test_mode === true;
                    const state = sandbox ? this.test : this;
                    this.startRequests += 1;
                    let session = state.sessions.get(payload.upload_id);
                    if (!session) {
                        session = {
                            id: payload.upload_id, room: payload.room_index,
                            question: payload.question_index,
                            name: payload.original_name, size: payload.size,
                            mime: payload.mime, received: new Set(), status: 'pending',
                            sandbox,
                        };
                        state.sessions.set(session.id, session);
                    }
                    if (sandbox) this.testWrites += 1;
                    else this.realWrites += 1;
                    return reply(this.describe(session));
                }
                if (segments[0] === 'focus-api' && segments[1] === 'media' && segments[2]) {
                    const session = this.sessions.get(segments[2]) ?? this.test.sessions.get(segments[2]);
                    if (!session) return reply({ message: 'Missing upload' }, 404);
                    const state = session.sandbox ? this.test : this;
                    if (segments[3] === 'chunks' && req.method() === 'PUT') {
                        this.chunkRequests += 1;
                        if (this.failChunksRemaining > 0) {
                            this.failChunksRemaining--;
                            return reply({ message: 'Temporary network error' }, 503);
                        }
                        session.received.add(Number(segments[4]));
                        return reply({ index: Number(segments[4]) });
                    }
                    if (segments[3] === 'complete') {
                        session.status = 'ready';
                        return reply(this.describe(session));
                    }
                    if (segments[3] === 'attach') {
                        if (session.status !== 'ready' && session.status !== 'attached') {
                            return reply({ message: 'Incomplete upload' }, 409);
                        }
                        if (session.status !== 'attached') {
                            state.media[session.room][session.question].push({
                                upload_id: session.id, index: state.media[session.room][session.question].length,
                                name: session.name, mime: session.mime, size: session.size,
                                url: session.mime.startsWith('video/') ? videoDataUrl : dataUrl,
                                thumbnail_url: dataUrl,
                            });
                            session.status = 'attached';
                            state.revision++;
                        }
                        return reply({
                            run: { draft_id: state.draftId, revision: state.revision },
                            room_index: session.room, question_index: session.question,
                            media_item: state.media[session.room][session.question].find(f => f.upload_id === session.id),
                        });
                    }
                    if (segments[3] === 'attached' && req.method() === 'DELETE') {
                        if (json().expected_revision !== state.revision) return reply({ message: 'Conflict' }, 409);
                        state.media[session.room][session.question] = state.media[session.room][session.question]
                            .filter(f => f.upload_id !== session.id);
                        state.sessions.delete(session.id);
                        state.revision++;
                        return reply({ deleted: true, run: { draft_id: state.draftId, revision: state.revision } });
                    }
                    if (req.method() === 'GET') return reply(this.describe(session));
                    if (req.method() === 'DELETE') {
                        session.status = 'cancelled';
                        return reply({ cancelled: true });
                    }
                }
                return reply({ message: 'Unexpected endpoint: ' + path }, 404);
            } catch (error) {
                return reply({ message: error.message || 'Test server crashed' }, 500);
            }
        });
    }
}

async function waitForVite(proc) {
    for (let i = 0; i < 100; i++) {
        if (proc.exitCode !== null) throw new Error('Vite exited before becoming ready.');
        try {
            const response = await fetch(fixture);
            if (response.ok) return;
        } catch (_) { /* Dev server still starting. */ }
        await delay(200);
    }
    throw new Error('Vite failed to start within 20 seconds.');
}
async function pageFor(context, backend) {
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await backend.wire(page);
    await page.goto(fixture, { waitUntil: 'domcontentloaded' });
    await page.locator('#focus-cleaner').waitFor({ timeout: 15000 });
    // WebKit can mount the Vue DOM before Vite has applied the imported CSS.
    // Wait for the real field layout instead of measuring an unstyled form.
    await page.waitForFunction(() => {
        const field = document.getElementById('focus-cleaner');
        if (!field) return false;
        const style = getComputedStyle(field);
        return style.display === 'flex' && parseFloat(style.minHeight) >= 64;
    }, null, {timeout:15000});
    await page.evaluate(async () => {
        if (document.fonts) await document.fonts.ready;
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
    return { page, errors };
}
async function selectTestStaff(page) {
    await page.locator('#focus-cleaner').click();
            await page.locator('#focus-cleaner-search').fill('Тестовый');
    await page.getByRole('option', { name: /Тестовый сотрудник/ }).click();
    await page.getByText('Тестовый контроль · без статистики').waitFor({ timeout: 15000 });
    await page.getByRole('button', { name: 'Далее' }).click();
}
async function addPhoto(page) {
    await page.locator('#focus-camera-0-0').setInputFiles({
        name: 'photo.png', mimeType: 'image/png', buffer: image,
    });
    await page.getByRole('dialog', { name: 'Подтвердить фотографию' }).waitFor();
    assert.equal(await page.getByRole('button', { name: 'Переснять' }).isVisible(), true);
    await page.getByRole('button', { name: 'Оставить фото' }).click();
    await page.getByRole('dialog', { name: 'Подтвердить фотографию' }).waitFor({ state: 'hidden' });
}
async function expectPhoto(page) {
    const tile = page.getByRole('button', { name: 'Открыть фото photo.png' });
    await tile.waitFor({ timeout: 15000 });
    await tile.click();
    await page.getByRole('dialog', { name: 'Галерея фото и видео' }).waitFor();
    await page.getByRole('button', { name: 'Закрыть галерею' }).click();
}

async function restoreInterruptedOriginalIfNeeded(page, { name, mimeType, buffer, video = false }) {
    const button = page.getByRole('button', { name: video ? 'Просмотреть видео ' + name : 'Открыть фото ' + name });
    // Both branches must remain usable; storage can be evicted in WebKit.
    const reselect = page.locator('[data-focus-resume-originals]');
    await button.or(reselect).first().waitFor({ timeout: 20000 });
    if (await button.isVisible()) return 'local-backup';
    await reselect.setInputFiles({ name, mimeType, buffer });
    await button.waitFor({ timeout: 15000 });
    return 'original-reselection';
}

async function main() {
    const vite = spawn(process.execPath, ['node_modules/vite/bin/vite.js',
        '--host', '127.0.0.1', '--port', '4178', '--strictPort'], {
        stdio: ['ignore', 'pipe', 'pipe'],
        // Laravel Vite deliberately rejects HMR in CI unless this isolated
        // browser fixture explicitly opts in. Never set for deployment.
        env: { ...process.env, LARAVEL_BYPASS_ENV_CHECK: '1' },
    });
    let logs = '';
    vite.stderr.on('data', chunk => { logs += chunk.toString(); });
    vite.stdout.on('data', chunk => { logs += chunk.toString(); });
    let browser;
    try {
        await waitForVite(vite);
        browser = await (process.env.FOCUS_BROWSER === 'webkit' ? webkit : chromium).launch({
            headless: true, ...(process.env.FOCUS_BROWSER === 'webkit' ? {} : { args: ['--no-sandbox'] }),
        });

        // A minimal setup preserves previous-cleaner selection as a legacy name.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            assert.equal(await page.locator('#focus-inspection-comment').count(), 0);
            assert.equal(await page.getByText('Готово', { exact: true }).count(), 0);
            assert.equal(await page.getByRole('button', { name: 'Сохранить', exact: true }).count(), 0);
            assert.equal(await page.getByRole('link', { name: 'Старый Focus' }).count(), 0);
            assert.equal(await page.locator('[data-tris-page-actions]').getByRole('button', { name: 'Далее' }).isVisible(), true);
            await page.locator('#focus-previous-cleaner').click();
            await page.locator('#focus-previous-cleaner-search').fill('Настоящий');
            await page.getByRole('option', { name: 'Настоящий сотрудник' }).click();
            for (let attempt = 0; backend.setup.previous_cleaner !== 'Настоящий сотрудник' && attempt < 80; attempt++) await delay(100);
            assert.equal(backend.setup.comment, '');
            assert.equal(backend.setup.previous_cleaner, 'Настоящий сотрудник');
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.locator('#focus-cleaner').waitFor();
            assert.equal(await page.locator('#focus-inspection-comment').count(), 0);
            assert.match(await page.locator('#focus-previous-cleaner').innerText(), /Настоящий сотрудник/);
            await page.locator('#focus-previous-cleaner').click();
            await page.locator('#focus-previous-cleaner-search').fill('Не указан');
            await page.getByRole('option', { name: 'Не указан' }).click();
            await page.waitForFunction(() => document.querySelector('#focus-previous-cleaner')?.textContent?.includes('Не указан'));
            for (let attempt = 0; backend.setup.previous_cleaner !== '' && attempt < 40; attempt++) {
                await delay(100);
            }
            assert.equal(backend.setup.previous_cleaner, '');
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: minimal setup, previous-staff search and clear option persist');
            await context.close();
        }

        // Date fields use the Academy calendar, with the same validation as the selectors.
        {
            const backend = new FakeFocusBackend();
            backend.setup.cleaning_date = '';
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            assert.equal(await page.locator('#focus-cleaning-date').getAttribute('aria-invalid'), 'true');
            await page.locator('#focus-inspection-date').click();
            const calendar = page.getByRole('dialog', { name: 'Дата: Проверка' });
            await calendar.waitFor();
            await calendar.getByRole('button', { name: '2026-11-25', exact: true }).click();
            await page.locator('#focus-cleaning-date').click();
            const cleaning = page.getByRole('dialog', { name: 'Дата: Уборка' });
            await cleaning.waitFor();
            await cleaning.getByRole('button', { name: 'Сегодня', exact: true }).click();
            assert.equal(await page.locator('#focus-cleaning-date').getAttribute('aria-invalid'), 'false');
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Incomplete setup remains on the first screen; a choice list opens
        // independently of the position of its field and closes on selection.
        {
            const backend = new FakeFocusBackend();
            backend.setup.cleaner_id = null;
            backend.setup.apartment_id = null;
            const context = await browser.newContext({ viewport: { width: 390, height: 600 }, hasTouch: true });
            const { page, errors } = await pageFor(context, backend);
            const next = page.getByRole('button', { name: 'Далее', exact: true });
            const setupForm = page.getByRole('region', { name: 'Данные контроля' });
            const initialHeight = await setupForm.evaluate(element => element.getBoundingClientRect().height);
            assert.equal(await next.isEnabled(), true);
            assert.match(await next.getAttribute('class'), /focus-primary--pending/);
            await next.click();
            await page.getByText('Выберите сотрудника', { exact: true }).waitFor();
            assert.equal(await page.locator('#focus-apartment').getAttribute('aria-invalid'), 'true');
            assert.equal(await page.locator('#focus-cleaner').getAttribute('aria-invalid'), 'true');
            assert.equal(await setupForm.evaluate(element => element.getBoundingClientRect().height), initialHeight);
            await page.locator('#focus-cleaner').click();
            await page.getByRole('dialog', { name: 'Сотрудник', exact: true }).waitFor();
            await page.waitForFunction(() => document.activeElement?.id === 'focus-cleaner-search');
            const selection = page.getByRole('dialog', { name: 'Сотрудник', exact: true });
            const closeButton = selection.getByRole('button', { name: 'Закрыть', exact: true });
            assert.equal(await closeButton.evaluate(element => getComputedStyle(element.parentElement).position), 'absolute');
            assert.equal(await closeButton.evaluate(element => getComputedStyle(element).backgroundColor), 'rgb(245, 245, 245)');
            await page.setViewportSize({ width: 390, height: 360 });
            await page.waitForFunction(() => Math.abs(document.querySelector('[data-focus-selection]:not([style*="display: none"])')?.getBoundingClientRect().height - window.innerHeight) <= 1);
            assert.equal(await page.locator('#focus-cleaner-search').evaluate(element => document.activeElement === element), true);
            await closeButton.click();
            await page.setViewportSize({ width: 390, height: 600 });
            await page.getByRole('dialog', { name: 'Сотрудник', exact: true }).waitFor({ state: 'hidden' });
            await page.locator('#focus-cleaner').click();
            await page.locator('#focus-cleaner-search').fill('Настоящий');
            await page.getByRole('option', { name: 'Настоящий сотрудник' }).click();
            await page.getByRole('dialog', { name: 'Сотрудник', exact: true }).waitFor({ state: 'hidden' });
            await page.locator('#focus-apartment').click();
            await page.getByRole('option', { name: 'Квартира 10' }).click();
            await page.waitForFunction(() => document.querySelector('#focus-apartment')?.getAttribute('aria-invalid') === 'false' && document.querySelector('#focus-cleaner')?.getAttribute('aria-invalid') === 'false');
            assert.doesNotMatch(await next.getAttribute('class'), /focus-primary--pending/);
            await next.click();
            await page.getByRole('button', { name: 'Нет', exact: true }).waitFor();
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Real server-isolated sandbox should run the full upload pipeline.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await selectTestStaff(page);
            await page.getByRole('button', { name: 'Нет' }).click();
            assert.equal(await page.getByRole('button', { name: 'Нет' }).getAttribute('aria-pressed'), 'true');
            await addPhoto(page);
            await expectPhoto(page);
            await page.getByRole('button', { name: 'Удалить' }).waitFor({ timeout: 15000 });
            assert.equal(backend.test.media[0][0].length, 1);
            assert.ok(backend.testWrites > 1, 'Sandbox did not make real upload requests.');
            assert.equal(backend.realWrites, 0, 'Sandbox unexpectedly wrote production data.');
            page.once('dialog', dialog => dialog.accept());
            await page.getByRole('button', { name: 'Удалить' }).click();
            await page.getByRole('button', { name: 'Открыть фото photo.png' }).waitFor({ state: 'hidden', timeout: 15000 });
            await page.getByRole('button', { name: 'К сводке' }).click();
            await page.getByRole('heading', { name: 'Данные контроля' }).waitFor();
            await page.locator('details[aria-label="Обнаруженные ошибки"] summary').click();
            assert.equal(await page.getByRole('button', { name: /Открыть замечание Раковина чистая/ }).count(), 1);
            await page.getByRole('button', { name: /Открыть замечание Раковина чистая/ }).click();
            await page.locator('#focus-question-0-0').waitFor();
            await page.getByRole('button', { name: 'К сводке' }).click();
            await page.getByRole('textbox', { name: 'Рекомендации' }).fill('Итоговый комментарий проверки');
            const completedTest = backend.test;
            await page.getByRole('button', { name: 'Завершить тест без статистики' }).click();
            await page.locator('#focus-cleaner').waitFor();
            await page.getByText('Тестовый контроль · без статистики').waitFor();
            assert.equal(completedTest.state, 'sandbox_complete');
            assert.equal(completedTest.setup.comment, 'Итоговый комментарий проверки');
            assert.equal(await page.getByRole('heading', { name: 'Тест завершён' }).count(), 0);
            assert.equal(backend.test.state, 'sandbox');
            assert.equal(backend.test.draftId, null);
            assert.equal(backend.test.media[0][0].length, 0);
            assert.equal(backend.realWrites, 0);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: real sandbox photo upload, gallery, delete and isolated submission');
            await context.close();
        }

        // Leaving/reopening an active sandbox must not silently open the real draft.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await selectTestStaff(page);
            await page.getByRole('button', { name: 'Нет', exact: true }).click();
            for (let i=0; backend.test.answers[0][0].selected !== 'no' && i<80; i++) await delay(100);
            assert.equal(backend.test.answers[0][0].selected,'no');
            await page.reload({waitUntil:'domcontentloaded'});
            await page.getByText('Тестовый контроль · без статистики').waitFor();
            if (await page.getByRole('button',{name:'Нет',exact:true}).count() === 0) await page.getByRole('button',{name:'Далее',exact:true}).click();
            assert.equal(await page.getByRole('button',{name:'Нет',exact:true}).getAttribute('aria-pressed'),'true');
            assert.equal(backend.realWrites,0);
            assert.deepEqual(errors,[]);
            await context.close();
        }

        // The primary action advances one question at a time; missing
        // required answers are still revisitable before submission.
        {
            const backend = new FakeFocusBackend();
            backend.answers = [Array.from({ length: 3 }, () => initialAnswers()[0][0])];
            backend.media = [[[], [], []]];
            const bootstrap = backend.bootstrap.bind(backend);
            backend.bootstrap = (...args) => ({
                ...bootstrap(...args),
                rooms: [{ ...rooms[0], items: ['Первый вопрос', 'Второй вопрос', 'Третий вопрос'].map(question => ({ ...rooms[0].items[0], question })) }],
            });
            const context = await browser.newContext({ viewport: { width: 390, height: 600 }, reducedMotion: 'reduce' });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            assert.equal(await page.getByText('Заполнено', { exact: false }).count(), 0);
            await page.locator('#focus-question-0-0').getByRole('button', { name: 'Да', exact: true }).click();
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await page.locator('#focus-question-0-1').getByText('Без ответа', { exact: true }).waitFor();
            assert.equal(await page.getByRole('heading', { name: 'Сводка', exact: true }).count(), 0);
            await page.locator('#focus-question-0-1').getByRole('button', { name: 'Да', exact: true }).click();
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await page.locator('#focus-question-0-2').getByText('Без ответа', { exact: true }).waitFor();
            await page.locator('#focus-question-0-2').getByRole('button', { name: 'Да', exact: true }).click();
            await page.getByRole('button', { name: 'К сводке', exact: true }).click();
            await page.getByRole('heading', { name: 'Сводка', exact: true }).waitFor();
            assert.equal(await page.getByRole('button', { name: 'Отправить контроль', exact: true }).count(), 1);
            await page.getByRole('textbox', { name: 'Рекомендации' }).fill('Рабочее резюме: все вопросы проверены.');
            for (let i = 0; backend.setup.comment !== 'Рабочее резюме: все вопросы проверены.' && i < 80; i++) await delay(100);
            assert.equal(backend.setup.comment, 'Рабочее резюме: все вопросы проверены.');
            const editor = page.locator('section').filter({has:page.getByRole('heading',{name:'Рекомендации',exact:true})}).last();
            await editor.getByRole('button',{name:'Добавить фото и видео'}).click();
            await page.getByRole('dialog',{name:'Добавить фото или видео'}).locator('input[aria-label="Выбрать из галереи"]').setInputFiles({name:'instruction.png',mimeType:'image/png',buffer:image});
            await editor.locator('img[alt="instruction.png"]').waitFor();
            assert.equal(backend.recommendationMedia.length,1);
            await page.route('**/result', route => route.fulfill({status:200,contentType:'text/html',body:'<h1>Результат контроля</h1>'}));
            await page.getByRole('button', { name: 'Отправить контроль', exact: true }).click();
            await page.waitForURL('**/result', { timeout: 15000 });
            assert.equal(backend.setup.comment, 'Рабочее резюме: все вопросы проверены.');
            assert.equal(backend.testWrites, 0);
            console.log('PASS mobile UI: required questions and working control summary persist through submission');
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Entering another room must not accuse the employee of missing
        // an answer before they have had a chance to work in that room.
        {
            const backend = new FakeFocusBackend();
            backend.answers = [...initialAnswers(), ...initialAnswers()];
            backend.media = [[[]], [[]]];
            const bootstrap = backend.bootstrap.bind(backend);
            backend.bootstrap = (...args) => ({
                ...bootstrap(...args),
                rooms: [rooms[0], { ...rooms[0], title: 'Ванная' }],
            });
            const context = await browser.newContext({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await page.locator('#focus-question-0-0').getByRole('button', { name: 'Да', exact: true }).click();
            await page.getByRole('button', { name: 'Следующая комната', exact: true }).click();
            const question = page.locator('#focus-question-1-0');
            await question.waitFor();
            assert.equal(await question.getByText('Без ответа', { exact: true }).count(), 0);
            assert.equal(await question.evaluate(el => el.classList.contains('focus-question-invalid')), false);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await question.getByText('Без ответа', { exact: true }).waitFor();
            assert.deepEqual(errors, []);
            await context.close();
        }

        // A broken/older Android background bridge must not prevent normal
        // photo or video selection and upload. The chooser opens in the
        // original user gesture, with ordinary File objects and no job token.
        {
            const backend = new FakeFocusBackend();
            backend.draftId = 7;
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            await context.addInitScript(() => {
                window.Capacitor = {
                    isNativePlatform: () => true, getPlatform: () => 'android',
                    isPluginAvailable: name => ['TrisMediaPicker', 'TrisBackgroundMedia'].includes(name),
                    Plugins: { TrisBackgroundMedia: {
                        armPicker: async () => { throw Error('Broken native picker'); },
                        prepare: async () => { throw Error('Broken native staging'); },
                        listStaged: async () => ({records:[]}),
                        status: async () => ({state:'failed'}),
                        resume: async () => ({resumed:false}),
                    }},
                };
                document.addEventListener('click', event => {
                    if (event.target.id?.startsWith('focus-native-gallery-')) {
                        event.preventDefault();
                        window.__pickerAccept = event.target.accept;
                    }
                }, true);
            });
            const {page, errors} = await pageFor(context, backend);
            await page.getByRole('button', {name:'Далее', exact:true}).click();
            await page.getByRole('button', {name:'Добавить фото и видео', exact:true}).click();
            assert.ok(await page.evaluate(() => window.__pickerAccept?.includes('application/x-tris-gallery-')));
            assert.equal(await page.evaluate(() => window.__pickerAccept.includes('application/x-tris-job-')), false);
            await page.locator('#focus-native-gallery-0-0').setInputFiles([
                {name:'native-photo.png', mimeType:'image/png', buffer:image},
                {name:'native-video.mp4', mimeType:'video/mp4', buffer:Buffer.from('native-video-fixture')},
            ]);
            for (let i=0; backend.media[0][0].length < 2 && i<150; i++) await delay(100);
            assert.equal(backend.media[0][0].length, 2, 'Both ordinary files must attach without native staging');
            assert.equal(backend.sessions.size, 2);
            assert.equal(new Set(backend.media[0][0].map(file=>file.upload_id)).size, 2);
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Preserve previously committed native jobs. A paused native worker
        // must never ask the employee to reselect a saved original.
        {
            const backend = new FakeFocusBackend();
            backend.draftId = 7;
            const uploadId = '30000000-0000-4000-8000-000000000001';
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            backend.sessions.set(uploadId, {id:uploadId, room:0, question:0, name:'native.png',
                size:image.length, mime:'image/png', status:'pending', received:new Set(), sandbox:false});
            await context.addInitScript(({uploadId,size}) => {
                window.Capacitor = {
                    isNativePlatform: () => true, getPlatform: () => 'android',
                    isPluginAvailable: name => ['TrisMediaPicker', 'TrisBackgroundMedia'].includes(name),
                    Plugins: { TrisBackgroundMedia: {
                        listStaged: async ({scope,runId}) => ({records:[{
                            scope, run_id:runId, draft_id:7, control_id:1,
                            schema_version:'a'.repeat(64), room_index:0, question_index:0,
                            upload_id:uploadId, original_name:'native.png', mime:'image/png', size, local_complete:true,
                        }]}),
                        status: async () => ({state:'failed'}),
                        resume: async () => ({resumed:false}),
                    }},
                };
            }, {uploadId,size:image.length});
            const {page, errors} = await pageFor(context, backend);
            await page.getByRole('button', {name:'Далее', exact:true}).click();
            await page.locator('[data-focus-media-grid] [data-media-status="pending"]').waitFor();
            await page.getByText('Сохранено на устройстве', {exact:true}).waitFor({timeout:15000});
            assert.equal(await page.locator('[data-focus-resume-originals]').count(), 0);
            assert.equal(backend.startRequests, 0, 'WebView must not start a duplicate native upload');
            backend.sessions.get(uploadId).status = 'ready';
            await page.reload({waitUntil:'domcontentloaded'});
            await page.locator('#focus-cleaner').or(page.locator('#focus-question-0-0')).first().waitFor({timeout:15000});
            for (let i=0; backend.media[0][0].length === 0 && i<100; i++) await delay(100);
            assert.equal(backend.media[0][0].length, 1);
            assert.equal(backend.media[0][0][0].upload_id, uploadId);
            assert.equal(backend.startRequests, 0);
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Room navigation remains compact and horizontally scrollable.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 600 }, hasTouch: true });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            const header = page.locator('[data-focus-room-header]');
            await header.waitFor();
            assert.equal(await header.evaluate(el => getComputedStyle(el).position), 'sticky');
            assert.equal(await header.evaluate(el => getComputedStyle(el).top), '0px');
            assert.equal(await header.evaluate(el => getComputedStyle(el).paddingTop), '12px');
            assert.equal(await header.getByRole('progressbar', { name: 'Прогресс контроля' }).count(), 0);
            const tabs = header.getByRole('navigation', { name: 'Комнаты' });
            assert.equal(await tabs.evaluate(el => getComputedStyle(el).overflowX), 'auto');
            assert.equal(await header.getByText('Заполнено', { exact: false }).count(), 0);
            assert.equal(await tabs.locator('[aria-current="step"]').count(), 1);
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Option questions also support a supplementary text answer.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее', exact: true }).click();
            await page.getByRole('button', { name: 'Нет', exact: true }).click();
            await page.getByRole('textbox', { name: 'Комментарий к ответу' }).fill('Остались разводы');
            for (let i = 0; backend.answers[0][0].custom !== 'Остались разводы' && i < 80; i++) await delay(100);
            assert.equal(backend.answers[0][0].selected, 'no');
            assert.equal(backend.answers[0][0].custom, 'Остались разводы');
            await page.getByRole('button', { name: 'Добавить фото и видео', exact: true }).click();
            const sheet = page.getByRole('dialog', { name: 'Добавить фото или видео' });
            await sheet.waitFor();
            assert.equal(await sheet.getByText('Сделать фото', { exact: true }).isVisible(), true);
            assert.equal(await sheet.getByText('Снять видео', { exact: true }).isVisible(), true);
            assert.equal(await sheet.getByText('Выбрать из галереи', { exact: true }).isVisible(), true);
            await sheet.getByRole('button', { name: 'Закрыть выбор медиа' }).click();
            await sheet.waitFor({ state: 'hidden' });
            assert.deepEqual(errors, []);
            await context.close();
        }

        // Multi-file gallery: preview and removing one photo must happen
        // before any server reservation, then fullscreen swipe/arrows work.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: 'Добавить фото и видео', exact: true }).click();
            const galleryInput = page.locator('input[type=file][multiple]').last();
            await galleryInput.setInputFiles([
                { name: 'first.png', mimeType: 'image/png', buffer: image },
                { name: 'second.png', mimeType: 'image/png', buffer: image },
            ]);
            await page.getByRole('dialog', { name: 'Предпросмотр выбранных файлов' }).waitFor();
            assert.equal(backend.startRequests, 0, 'Media upload started before batch confirmation');
            await page.getByRole('button', { name: 'Посмотреть выбранный файл 2' }).click();
            await page.getByRole('button', { name: 'Убрать файл' }).click();
            assert.equal(await page.getByRole('button', { name: 'Посмотреть выбранный файл 2' }).count(), 0);
            await page.getByRole('button', { name: 'Добавить 1' }).click();
            await page.getByRole('dialog', { name: 'Предпросмотр выбранных файлов' }).waitFor({ state: 'hidden' });
            await page.getByRole('button', { name: 'Открыть фото first.png' }).waitFor();
            for (let i = 0; backend.media[0][0].length !== 1 && i < 80; i++) await delay(100);
            assert.equal(backend.media[0][0].length, 1);
            await addPhoto(page);
            for (let i = 0; backend.media[0][0].length !== 2 && i < 80; i++) await delay(100);
            assert.equal(backend.media[0][0].length, 2);
            await page.getByRole('button', { name: 'Открыть фото first.png' }).click();
            await page.getByRole('dialog', { name: 'Галерея фото и видео' }).waitFor();
            await page.getByRole('button', { name: 'Следующее вложение' }).click();
            await page.getByText('2 из 2').waitFor();
            await page.getByRole('button', { name: 'Предыдущее вложение' }).click();
            await page.getByText('1 из 2').waitFor();
            await page.getByRole('button', { name: 'Закрыть галерею' }).click();
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: confirm/remove gallery batch, video/photo carousel navigation');
            await context.close();
        }

        // A full album stays compact while every saved item remains reachable.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 }, hasTouch: true });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: 'Нет', exact: true }).click();
            await page.getByRole('button', { name: 'Добавить фото и видео', exact: true }).click();
            await page.locator('input[type=file][multiple]').last().setInputFiles(
                Array.from({ length: 12 }, (_, i) => ({ name: 'album-' + (i + 1) + '.png', mimeType: 'image/png', buffer: image }))
            );
            await page.getByRole('dialog', { name: 'Предпросмотр выбранных файлов' }).waitFor();
            await page.getByRole('button', { name: 'Добавить 12', exact: true }).click();
            await page.waitForFunction(() => document.querySelectorAll('[data-media-status="saved"]').length === 12, null, { timeout: 30000 });
            assert.equal(backend.media[0][0].length, 12);
            assert.equal(await page.getByRole('button', { name: 'Добавить фото и видео', exact: true }).isEnabled(), false);
            assert.equal(await page.getByRole('button', { name: /^Открыть фото album-/ }).count(), 12);
            assert.equal(await page.locator('[data-focus-media-grid]').evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').length), 3);
            await page.getByRole('button', { name: 'Открыть фото album-12.png' }).click();
            await page.getByRole('dialog', { name: 'Галерея фото и видео' }).waitFor();
            await page.getByRole('button', { name: 'Закрыть галерею' }).click();
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.locator('#focus-cleaner').waitFor();
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.waitForFunction(() => document.querySelectorAll('[data-media-status="saved"]').length === 12);
            assert.equal(backend.media[0][0].length, 12);
            assert.equal(await page.getByRole('button', { name: 'Нет', exact: true }).getAttribute('aria-pressed'), 'true');
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: twelve-file upload, compact album, full gallery and reload');
            await context.close();
        }

        // Replacement preserves the old server photo until the new one has
        // been uploaded and attached. Then only the old upload ID is removed.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await addPhoto(page);
            await page.locator('[data-media-status="saved"]').first().waitFor({ timeout: 15000 });
            await page.getByRole('button', { name: 'Открыть фото photo.png' }).click();
            const replacement = page.getByRole('dialog', { name: 'Галерея фото и видео' }).locator('input[aria-label="Заменить"]').first();
            await replacement.waitFor({ timeout: 15000 });
            await replacement.setInputFiles({ name: 'replacement.png', mimeType: 'image/png', buffer: image });
            await page.getByRole('dialog', { name: 'Подтвердить фотографию' }).waitFor();
            assert.equal(backend.media[0][0].length, 1, 'Old media vanished before replacement was uploaded.');
            await page.getByRole('button', { name: 'Оставить фото' }).click();
            for (let i = 0; backend.media[0][0][0]?.name !== 'replacement.png' && i < 80; i++) await delay(100);
            assert.equal(backend.media[0][0].length, 1);
            assert.equal(backend.media[0][0][0].name, 'replacement.png');
            assert.equal(backend.sessions.size, 1);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: confirmed replacement preserves old photo until new attach');
            await context.close();
        }

        // Offline saves must not claim server acknowledgement; reconnect
        // should retry the same locally recoverable draft automatically.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await context.setOffline(true);
            await page.evaluate(() => window.dispatchEvent(new Event('offline')));
            await page.getByText('Нет интернета', { exact: true }).waitFor();
            await page.locator('#focus-previous-cleaner').click();
            await page.locator('#focus-previous-cleaner-search').fill('Настоящий');
            await page.getByRole('option', { name: 'Настоящий сотрудник' }).click();
            assert.equal(backend.realWrites, 0, 'Offline edit unexpectedly wrote server draft');
            assert.equal(await page.getByText('Сохранено', { exact: true }).count(), 0);
            await context.setOffline(false);
            await page.evaluate(() => window.dispatchEvent(new Event('online')));
            await page.getByText('Нет интернета', { exact: true }).waitFor({ state: 'hidden' });
            for (let i = 0; backend.setup.previous_cleaner !== 'Настоящий сотрудник' && i < 80; i++) {
                await delay(100);
            }
            assert.equal(backend.setup.previous_cleaner, 'Настоящий сотрудник');
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: offline draft edit is not claimed saved and syncs on reconnect');
            await context.close();
        }

        // Real browser performs the full simulated chunk-start → chunk → attach cycle.
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: 'Нет' }).click();
            await addPhoto(page);
            await page.locator('[data-media-status="saved"]').first().waitFor({ timeout: 20000 });
            await expectPhoto(page);
            assert.equal(backend.media[0][0].length, 1);
            assert.equal(backend.startRequests, 1);
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Далее' }).click();
            await expectPhoto(page);
            assert.equal(backend.startRequests, 1, 'Attached photo was uploaded twice after reload.');
            page.once('dialog', dialog => dialog.accept());
            await page.getByRole('button', { name: 'Удалить' }).click();
            await page.getByRole('button', { name: 'Открыть фото photo.png' }).waitFor({ state: 'hidden' });
            assert.equal(backend.media[0][0].length, 0);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: full simulated upload, persisted refresh, no duplicate, owner delete');
            await context.close();
        }

        // A saved video must point the actual player at the video URL,
        // never at an image thumbnail (which would render a broken player).
        {
            const backend = new FakeFocusBackend();
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: 'Добавить фото и видео', exact: true }).click();
            await page.getByRole('dialog', { name: 'Добавить фото или видео' }).waitFor();
            await page.locator('#focus-video-0-0').setInputFiles({
                name: 'inspection.mp4', mimeType: 'video/mp4', buffer: Buffer.from('video-fixture'),
            });
            await page.getByRole('dialog', { name: 'Подтвердить видео' }).waitFor();
            await page.getByRole('button', { name: 'Оставить видео' }).click();
            await page.getByRole('dialog', { name: 'Подтвердить видео' }).waitFor({ state: 'hidden' });
            await page.getByRole('button', { name: /Просмотреть видео inspection.mp4/ }).waitFor({ timeout: 15000 });
            await page.getByRole('button', { name: /Просмотреть видео inspection.mp4/ }).click();
            const videoDialog = page.getByRole('dialog', { name: 'Галерея фото и видео' });
            await videoDialog.waitFor();
            assert.equal(await videoDialog.locator('video').getAttribute('src'), videoDataUrl,
                'The player must receive original video bytes, not the JPEG thumbnail');
            await page.getByRole('button', { name: 'Закрыть галерею' }).click();
            assert.equal(backend.media[0][0][0].mime, 'video/mp4');
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: /Просмотреть видео inspection.mp4/ }).waitFor({ timeout: 15000 });
            assert.equal(backend.startRequests, 1);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: saved video uses original media URL before/after reload');
            await context.close();
        }

        // A server-ready video needs no original file after Telegram closes.
        // It should be attached automatically during bootstrap.
        {
            const backend = new FakeFocusBackend();
            backend.draftId = 51;
            backend.revision = 1;
            const uploadId = '00000000-0000-4000-8000-000000000091';
            backend.sessions.set(uploadId, {
                id: uploadId, room: 0, question: 0, name: 'ready-video.mp4',
                size: 128, mime: 'video/mp4', status: 'ready', received: new Set(),
            });
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.getByRole('button', { name: /Просмотреть видео ready-video.mp4/ }).waitFor({ timeout: 15000 });
            assert.equal(backend.media[0][0].length, 1, 'Server-ready file was not automatically attached.');
            assert.equal(backend.sessions.get(uploadId).status, 'attached');
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: automatically attaches server-ready video with no file reselection');
            await context.close();
        }

        // Interrupted upload: new WebView must recover the cached Blob and reuse its upload ID.
        {
            const backend = new FakeFocusBackend();
            // Exhaust automatic retry attempts; verify recovery on WebView reopen.
            backend.failChunksRemaining = 3;
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await addPhoto(page);
            await page.getByText('Ошибка на сервере (503). Повторите попытку. Если ошибка сохраняется, обратитесь к администратору.', { exact: true }).first().waitFor({ timeout: 10000 });
            const uploadId = [...backend.sessions.keys()][0];
            assert.ok(uploadId, 'No server-side reservation before a chunk failure.');
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Далее' }).click();
            const recoveryPath = await restoreInterruptedOriginalIfNeeded(page, {
                name: 'photo.png', mimeType: 'image/png', buffer: image,
            });
            await page.locator('[data-media-status="saved"]').first().waitFor({ timeout: 20000 });
            await expectPhoto(page);
            assert.ok(['local-backup', 'original-reselection'].includes(recoveryPath));
            assert.equal(backend.sessions.size, 1, 'Recovered photo incorrectly created another upload.');
            assert.equal([...backend.sessions.keys()][0], uploadId);
            assert.equal(backend.media[0][0].length, 1);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: failed network upload resumes cached photo with identical server ID');
            await context.close();
        }
        // Strict Android-like browser acceptance: a previously unsupported
        // >15 MiB video must recover automatically after a confirmed local
        // backup, with no server reservation and no repeat file selection.
        if (process.env.FOCUS_BROWSER !== 'webkit') {
            const backend = new FakeFocusBackend();
            backend.draftId = 51;
            const context = await browser.newContext({viewport:{width:390,height:844}});
            await context.addInitScript(() => {
                window.Capacitor = {
                    isNativePlatform: () => true, getPlatform: () => 'android',
                    isPluginAvailable: name => name === 'TrisMediaPicker',
                };
            });
            const {page, errors} = await pageFor(context, backend);
            await page.getByRole('button', {name:'Далее', exact:true}).click();
            await context.setOffline(true);
            await page.evaluate(() => window.dispatchEvent(new Event('offline')));
            const size = 16 * 1024 * 1024 + 1;
            await page.locator('#focus-native-gallery-0-0').setInputFiles({
                name:'large-offline.mp4', mimeType:'video/mp4', buffer:Buffer.alloc(size, 65),
            });
            await page.locator('[data-media-status="queued"]').waitFor();
            // The local commit must really exist, not merely a preview or a UI label.
            const uploadId = await page.waitForFunction(async () => {
                const records = await new Promise((resolve,reject) => {
                    const open = indexedDB.open('tris-focus-v2-recovery',2);
                    open.onerror = () => reject(open.error);
                    open.onsuccess = () => {
                        const db = open.result;
                        const tx = db.transaction('photos','readonly');
                        const request = tx.objectStore('photos').getAll();
                        request.onsuccess = () => resolve(request.result);
                        request.onerror = () => reject(request.error);
                        tx.oncomplete = () => db.close();
                    };
                });
                const saved = records.find(x => x.name === 'large-offline.mp4');
                return saved?.blob?.size === 16*1024*1024+1 ? saved.upload_id : false;
            }, null, {timeout:90000}).then(handle => handle.jsonValue());
            assert.equal(backend.startRequests,0);
            assert.deepEqual(errors,[]);
            await page.close();
            await context.setOffline(false);
            const reopened = await context.newPage();
            const reopenedErrors = [];
            reopened.on('pageerror',error=>reopenedErrors.push(error.message));
            await backend.wire(reopened);
            await reopened.goto(fixture,{waitUntil:'domcontentloaded'});
            await reopened.locator('#focus-cleaner').or(reopened.locator('#focus-question-0-0')).first().waitFor({timeout:15000});
            for(let i=0;backend.media[0][0].length!==1&&i<300;i++)await delay(100);
            assert.equal(backend.media[0][0].length,1,'Large video must attach automatically after reopening');
            assert.equal(backend.media[0][0][0].upload_id,uploadId);
            assert.equal(backend.sessions.size,1);
            assert.equal(backend.sessions.get(uploadId).received.size,17);
            assert.equal(await reopened.locator('[data-focus-resume-originals]').count(),0);
            assert.deepEqual(reopenedErrors,[]);
            console.log('PASS mobile UI: 16 MiB offline video survives close and attaches under its original UUID');
            await context.close();
        }

        // Short videos retain the same recovery behavior.
        {
            const backend = new FakeFocusBackend();
            backend.failChunksRemaining = 3;
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const { page, errors } = await pageFor(context, backend);
            await page.getByRole('button', { name: 'Далее' }).click();
            await page.locator('#focus-video-0-0').setInputFiles({
                name: 'cached-clip.mp4', mimeType: 'video/mp4', buffer: Buffer.from('short-test-video'),
            });
            await page.getByRole('dialog', { name: 'Подтвердить видео' }).waitFor();
            await page.getByRole('button', { name: 'Оставить видео' }).click();
            await page.getByText('Ошибка на сервере (503). Повторите попытку. Если ошибка сохраняется, обратитесь к администратору.', { exact: true }).first().waitFor({ timeout: 15000 });
            const uploadId = [...backend.sessions.keys()][0];
            assert.ok(uploadId);
            await page.reload({ waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Далее' }).click();
            const recoveryPath = await restoreInterruptedOriginalIfNeeded(page, {
                name: 'cached-clip.mp4', mimeType: 'video/mp4', buffer: Buffer.from('short-test-video'), video: true,
            });
            assert.ok(['local-backup', 'original-reselection'].includes(recoveryPath));
            // The local preview appears before the resumed server transfer
            // completes. Only server-acknowledged attachment counts as saved.
            for (let i = 0; backend.media[0][0].length !== 1 && i < 100; i++) await delay(100);
            assert.equal(backend.sessions.size, 1, 'Video recovery created a second upload.');
            assert.equal([...backend.sessions.keys()][0], uploadId);
            assert.equal(backend.media[0][0].length, 1);
            assert.deepEqual(errors, []);
            console.log('PASS mobile UI: short video recovers from interrupted upload after WebView reload');
            await context.close();
        }
    } catch (error) {
        console.error(logs.slice(-3000));
        throw error;
    } finally {
        await browser?.close();
        vite.kill('SIGTERM');
    }
}
await main();
