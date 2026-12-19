<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import FocusSearchSelect from './FocusSearchSelect.vue';
import RecommendationMediaPicker from './RecommendationMediaPicker.vue';
import RecommendationTextField from './RecommendationTextField.vue';
import { readWorkPosition, saveWorkPosition, clearWorkPosition } from './work-position.js';
import { backgroundMediaPlugin, cancelBackgroundMedia, discardCancelledBackgroundMedia } from './background-media.js';
import { createDockTransferProgress } from './dock-transfer-progress.mjs';
import { createLiveControlProjection } from './live-control-projection.mjs';
import FocusDateSelect from './FocusDateSelect.vue';
import { focusErrorMessage, focusResponseError } from './errors.js';
import { createFocusSession } from './session.js';
import FocusMediaViewer from './FocusMediaViewer.vue';
import FocusVideoThumb from './FocusVideoThumb.vue';
import { allowedFocusFile, canRetryFocusFile, focusFileMime, focusMediaRequest, isTransientFocusUploadError, transferFocusFile } from './media-upload';
import { cacheFocusPhoto, canCacheFocusMedia, chooseLocalRecovery, createLocalRecoveryQueue, deleteLocalRecovery, forgetCachedFocusPhoto, readCachedFocusPhotos, readLocalRecovery, recoveryScope, writeLocalRecovery } from './local-recovery';

const props = defineProps({
    bootstrapUrl: { type: String, required: true },
    draftUrl: { type: String, required: true },
    resetUrl: { type: String, default: '' },
    sessionUrl: { type: String, default: '' },
    sessionViewerId: { type: String, default: '' },
    submitUrl: { type: String, required: true },
    reviewStatusUrl: { type: String, default: '' },
    mediaStartUrl: { type: String, required: true },
    classicUrl: { type: String, required: true },
});

const loading = ref(true);
const loadError = ref('');
const syncError = ref('');
const state = ref('idle');
const control = ref(null);
const run = ref(null);
const rooms = ref([]);
const people = ref([]);
const apartments = ref([]);
const setup = ref({});
const answers = ref([]);
const media = ref([]);
const stage = ref('setup');
const activeRoom = ref(0);
const activeQuestion = ref(0);
let questionScrollUntil = 0;
let questionScrollFrame = 0;
let questionScrollSurface = null;
const lastQuestion = computed(() => Math.max(0, (currentRoom.value.items ?? []).length - 1));
// The main action follows unfinished required work, not the physical end of the list.
const nextQuestionTarget = computed(() => {
    const current = activeRoom.value;
    const pending = roomIndex => {
        const room = rooms.value[roomIndex];
        if (!room || room.is_optional) return [];
        return (room.items ?? []).flatMap((q, i) => !q.is_optional && !filled(roomIndex, i) ? [i] : []);
    };
    const here = pending(current);
    if (here.length) {
        const next = here.find(i => i > activeQuestion.value) ?? here.find(i => i < activeQuestion.value) ?? here[0];
        return { room: current, question: next };
    }
    for (let offset = 1; offset < rooms.value.length; offset++) {
        const room = (current + offset) % rooms.value.length;
        const remaining = pending(room);
        if (remaining.length) return { room, question: remaining[0] };
    }
    return null;
});
const nextQuestionLabel = computed(() => !nextQuestionTarget.value ? 'К сводке'
    : nextQuestionTarget.value.room !== activeRoom.value ? 'Следующая комната' : 'Далее');
const roomTabs = ref(null);
watch(stage, value => {
    const shell = document.querySelector('.tris-focus-shell');
    if (!shell) return;
    shell.dataset.dockAutohide = String(value === 'questions');
    if (value !== 'questions') shell.dataset.dockHidden = 'false';
});
watch([activeRoom, stage, roomTabs], () => {
    if (stage.value !== 'questions') return;
    const nav = roomTabs.value;
    const tab = nav?.querySelector('[aria-current="step"]');
    if (!tab) return;
    const bounds = nav.getBoundingClientRect();
    const rect = tab.getBoundingClientRect();
    const inset = 20;
    // Scroll the horizontal list only; never move the question page.
    if (rect.left < bounds.left + inset) nav.scrollLeft -= bounds.left + inset - rect.left;
    else if (rect.right > bounds.right - inset) nav.scrollLeft += rect.right - bounds.right + inset;
}, { flush: 'post' });
const blockedQuestion = ref(null);
const highlightedReviewQuestion = ref(null);
const submitting = ref(false);
const resetting = ref(false);
const resetDialog = ref(false);
const resetCancel = ref(null);
const submitError = ref('');
const finalResult = ref(null);
const uploads = ref([]);
const dockTransferProgress = createDockTransferProgress();
const liveControl = createLiveControlProjection();
const clearLiveControl = () => liveControl.clear();
const interruptedUploads = ref([]);
const viewerRole = ref('');
const viewerId = ref(null);
const testMode = ref(false);
const pickerFor = ref(null);
const nativeQueueReadFailed = ref(false);
// Check the Android bridge when the user taps, not only during Vue startup.
// A marked input lets the installed native Chrome client open the shared gallery.
function hasNativeMediaPicker() {
    return Boolean(window.Capacitor?.isPluginAvailable?.('TrisMediaPicker'));
}
function useAndroidMediaInput() {
    const bridge = window.Capacitor;
    return hasNativeMediaPicker() || (bridge?.isNativePlatform?.() && bridge?.getPlatform?.() === 'android');
}
const expandedAlbums = ref({});
const mediaError = ref('');
const photoCapture = ref(null);
const batchPreview = ref(null);
const batchPreviewActive = computed(() => batchPreview.value?.items?.[batchPreview.value.index] ?? null);
const videoLightbox = ref(null);
const lightbox = ref(null);
const galleryViewer = ref(null);
const cacheWarning = ref('');
const recoveringPhotos = ref(false);
const recoveryRecord = ref(null);
const recoveryMode = ref('');
const recoveryBusy = ref(false);
const recoveryError = ref('');
const localStorageAvailable = ref(true);
const connectionOnline = ref(navigator.onLine !== false);
let recoveryKey = null;
let acknowledgedForm = null;
let sentForm = null;
function formCopy(form) { return JSON.parse(JSON.stringify({ setup: form.setup, answers: form.answers })); }
function sandboxPreference(id) { return 'tris-focus-v2:sandbox-active:' + id; }
function rememberSandbox(active) {
    if (!viewerId.value) return;
    try {
        if (active) localStorage.setItem(sandboxPreference(viewerId.value), '1');
        else localStorage.removeItem(sandboxPreference(viewerId.value));
    } catch (_) {}
}
const localWriter = createLocalRecoveryQueue(async operation => {
    if (operation.type === 'delete') {
        await deleteLocalRecovery(operation.scope);
    } else {
        await writeLocalRecovery(operation.record);
    }
});
function queueLocalWrite(operation) {
    const pending = localWriter(operation);
    pending.catch(() => { localStorageAvailable.value = false; });
    return pending;
}

function saveLocalSnapshot() {
    if (!recoveryKey || !run.value || !control.value || recoveryMode.value || state.value === 'conflict') return;
    return queueLocalWrite({
        type: 'write',
        record: {
            scope: recoveryKey,
            saved_at: Date.now(),
            run_id: run.value.id,
            draft_id: run.value.draft_id,
            base_revision: run.value.revision,
            base_form: acknowledgedForm,
            sent_form: sentForm,
            setup: JSON.parse(JSON.stringify(setup.value)),
            answers: JSON.parse(JSON.stringify(answers.value)),
        },
    });
}
function settleLocalSnapshot() {
    if (!recoveryKey) return;
    if (changeSerial === acknowledgedSerial) {
        void queueLocalWrite({ type: 'delete', scope: recoveryKey });
    } else {
        saveLocalSnapshot();
    }
}
async function keepServerVersion() {
    if (!recoveryKey || recoveryBusy.value) return;
    recoveryBusy.value = true;
    recoveryError.value = '';
    try {
        await queueLocalWrite({ type: 'delete', scope: recoveryKey });
        recoveryRecord.value = null;
        recoveryMode.value = '';
        void restoreCachedPhotos();
    } catch (error) {
        recoveryError.value = 'Не удалось удалить локальную копию. Проверьте разрешения браузера.';
    } finally {
        recoveryBusy.value = false;
    }
}
function restoreLocalVersion(resumeMedia = true) {
    if (recoveryMode.value !== 'safe' || !recoveryRecord.value) return;
    const saved = recoveryRecord.value;
    if (run.value.draft_id == null) {
        run.value = { ...run.value, id: saved.run_id };
    }
    // Older recovery records may lack optional setup keys required by the API.
    // Preserve all saved values, fill only missing keys from bootstrap.
    setup.value = { ...setup.value, ...JSON.parse(JSON.stringify(saved.setup)) };
    answers.value = JSON.parse(JSON.stringify(saved.answers));
    recoveryRecord.value = null;
    recoveryMode.value = '';
    touch();
    if (resumeMedia !== false) void restoreCachedPhotos();
}
const busyUploads = computed(() => uploads.value.some(item => ['queued', 'uploading', 'attaching', 'error'].includes(item.status)));
let activeTransfers = 0;
let mediaCooldownUntil = 0;
let mediaCooldownTimer = null;
const photoRetryTimers = new Map();
const photoRetryDelays = [4_000, 15_000, 45_000];
let recoveringDraftMedia = false;
let attachInFlight = null;
let attachQueue = Promise.resolve();

let changeSerial = 0;
let acknowledgedSerial = 0;
let timer = null;
let inFlight = null;
let uncertainSnapshot = null;

const statusLabel = computed(() => testMode.value && state.value === 'synced' ? 'Тестовый черновик сохранён' : ({
    idle: 'Готово',
    dirty: 'Не сохранено',
    saving: 'Сохраняем…',
    synced: 'Сохранено',
    error: 'Ошибка сохранения',
    conflict: 'Конфликт черновика',
})[state.value] ?? 'Ожидание');

const totalRequired = computed(() => rooms.value.reduce((sum, room, roomIndex) => (
    sum + (room.items ?? []).filter(question => !room.is_optional && !question.is_optional).length
), 0));
const completedRequired = computed(() => rooms.value.reduce((sum, room, roomIndex) => (
    sum + (room.items ?? []).filter((question, questionIndex) =>
        !room.is_optional && !question.is_optional && filled(roomIndex, questionIndex)).length
), 0));
const currentRoom = computed(() => rooms.value[activeRoom.value] ?? { title: '', items: [] });
const canEdit = computed(() => Boolean(run.value && !resetting.value && !run.value.schema_conflict && state.value !== 'conflict' && !recoveryMode.value));
const peopleOptions = computed(() => viewerRole.value === 'admin'
    ? [{ id: '__test__', name: 'Тестовый сотрудник · без статистики', thumbnail: null }, ...people.value]
    : people.value);
// The previous cleaner is stored as a *name* in existing Control responses.
// Never send a user ID in this legacy field. Preserve names from older
// drafts even if the staff member is no longer active.
const previousPeopleOptions = computed(() => {
    const options = [{ id: '', name: 'Не указан', thumbnail: null },
        ...people.value.map(person => ({ ...person, id: person.name }))];
    const oldName = String(setup.value.previous_cleaner || '').trim();
    if (oldName && !options.some(person => person.id === oldName)) {
        options.push({ id: oldName, name: oldName + ' · из сохранённого контроля', thumbnail: null });
    }
    return options;
});
const outstandingMedia = computed(() => new Set([
    ...interruptedUploads.value.map(item => item.upload_id),
    ...uploads.value.filter(item => ['queued', 'uploading', 'attaching', 'error'].includes(item.status))
        .map(item => item.id),
]).size);
const canSubmitMedia = computed(() => outstandingMedia.value === 0 && !nativeQueueReadFailed.value && !recoveringPhotos.value);
const currentMediaTransfers = computed(() => uploads.value.filter(item =>
    ['queued', 'uploading', 'attaching'].includes(item.status)));
const failedMediaTransfers = computed(() => uploads.value.filter(item => item.status === 'error'));
const uploadingMediaCounts = computed(() => {
    const pending = currentMediaTransfers.value;
    const videos = pending.filter(item => focusFileMime(item.file).startsWith('video/')).length;
    return { photos: pending.length - videos, videos };
});
// Track all unfinished entries reactively, including failed transfers.
const transferSnapshot = computed(() => uploads.value.map(item => ({
    id: item.id, status: item.status, file: item.file, progress: item.progress,
})));
// Observe the existing transfer queue. No second upload pipeline or simulated progress.
function syncDockTransfers() {
    const indicator = document.querySelector('[data-dock-upload]');
    const untracked = recoveryNeedingInput.value.filter(record => !uploads.value.some(item => item.id === record.upload_id));
    const nativePending = untracked.filter(record => record.native_background || record.native_complete || record.status === 'ready');
    const pending = currentMediaTransfers.value.length + nativePending.length;
    const failed = failedMediaTransfers.value.length + untracked.length - nativePending.length;
    const { count: activeCount, percent } = dockTransferProgress.read(transferSnapshot.value);
    const count = activeCount + untracked.length;
    const progress = count ? Math.round((percent * activeCount + nativePending.reduce((sum, record) => sum + (record.native_progress || 0), 0)) / count) : 0;
    liveControl.update({pending, failed, percent: progress, online: connectionOnline.value});
    if (!indicator) return;
    indicator.hidden = count === 0;
    indicator.toggleAttribute('data-offline', !connectionOnline.value);
    indicator.toggleAttribute('data-failed', failed > 0);
    indicator.querySelector('[data-dock-upload-progress]').setAttribute('stroke-dasharray', progress + ' 100');
    indicator.setAttribute('aria-label', failed ? 'Ошибки загрузки: ' + failed :
        !connectionOnline.value ? 'Ожидают соединения: ' + pending :
        'Осталось файлов: ' + pending + ', прогресс загрузки: ' + progress + '%');
}
function fileCountLabel(n) {
    const rem100 = n % 100, rem10 = n % 10;
    return rem100 >= 11 && rem100 <= 14 ? 'файлов'
        : rem10 === 1 ? 'файл' : rem10 >= 2 && rem10 <= 4 ? 'файла' : 'файлов';
}
function retryFailedFiles() {
    for (const item of failedMediaTransfers.value) retryFile(item);
}
const recoveryNeedingInput = computed(() => interruptedUploads.value.filter(record =>
    !uploads.value.some(item => item.id === record.upload_id
        && ['queued', 'uploading', 'attaching'].includes(item.status))
    && !(media.value[record.room_index]?.[record.question_index] ?? [])
        .some(file => file.upload_id === record.upload_id)));

// A paused worker is not a lost file. The durable copy survives even when
// the network or session is unavailable. Only report missing original bytes.
const originalsNeeded = computed(() => recoveryNeedingInput.value.filter(record =>
    !loading.value && !recoveringPhotos.value && !nativeQueueReadFailed.value && record.status === 'pending'
    && !record.native_background && !record.native_complete
    && !uploads.value.some(item => item.id === record.upload_id)));
const persistingMedia = computed(() => uploads.value.filter(item =>
    item.status !== 'cancelled' && (item.nativeStaging || item.cachePending) && !item.nativeStaged && !item.cached).length);
const unsafeLocalMedia = computed(() => uploads.value.some(item =>
    ['queued', 'uploading', 'attaching', 'error'].includes(item.status)
    && !item.nativeStaged && !item.cached && !['ready','attached'].includes(item.info?.status)));

function openFirstFailedMedia() {
    const failed = failedMediaTransfers.value[0];
    const record = originalsNeeded.value[0];
    const room = failed ? failed.room : record?.room_index;
    const question = failed ? failed.question : record?.question_index;
    if (room == null || question == null) return;
    goRoom(room);
    void nextTick(() => focusQuestion(room, question));
}

async function removeInterruptedMedia(record) {
    if (!canEdit.value || record.status !== 'pending' || !window.confirm('Убрать незагруженное вложение?')) return;
    try {
        await cancelBackgroundMedia(record.upload_id);
        let info;
        try {
            info = await focusMediaRequest(record.status_url, 'GET', undefined, csrf);
        } catch (error) {
            if (error.status !== 404 || !record.native_local) throw error;
            // Replay the stable ID after stopping the worker, so a racing
            // reservation cannot leave an invisible pending server upload.
            info = await focusMediaRequest(props.mediaStartUrl, 'POST', {
                upload_id: record.upload_id, control_id: record.control_id,
                draft_id: record.draft_id, run_id: record.run_id,
                schema_version: record.schema_version, test_mode: !!record.test_mode,
                room_index: record.room_index, question_index: record.question_index,
                original_name: record.original_name, mime: record.mime, size: record.size,
            }, csrf);
        }
        if (info.status !== 'pending') {
            if (info.status === 'ready' || info.status === 'attached') {
                record.status = 'ready';
                await attachReadyDraft(record);
                return;
            }
            if (info.status !== 'cancelled') throw new Error('Не удалось проверить файл.');
        } else {
            await focusMediaRequest(info.urls.cancel, 'DELETE', undefined, csrf);
        }
        await discardCancelledBackgroundMedia(record.upload_id).catch(() => {});
        interruptedUploads.value = interruptedUploads.value.filter(item => item.upload_id !== record.upload_id);
        if (recoveryKey) await forgetCachedFocusPhoto(recoveryKey, record.upload_id).catch(() => {});
    } catch (error) {
        mediaError.value = focusErrorMessage(error, 'Не удалось убрать вложение.');
    }
}

const csrf = createFocusSession({
    token: document.querySelector('meta[name="csrf-token"]')?.content ?? '',
    endpoint: props.sessionUrl,
    viewerId: props.sessionViewerId,
    onToken: token => document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token),
});

function newUploadId() {
    // randomUUID is restricted to secure contexts. Local Android development
    // can use HTTP, but getRandomValues is available there as well.
    if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

async function fetchJson(url, options = {}) {
    // Draft requests may succeed even when Telegram loses their response.
    // A bounded timeout lets the existing same-revision replay protocol
    // recover rather than leaving the UI stuck on “Сохраняем…” forever.
    const controller = new AbortController();
    const abort = () => controller.abort();
    options.signal?.addEventListener('abort', abort, { once: true });
    let timeoutFired = false;
    const timeout = setTimeout(() => { timeoutFired = true; controller.abort(); }, 25_000);
    let response;
    try {
        response = await csrf.request(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                ...(options.body ? { 'Content-Type': 'application/json' } : {}),
            },
            ...options,
            signal: controller.signal,
        });
    } catch (error) {
        if (timeoutFired) throw new Error('Соединение зависло. При восстановлении повторим сохранение без потери ответов.');
        throw error;
    } finally {
        clearTimeout(timeout);
        options.signal?.removeEventListener('abort', abort);
    }
    const data = await response.json().catch(() => null);
    if (!response.ok) throw focusResponseError(response.status, data ?? {});
    if (!data || typeof data !== 'object') {
        throw focusResponseError(response.redirected ? 401 : 502, {});
    }
    return data;
}

function rememberWorkPosition() {
    if (loading.value || !run.value?.draft_id || !recoveryKey || recoveryMode.value || run.value?.schema_conflict || resetting.value) return;
    try {
        saveWorkPosition(window.localStorage, recoveryKey, run.value.id, {
            stage: stage.value, room: activeRoom.value, question: activeQuestion.value,
        });
    } catch (_) {}
}

function restoreWorkPosition() {
    if (!run.value?.draft_id || !recoveryKey || !canEdit.value || Object.keys(setupProblems.value).length) return;
    let position;
    try { position = readWorkPosition(window.localStorage, recoveryKey, run.value.id, rooms.value); }
    catch (_) { return; }
    if (!position || position.stage === 'setup') return;
    if (position.stage === 'review' && !firstMissing()) {
        stage.value = 'review';
        return;
    }
    goRoom(position.room);
    activeQuestion.value = position.question;
    const runId = run.value.id;
    void nextTick(() => {
        if (run.value?.id === runId && stage.value === 'questions') focusQuestion(position.room, position.question);
    });
}

function retrySaveLater(delay) {
    clearServerWait();
    serverWaiting.value = true;
    const requestedRun = run.value?.id;
    serverRetryTimer = setTimeout(() => {
        clearServerWait();
        if (run.value?.id === requestedRun && canEdit.value) void flush().finally(pumpTransfers);
    }, delay);
}

async function initialize({ resumeSandbox = true, forceSandbox = false } = {}) {
    // The same component can switch between real and test runs.
    // Never retain draft revisions, recovery prompts or old-run timers.
    clearTimeout(timer);
    timer = null;
    changeSerial = 0;
    acknowledgedSerial = 0;
    uncertainSnapshot = null;
    acknowledgedForm = null;
    sentForm = null;
    syncError.value = '';
    recoveryRecord.value = null;
    recoveryMode.value = '';
    recoveryKey = null;
    loading.value = true;
    loadError.value = '';
    testMode.value = false;
    interruptedUploads.value = [];
    pickerFor.value = null;
    expandedAlbums.value = {};
    mediaError.value = '';
    cacheWarning.value = '';
    closePhotoCapture();
    closeBatchPreview();
    closeLightbox();
    closeVideoLightbox();
    galleryViewer.value = null;
    cleanupPreviews();
    dockTransferProgress.reset();
    uploads.value = [];
    try {
        if (props.reviewStatusUrl) {
            finalResult.value = await fetchJson(props.reviewStatusUrl);
            if(finalResult.value?.media?.state==='complete' && finalResult.value?.result_url){
                stage.value='redirecting';
                window.location.replace(finalResult.value.result_url);
                return;
            }
            stage.value = 'done';
            state.value = 'synced';
            return;
        }
        let data = await fetchJson(props.bootstrapUrl);
        if (props.sessionViewerId && Number(data.viewer?.id) !== Number(props.sessionViewerId)) throw focusResponseError(401);
        viewerRole.value = data.viewer?.role ?? '';
        viewerId.value = data.viewer?.id ?? null;
        let savedSandbox = false;
        try { savedSandbox = localStorage.getItem(sandboxPreference(viewerId.value)) === '1'; } catch (_) {}
        if (viewerRole.value === 'admin' && (forceSandbox || (resumeSandbox && savedSandbox && !new URL(props.bootstrapUrl,location.href).searchParams.has('task')))) {
            const sandboxUrl = new URL(props.bootstrapUrl, location.href);
            sandboxUrl.searchParams.delete('task');
            sandboxUrl.searchParams.set('test_mode','1');
            const sandbox = await fetchJson(sandboxUrl.href);
            if (!sandbox.test_mode || Number(sandbox.viewer?.id) !== Number(viewerId.value)) throw focusResponseError(401);
            data = sandbox;
            testMode.value = true;
            rememberSandbox(true);
        }
        interruptedUploads.value = data.pending_uploads ?? [];
        control.value = data.control;
        run.value = data.run;
        rooms.value = data.rooms ?? [];
        people.value = data.people ?? [];
        apartments.value = data.apartments ?? [];
        setup.value = data.setup ?? {};
        answers.value = data.answers ?? [];
        media.value = data.media ?? [];
        acknowledgedForm = formCopy({setup:setup.value, answers:answers.value});
        if (data.run?.schema_conflict) {
            state.value = 'conflict';
            syncError.value = 'Шаблон контроля изменился. Нажмите «Сбросить контроль», чтобы начать заново. Старый черновик сохранится отдельно.';
        } else {
            state.value = 'idle';
            recoveryKey = recoveryScope(data.viewer?.id, data.control?.id, data.control?.schema_version);
            if (recoveryKey && testMode.value) recoveryKey += ':sandbox';
            if (recoveryKey) {
                try {
                    const saved = await readLocalRecovery(recoveryKey);
                    const shapeMatches = saved && rooms.value.every((room, index) => (
                        Array.isArray(saved.answers?.[index])
                        && saved.answers[index].length === (room.items ?? []).length
                    ));
                    const decision = shapeMatches
                        ? chooseLocalRecovery(saved, {
                            scope: recoveryKey, run: data.run, setup: data.setup, answers: data.answers,
                        })
                        : 'none';
                    if (decision === 'safe' || decision === 'conflict') {
                        recoveryRecord.value = saved;
                        recoveryMode.value = decision;
                    } else if (saved && (decision === 'synced' || decision === 'expired')) {
                        await queueLocalWrite({ type: 'delete', scope: recoveryKey });
                    }
                } catch (ignored) {
                    localStorageAvailable.value = false;
                }
            } else {
                localStorageAvailable.value = false;
            }
        }
        stage.value = 'setup';
        // Same run and revision (or an entirely local first draft): safe to resume
        // without asking the employee to pick a version before media can upload.
        if (recoveryMode.value === 'safe') restoreLocalVersion(false);
        if (!recoveryMode.value && !data.run?.schema_conflict) {
            await restoreNativeStaged();
            await autoAttachReadyDraftFiles();
            if (recoveryKey) await restoreCachedPhotos();
            restoreWorkPosition();
            if (testMode.value && !run.value?.draft_id && changeSerial === acknowledgedSerial) touch();
        }
    } catch (error) {
        loadError.value = focusErrorMessage(error, 'Не удалось загрузить контроль.');
    } finally {
        loading.value = false;
    }
}

let nativeQueueRead = null;
async function restoreNativeStaged() {
    if (nativeQueueRead) return nativeQueueRead;
    nativeQueueRead = readNativeStaged().finally(() => { nativeQueueRead = null; });
    return nativeQueueRead;
}
async function readNativeStaged() {
    const native = backgroundMediaPlugin();
    if (!native || !recoveryKey || !run.value?.draft_id || !canEdit.value) return true;
    const runId = run.value.id, draftId = run.value.draft_id;
    try {
        const { records } = await native.listStaged({ scope: recoveryKey, runId });
        if (!Array.isArray(records)) throw new Error('Invalid native queue');
        if (run.value?.id !== runId || !canEdit.value) return false;
        nativeQueueReadFailed.value = false;
        for (const record of records ?? []) {
            if (Number(record.draft_id) !== Number(draftId)
                || Number(record.control_id) !== Number(control.value.id)
                || record.schema_version !== control.value.schema_version
                || record.run_id !== runId
                || !/^[0-9a-f-]{36}$/i.test(record.upload_id)
                || !rooms.value[record.room_index]?.items?.[record.question_index]) continue;
            if ((media.value[record.room_index]?.[record.question_index] ?? []).some(file => file.upload_id === record.upload_id)) {
                if (record.local_complete && connectionOnline.value) void native.resume({ uploadId: record.upload_id, csrf: csrf.value }).catch(() => {});
                continue;
            }
            const existing = interruptedUploads.value.find(item => item.upload_id === record.upload_id);
            const local = {
                native_local: true, native_complete: !!record.local_complete,
                native_background: !!record.local_complete,
            };
            if (existing) Object.assign(existing, local);
            else interruptedUploads.value.push({
                ...record, ...local, status: 'pending',
                status_url: props.mediaStartUrl + '/' + encodeURIComponent(record.upload_id),
            });
            // The picker already queued the copy. Reconciliation will resume
            // inactive jobs with the current session, without delaying UI.
        }
        return true;
    } catch (error) {
        if (run.value?.id === runId) {
            nativeQueueReadFailed.value = true;
            cacheWarning.value = 'Не удалось прочитать постоянную очередь на устройстве.';
        }
        return false;
    }
}

async function restoreCachedPhotos() {
    if (!recoveryKey || recoveryMode.value || !run.value || recoveringPhotos.value || resetting.value) return;
    recoveringPhotos.value = true;
    try {
        const cached = await readCachedFocusPhotos(recoveryKey, Date.now(), run.value.id);
        for (const saved of cached) {
            if (resetting.value) return;
            // Never attach a cached file to a different draft/run.
            if (saved.run_id !== run.value.id) {
                cacheWarning.value = 'На устройстве остались материалы другой проверки. Они не будут загружены в этот контроль.';
                continue;
            }
            if (!rooms.value[saved.room]?.items?.[saved.question]) continue;
            if ((media.value[saved.room]?.[saved.question] ?? []).some(file => file.upload_id === saved.upload_id)) {
                await forgetCachedFocusPhoto(recoveryKey, saved.upload_id);
                continue;
            }
            if (uploads.value.some(item => item.id === saved.upload_id)) continue;
            const record = interruptedUploads.value.find(item => item.upload_id === saved.upload_id);
            if (record?.native_complete && record.native_background) continue;
            const file = new File([saved.blob], saved.name, { type: saved.mime });
            if (allowedFocusFile(file)) continue;
            uploads.value.push({
                id: saved.upload_id, file, room: saved.room, question: saved.question,
                record: record || null, status: 'queued', progress: 0, error: '',
                info: null, controller: null, preview_url: URL.createObjectURL(file),
                cached: true, nativeStaged: !!record?.native_complete,
            });
        }
        pumpTransfers();
    } catch (error) {
        cacheWarning.value = 'Не удалось прочитать локальные материалы. Повторите проверку сохранённых файлов после восстановления доступа к хранилищу.';
    } finally {
        recoveringPhotos.value = false;
    }
}

function takePhoto(event, room, question) { takeCapture(event, room, question, 'image'); }
function takeVideo(event, room, question) { takeCapture(event, room, question, 'video'); }
function takeCapture(event, room, question, kind) {
    const file = event.target.files?.[0];
    event.target.value = '';
    beginCapture(file, room, question, kind);
}
function beginCapture(file, room, question, kind) {
    pickerFor.value = null;
    if (!file || !canEdit.value) return;
    mediaError.value = '';
    const error = allowedFocusFile(file);
    if (error || !focusFileMime(file).startsWith(kind + '/')) {
        mediaError.value = error || (kind === 'image' ? 'Нужна фотография.' : 'Нужно видео MP4, MOV или WebM.');
        return;
    }
    closePhotoCapture();
    photoCapture.value = {
        file, room, question, kind, preview_url: URL.createObjectURL(file), saving: false,
    };
}
function closePhotoCapture() {
    if (photoCapture.value?.preview_url) URL.revokeObjectURL(photoCapture.value.preview_url);
    photoCapture.value = null;
}
function retakePhoto() {
    const current = photoCapture.value;
    if (!current || current.saving) return;
    const input = document.getElementById((current.kind === 'video' ? 'focus-video-' : 'focus-camera-') + current.room + '-' + current.question);
    closePhotoCapture();
    input?.click();
}
async function confirmPhoto() {
    const current = photoCapture.value;
    if (!current || current.saving) return;
    current.saving = true;
    // First ensure this run has a server-owned draft. A freshly created
    // phone photo must not be cached with a run ID the server never saw.
    if (!run.value?.draft_id) {
        touch();
        if (!(await ensureSynced()) || !run.value?.draft_id) {
            mediaError.value = 'Не удалось создать черновик. Проверьте соединение и повторите подтверждение фото.';
            current.saving = false;
            return;
        }
    }
    const queued = await queueSelectedFiles([current.file], current.room, current.question,
        { replaceUploadId: current.replaceUploadId });
    if (queued) closePhotoCapture();
    else current.saving = false;
}
function beginBatchPreview(selected, room, question) {
    if (!canEdit.value) return;
    const available = Math.max(0, 12 - mediaCountAt(room, question));
    const accepted = [];
    let rejected = 0;
    for (const original of selected) {
        if (accepted.length >= available) { rejected++; continue; }
        const mime = focusFileMime(original);
        const file = original.type ? original : new File([original], original.name, { type: mime });
        const validationError = allowedFocusFile(file);
        if (validationError) { mediaError.value = validationError; rejected++; continue; }
        accepted.push({
            id: newUploadId(), file, mime, url: URL.createObjectURL(file),
        });
    }
    if (!accepted.length) {
        if (!mediaError.value) mediaError.value = 'Нет места для новых файлов: не больше 12 вложений на вопрос.';
        return;
    }
    closeBatchPreview();
    batchPreview.value = { room, question, items: accepted, index: 0, saving: false };
    if (rejected) mediaError.value = 'Выбраны только подходящие файлы в пределах лимита 12 вложений.';
}
function closeBatchPreview() {
    if (batchPreview.value?.saving) return;
    for (const item of batchPreview.value?.items ?? []) URL.revokeObjectURL(item.url);
    batchPreview.value = null;
}
function dropBatchFile(id) {
    const preview = batchPreview.value;
    if (!preview || preview.saving) return;
    const file = preview.items.find(item => item.id === id);
    if (file) URL.revokeObjectURL(file.url);
    preview.items = preview.items.filter(item => item.id !== id);
    preview.index = Math.max(0, Math.min(preview.index, preview.items.length - 1));
    if (!preview.items.length) closeBatchPreview();
}
async function confirmBatch() {
    const preview = batchPreview.value;
    if (!preview || preview.saving || !preview.items.length) return;
    preview.saving = true;
    try {
        const queued = await queueSelectedFiles(preview.items.map(item => item.file), preview.room, preview.question);
        if (queued) {
            preview.saving = false;
            closeBatchPreview();
        } else {
            preview.saving = false;
        }
    } catch (error) {
        mediaError.value = focusErrorMessage(error, 'Не удалось добавить выбранные файлы.');
        preview.saving = false;
    }
}

function beginSavedReplacement(event, room, question, previous) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!canEdit.value || !file || !previous?.upload_id) return;
    if (mediaCountAt(room, question) >= 12) {
        mediaError.value = 'Лимит 12 вложений. Сначала удалите один файл, затем загрузите замену.';
        return;
    }
    if (busyUploads.value || attachInFlight) {
        mediaError.value = 'Дождитесь завершения текущих загрузок перед заменой.';
        return;
    }
    const mime = focusFileMime(file);
    beginCapture(file, room, question, mime.startsWith('video/') ? 'video' : 'image');
    if (photoCapture.value) photoCapture.value.replaceUploadId = previous.upload_id;
}

function openLightbox(file) {
    if (mediaIsVideo(file)) return;
    // Gallery tiles load inexpensive 360px thumbnails; fullscreen must open
    // the original file. HEIC may not be supported by the browser, in which
    // case the generated JPEG thumbnail is a safe fallback.
    const url = file.preview_url || file.url || file.thumbnail_url || '';
    if (url) lightbox.value = {
        url, fallback_url: file.thumbnail_url || '', failed: false,
        name: file.name || file.original_name || 'Фотография',
    };
}
function lightboxImageFailed() {
    if (!lightbox.value) return;
    if (lightbox.value.fallback_url && lightbox.value.url !== lightbox.value.fallback_url) {
        lightbox.value = { ...lightbox.value, url: lightbox.value.fallback_url };
    } else {
        lightbox.value = { ...lightbox.value, failed: true };
    }
}
function closeLightbox() { lightbox.value = null; }
function openVideoLightbox(file) {
    const url = mediaPreview(file);
    if (url) videoLightbox.value = { url, name: file.name || file.original_name || 'Видео' };
}
function closeVideoLightbox() { videoLightbox.value = null; }
function galleryEntries(room, question) {
    return visibleMediaAt(room, question).filter(entry => Boolean(entry.url));
}
function openGallery(room, question, selected) {
    const entries = galleryEntries(room, question);
    const index = entries.findIndex(entry => entry.key === selected.key);
    if (index < 0) return;
    const host = document.getElementById('focus-shared-media-viewer');
    galleryViewer.value = { room, question, index };
    if (host) {
        host.dispatchEvent(new CustomEvent('tris-focus-media-open', { detail: {
            items: entries.map(entry => ({
                key: entry.key, kind: mediaIsVideo(entry) ? 'video' : 'image',
                url: entry.source?.preview_url || entry.source?.url || entry.url,
                fallback_url: entry.source?.thumbnail_url || '',
                caption: entry.name || '',
                replaceable: canEdit.value && entry.kind === 'saved' && Boolean(entry.source?.upload_id) && mediaCountAt(room, question) < 12,
            })),
            index, title: rooms.value[room]?.title || 'Фото и видео',
            trigger: document.activeElement,
        }}));
    }
}
const usesSharedViewer = Boolean(document.getElementById('focus-shared-media-viewer'));
function replaceFromGallery(event) {
    const current = galleryViewer.value;
    if (!current) return;
    const entry = galleryEntries(current.room, current.question).find(item => item.key === event.detail?.key);
    if (!entry || entry.kind !== 'saved') return;
    beginSavedReplacement(event.detail.event, current.room, current.question, entry.source);
    galleryViewer.value = null;
}
const galleryItems = computed(() => galleryViewer.value
    ? galleryEntries(galleryViewer.value.room, galleryViewer.value.question) : []);
async function removeGalleryItem(item) {
    if (!galleryViewer.value || !item) return;
    const { room, question } = galleryViewer.value;
    galleryViewer.value = null;
    if (item.kind === 'saved') await removeSavedMedia(room, question, item.source);
    else if (item.kind === 'upload') await cancelFile(item.source);
}


async function choosePerson(id) {
    if (!canEdit.value) return;
    if (id === '__test__') {
        if (viewerRole.value !== 'admin' || testMode.value) return;
        if (busyUploads.value) {
            syncError.value = 'Завершите или отмените реальные загрузки перед переходом в тест.';
            return;
        }
        if (!(await ensureSynced())) {
            syncError.value = syncError.value || 'Сначала сохраните рабочий черновик.';
            return;
        }
        await initialize({ forceSandbox: true });
        return;
    }
    if (testMode.value) return;
    setup.value.cleaner_id = id;
    touch();
}
function chooseApartment(id) {
    if (!canEdit.value) return;
    setup.value.apartment_id = id;
    touch();
}
function choosePreviousCleaner(name) {
    if (!canEdit.value) return;
    setup.value.previous_cleaner = String(name ?? '');
    touch();
}
async function exitTestMode() {
    if (!testMode.value) return;
    // Never switch the active Vue run while a test upload/save callback is
    // in flight: that could otherwise write to the newly bootstrapped real run.
    if (busyUploads.value || attachInFlight || inFlight || submitting.value) {
        syncError.value = 'Сначала завершите или отмените тестовые загрузки и дождитесь сохранения ответов.';
        return;
    }
    if (!finalResult.value && !(await ensureSynced())) {
        syncError.value = syncError.value || 'Сначала сохраните тестовый черновик.';
        return;
    }
    finalResult.value = null;
    rememberSandbox(false);
    await initialize({ resumeSandbox: false }); // Restore real data only.
}
async function startNewSandboxTest() {
    if (!testMode.value || stage.value !== 'done' || submitting.value || busyUploads.value) return;
    finalResult.value = null;
    await initialize({ forceSandbox: true });
}
function resumeDraftFiles(event) {
    const selected = Array.from(event.target.files ?? []);
    event.target.value = '';
    mediaError.value = '';
    if (!canEdit.value) return;
    let restored = 0;
    for (const file of selected) {
        const record = interruptedUploads.value.find(item =>
            item.status === 'pending'
            && item.original_name === file.name && Number(item.size) === file.size
            && item.mime === focusFileMime(file)
            && !uploads.value.some(upload => upload.id === item.upload_id &&
                ['queued', 'uploading', 'attaching'].includes(upload.status)));
        if (!record) continue;
        const error = allowedFocusFile(file);
        if (error) { mediaError.value = error; continue; }
        const previous = uploads.value.find(upload => upload.id === record.upload_id);
        const data = {
            id: record.upload_id, file, record, room: record.room_index,
            question: record.question_index, status: 'queued', progress: 0,
            error: '', controller: null, info: null, preview_url: URL.createObjectURL(file),
        };
        if (previous) {
            if (previous.preview_url) URL.revokeObjectURL(previous.preview_url);
            Object.assign(previous, data);
        } else uploads.value.push(data);
        restored++;
    }
    if (restored) pumpTransfers();
    if (restored !== selected.length) {
        mediaError.value = 'Не все файлы удалось сопоставить. Откройте нужный вопрос, уберите потерянное вложение и добавьте новое.';
    }
}
let readyDraftRecoveryRunning = false;
async function autoAttachReadyDraftFiles() {
    if (resetting.value || readyDraftRecoveryRunning || !connectionOnline.value || activeTransfers || attachInFlight) return;
    readyDraftRecoveryRunning = true;
    try {
        for (const record of [...interruptedUploads.value]) {
            if (!canEdit.value || activeTransfers || attachInFlight) return;
            if (record.status === 'ready') await attachReadyDraft(record);
        }
    } finally {
        readyDraftRecoveryRunning = false;
    }
}

async function attachReadyDraft(record) {
    if (!canEdit.value || record.status !== 'ready') return;
    if (activeTransfers || attachInFlight) {
        mediaError.value = 'Подождите завершения текущих загрузок.';
        return;
    }
    mediaError.value = '';
    try {
        if (!(await ensureSynced()) || resetting.value) throw new Error('Не удалось сохранить ответы.');
        attachInFlight = true;
        const info = await focusMediaRequest(record.status_url, 'GET', undefined, csrf);
        if (info.status !== 'ready' && info.status !== 'attached') {
            throw new Error('Файл ещё не готов. Выберите исходный файл для возобновления.');
        }
        const attached = await focusMediaRequest(info.urls.attach, 'POST', {
            draft_id: run.value.draft_id, expected_revision: run.value.revision,
        }, csrf);
        run.value = { ...run.value, ...attached.run };
        const files = media.value[record.room_index][record.question_index];
        if (!files.some(file => file.upload_id === attached.media_item.upload_id)) {
            files.push(attached.media_item);
        }
        interruptedUploads.value = interruptedUploads.value.filter(item => item.upload_id !== record.upload_id);
        void backgroundMediaPlugin()?.resume({ uploadId: record.upload_id, csrf: csrf.value }).catch(() => {});
        if (recoveryKey) void forgetCachedFocusPhoto(recoveryKey, record.upload_id).catch(() => {});
    } catch (error) {
        mediaError.value = focusErrorMessage(error, 'Не удалось прикрепить готовый файл.');
    } finally {
        attachInFlight = false;
    }
}

function filled(room, question) {
    const answer = answers.value[room]?.[question];
    return Boolean(String(answer?.selected ?? '').trim() || String(answer?.custom ?? '').trim());
}

function roomCompleted(index) {
    return (rooms.value[index]?.items ?? []).filter((question, qIndex) =>
        !(rooms.value[index]?.is_optional || question.is_optional) && filled(index, qIndex)).length;
}

function roomRequired(index) {
    return (rooms.value[index]?.items ?? []).filter(question =>
        !(rooms.value[index]?.is_optional || question.is_optional)).length;
}

function isNegative(question, selected) {
    const options = question?.answer_options_scored ?? [];
    if (!selected || !['options', 'both'].includes(question.answer_type ?? 'options') || !options.length) return false;
    const maximum = Math.max(0, ...options.map(option => Number(option.points ?? 0)));
    const points = options.reduce((result, option, index) => {
        const matches = [option.value ?? option.label ?? '', option.label ?? '', 'option_' + index];
        return matches.map(String).includes(String(selected).trim()) ? Number(option.points ?? 0) : result;
    }, 0);
    return maximum > 0 && points < maximum;
}

function reviewDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value ?? ''));
    return match ? match[3] + '.' + match[2] + '.' + match[1] : value || '—';
}
const reviewCleanerName = computed(() => testMode.value || setup.value.cleaner_id === '__test__'
    ? 'Тестовый сотрудник'
    : people.value.find(person => String(person.id) === String(setup.value.cleaner_id))?.name || 'Не выбран');
const reviewApartmentName = computed(() => apartments.value
    .find(apartment => String(apartment.id) === String(setup.value.apartment_id))?.name || 'Не выбрана');
const reviewCleanerPhoto = computed(() => people.value.find(person => String(person.id) === String(setup.value.cleaner_id))?.thumbnail || '');
const reviewApartmentPhoto = computed(() => apartments.value.find(apartment => String(apartment.id) === String(setup.value.apartment_id))?.thumbnail || '');
const reviewPreviousPhoto = computed(() => previousPeopleOptions.value.find(person => String(person.id) === String(setup.value.previous_cleaner))?.thumbnail || '');
const reviewFindings = computed(() => {
    const findings = [];
    rooms.value.forEach((room, roomIndex) => {
        (room.items ?? []).forEach((question, questionIndex) => {
            const answer = answers.value[roomIndex]?.[questionIndex];
            if (!isNegative(question, answer?.selected)) return;
            const options = question.answer_options_scored ?? [];
            const selectedOption = options.find((option, i) => optionValue(option, i) === String(answer.selected)
                || String(option.label) === String(answer.selected));
            findings.push({
                key: roomIndex + ':' + questionIndex, roomIndex, questionIndex,
                roomTitle: room.title || 'Комната ' + (roomIndex + 1),
                title: question.question || 'Вопрос ' + (questionIndex + 1),
                answer: selectedOption?.label || answer?.selected || 'Замечание',
                comment: String(answer?.custom ?? '').trim(),
                mediaCount: mediaCountAt(roomIndex, questionIndex),
            });
        });
    });
    return findings;
});
const reviewMediaStats = computed(() => {
    let photos = 0, videos = 0;
    rooms.value.forEach((room, roomIndex) => {
        (room.items ?? []).forEach((_, questionIndex) => {
            for (const item of visibleMediaAt(roomIndex, questionIndex)) {
                if (mediaIsVideo(item)) videos++;
                else photos++;
            }
        });
    });
    return { photos, videos, total: photos + videos, waiting: outstandingMedia.value };
});
async function openReviewFinding(finding) {
    goRoom(finding.roomIndex);
    highlightedReviewQuestion.value = finding.questionIndex;
    focusQuestion(finding.roomIndex, finding.questionIndex);
}

function optionValue(option, index) {
    return String(option.value ?? option.label ?? 'option_' + index);
}

function changeAnswer(room, index, value) {
    const answer = answers.value[room][index];
    if (answer.selected === value) return;
    answer.selected = value;
    // Corrective form is intentionally hidden in this release.
    answer.corrective = { repeats: null, action: '', recheck: null };
    touch();
}

function touch() {
    if (!canEdit.value) return;
    changeSerial++;
    state.value = 'dirty';
    syncError.value = '';
    saveLocalSnapshot();
    queueSave();
}

function queueSave(delay = 800) {
    clearTimeout(timer);
    if (!connectionOnline.value) {
        // Local recovery snapshots still continue to be queued in IndexedDB.
        state.value = 'dirty';
        return;
    }
    timer = setTimeout(() => { void flush(); }, delay);
}

function takeSnapshot() {
    return {
        control_id: control.value.id,
        run_id: run.value.id,
        schema_version: control.value.schema_version,
        draft_id: run.value.draft_id ?? null,
        expected_revision: run.value.revision ?? 0,
        setup: {
            cleaner_id: setup.value.cleaner_id ?? null,
            apartment_id: setup.value.apartment_id ?? null,
            is_assigned: Boolean(setup.value.is_assigned),
            previous_cleaner: setup.value.previous_cleaner ?? '',
            cleaning_date: setup.value.cleaning_date ?? null,
            inspection_date: setup.value.inspection_date ?? null,
            comment: setup.value.comment ?? '',
        },
        answers: JSON.parse(JSON.stringify(answers.value)),
        test_mode: testMode.value,
    };
}

async function flush() {
    clearTimeout(timer);
    timer = null;
    if (!canEdit.value) return false;
    if (!connectionOnline.value) {
        state.value = 'dirty';
        syncError.value = localStorageAvailable.value
            ? 'Нет интернета. Изменения остаются на этом устройстве, сервер ещё не подтвердил их.'
            : 'Нет интернета и локальная копия недоступна. Не закрывайте Telegram до восстановления связи.';
        return false;
    }
    if (attachInFlight) { queueSave(450); return false; }
    if (inFlight) return inFlight;
    if (!uncertainSnapshot && changeSerial === acknowledgedSerial) return true;

    const snapshot = uncertainSnapshot ?? takeSnapshot();
    const serial = uncertainSnapshot ? uncertainSnapshot.serial : changeSerial;
    const body = uncertainSnapshot ? uncertainSnapshot.body : snapshot;
    state.value = 'saving';
    sentForm = formCopy(body);
    saveLocalSnapshot();

    inFlight = (async () => {
        try {
            const result = await fetchJson(props.draftUrl, {
                method: 'POST',
                body: JSON.stringify(body),
            });
            run.value = { ...run.value, ...result.run };
            uncertainSnapshot = null;
            acknowledgedForm = formCopy(body);
            sentForm = null;
            acknowledgedSerial = Math.max(acknowledgedSerial, serial);
            state.value = changeSerial === acknowledgedSerial ? 'synced' : 'dirty';
            syncError.value = '';
            settleLocalSnapshot();
            return true;
        } catch (error) {
            // Retry the identical body before sending any newer edits. The backend
            // detects a lost acknowledgement and returns the original revision.
            uncertainSnapshot = error.status === 422 ? null : { body, serial };
            if (error.status === 422) sentForm = null;
            saveLocalSnapshot();
            state.value = error.status === 409 ? 'conflict' : 'error';
            syncError.value = focusErrorMessage(error, 'Не удалось сохранить изменения.');
            return false;
        } finally {
            inFlight = null;
            if (state.value === 'dirty') queueSave(0);
        }
    })();
    return inFlight;
}

async function ensureSynced() {
    const deadline = Date.now() + 35_000;
    while (Date.now() < deadline) {
        if (!canEdit.value || !connectionOnline.value) return false;
        // An attachment temporarily owns the draft revision, not a save error.
        if (attachInFlight) {
            await new Promise(resolve => setTimeout(resolve, 80));
            continue;
        }
        clearTimeout(timer);
        const ok = await flush();
        if (!ok) return false;
        if (changeSerial === acknowledgedSerial && !inFlight && !attachInFlight) return true;
    }
    return false;
}

function firstMissing() {
    for (let roomIndex = 0; roomIndex < rooms.value.length; roomIndex++) {
        const room = rooms.value[roomIndex];
        for (let questionIndex = 0; questionIndex < (room.items ?? []).length; questionIndex++) {
            if (!room.is_optional && !room.items[questionIndex].is_optional && !filled(roomIndex, questionIndex)) {
                return { roomIndex, questionIndex };
            }
        }
    }
    return null;
}

function scrollFocusTop(behavior = 'instant') {
    const surface = document.querySelector('[data-focus-scroll]');
    if (surface) surface.scrollTo({ top: 0, behavior });
    else window.scrollTo({ top: 0, behavior });
}

function trackQuestionScroll() {
    if (questionScrollFrame || stage.value !== 'questions' || Date.now() < questionScrollUntil) return;
    questionScrollFrame = requestAnimationFrame(() => {
        questionScrollFrame = 0;
        if (stage.value !== 'questions' || Date.now() < questionScrollUntil) return;
        const anchor = (document.querySelector('[data-focus-room-header]')?.getBoundingClientRect().bottom ?? 0) + 32;
        let index = 0;
        for (let i = 0; i <= lastQuestion.value; i++) {
            const card = document.getElementById('focus-question-' + activeRoom.value + '-' + i);
            if (card && card.getBoundingClientRect().top <= anchor) index = i;
        }
        activeQuestion.value = index;
    });
}
function focusQuestion(room, question) {
    activeQuestion.value = question;
    questionScrollUntil = Date.now() + 1000;
    void nextTick(() => {
        if (stage.value !== 'questions' || activeRoom.value !== room) return;
        const card = document.getElementById('focus-question-' + room + '-' + question);
        if (!card) return;
        const header = document.querySelector('[data-focus-room-header]');
        const scroll = document.querySelector('[data-focus-scroll]');
        const headerOffset = header ? (parseFloat(getComputedStyle(header).top) || 0) + header.getBoundingClientRect().height : 0;
        const target = Math.max(0, (scroll?.scrollTop ?? window.scrollY) + card.getBoundingClientRect().top - (scroll?.getBoundingClientRect().top ?? 0) - headerOffset - 12);
        const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
        if (scroll) scroll.scrollTo({ top: target, behavior });
        else window.scrollTo({ top: target, behavior });
    });
}
function selectQuestion(index) {
    activeQuestion.value = index;
    questionScrollUntil = Date.now() + 350;
}
const setupAttempted = ref(false);
const setupSwitching = ref(false);
async function selectSetupPerson(id) {
    if (setupSwitching.value) return;
    if (id !== '__test__') { await choosePerson(id); return; }
    setupSwitching.value = true;
    try { await choosePerson(id); }
    finally { setupSwitching.value = false; }
}
const setupProblems = computed(() => {
    const errors = {};
    if (!setup.value.cleaner_id || !peopleOptions.value.some(person => String(person.id) === String(setup.value.cleaner_id))) errors.cleaner = 'Выберите сотрудника';
    if (!setup.value.apartment_id || !apartments.value.some(apartment => String(apartment.id) === String(setup.value.apartment_id))) errors.apartment = 'Выберите квартиру';
    if (!setup.value.cleaning_date) errors.cleaning = 'Укажите дату уборки';
    if (!setup.value.inspection_date) errors.inspection = 'Укажите дату проверки';
    else if (setup.value.cleaning_date && setup.value.inspection_date < setup.value.cleaning_date) errors.inspection = 'Дата проверки не может быть раньше уборки';
    return errors;
});
function startQuestions() {
    if (!canEdit.value || setupSwitching.value) return;
    setupAttempted.value = true;
    if (Object.keys(setupProblems.value).length) {
        void nextTick(() => {
            const field = document.querySelector('.focus-control--setup [data-focus-setup-error]');
            field?.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
        });
        return;
    }
    if (!rooms.value.length) {
        syncError.value = 'В шаблоне контроля нет комнат. Обратитесь к администратору.';
        return;
    }
    setupAttempted.value = false;
    goRoom(0);
}

function returnToSetup() {
    if (submitting.value || resetting.value || setupSwitching.value || !['questions', 'review'].includes(stage.value)) return;
    stage.value = 'setup';
    void nextTick(() => scrollFocusTop());
}

function goRoom(index) {
    if (index >= 0 && index < rooms.value.length) {
        activeRoom.value = index;
        activeQuestion.value = 0;
        questionScrollUntil = Date.now() + 500;
        blockedQuestion.value = null;
        highlightedReviewQuestion.value = null;
        stage.value = 'questions';
        scrollFocusTop();
    }
}

function nextQuestion() {
    const target = nextQuestionTarget.value;
    if (!target) { openReview(); return; }
    if (target.room !== activeRoom.value) {
        goRoom(target.room);
        focusQuestion(target.room, target.question);
        return;
    }
    blockedQuestion.value = target.question;
    focusQuestion(target.room, target.question);
}

function openReview() {
    const missing = firstMissing();
    if (missing) {
        goRoom(missing.roomIndex);
        blockedQuestion.value = missing.questionIndex;
        focusQuestion(missing.roomIndex, missing.questionIndex);
        return;
    }
    stage.value = 'review';
    submitError.value = '';
    scrollFocusTop();
}


async function refreshMediaReview() {
    const url = finalResult.value?.media_status_url || props.reviewStatusUrl;
    if (!url) return;
    try {
        const latest = await fetchJson(url);
        finalResult.value = { ...finalResult.value, ...latest };
        submitError.value = '';
    } catch (error) {
        submitError.value = focusErrorMessage(error, 'Не удалось обновить статус материалов.');
    }
}

async function registerRemainingEvidence() {
    // All selected files need a server reservation before sign-off. Without
    // it, a closed WebView would forget the evidence was ever selected.
    const waiting = uploads.value.filter(item => item.status !== 'cancelled');
    for (const item of waiting) {
        if (!item.file || allowedFocusFile(item.file)) {
            throw new Error('Некоторые файлы нельзя зарегистрировать. Уберите неподдерживаемые вложения перед завершением.');
        }
    }
    // Do not create hundreds of simultaneous requests against shared PHP
    // hosting. Each successful registration is idempotent on retry.
    const missing = waiting.filter(item => !item.info);
    for (let start = 0; start < missing.length; start += 4) {
        await Promise.all(missing.slice(start, start + 4).map(async item => {
            item.info = await focusMediaRequest(props.mediaStartUrl, 'POST', {
                upload_id: item.id,
                control_id: control.value.id,
                draft_id: run.value.draft_id,
                run_id: run.value.id,
                schema_version: control.value.schema_version,
                room_index: item.room,
                question_index: item.question,
                original_name: item.file.name,
                mime: focusFileMime(item.file),
                size: item.file.size,
                test_mode: testMode.value,
            }, csrf);
        }));
    }
}

async function attachReadyEvidence(record) {
    if (!finalResult.value || record.status !== 'ready') return;
    submitError.value = '';
    try {
        const current = await focusMediaRequest(record.status_url, 'GET', undefined, csrf);
        await focusMediaRequest(current.urls.attach, 'POST', {
            draft_id: record.draft_id, expected_revision: 0,
        }, csrf);
        await refreshMediaReview();
    } catch (error) {
        submitError.value = focusErrorMessage(error, 'Файл пока не удалось прикрепить.');
    }
}

function enqueueDeferredFile(file, record) {
    if (!file || !finalResult.value || record.status !== 'pending') return false;
    if (file.name !== record.original_name || file.size !== record.size || focusFileMime(file) !== record.mime) {
        return false;
    }
    const existing = uploads.value.find(item => item.id === record.upload_id);
    if (existing && ['queued', 'uploading', 'attaching'].includes(existing.status)) {
        return false;
    }
    if (existing) {
        Object.assign(existing, { file, record, status: 'queued', error: '', progress: 0 });
    } else {
        uploads.value.push({
            id: record.upload_id,
            file, room: record.room_index, question: record.question_index,
            record, status: 'queued', progress: 0, error: '', controller: null, info: null,
        });
    }
    return true;
}

function resumeDeferredFile(event, record) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (enqueueDeferredFile(file, record)) {
        submitError.value = '';
        pumpTransfers();
    } else {
        submitError.value = 'Выберите исходный файл с тем же названием, размером и форматом.';
    }
}

function resumeDeferredFiles(event) {
    const files = Array.from(event.target.files ?? []);
    event.target.value = '';
    const pending = (finalResult.value?.media?.uploads ?? [])
        .filter(upload => upload.status === 'pending');
    let accepted = 0;
    for (const file of files) {
        const record = pending.find(upload =>
            upload.original_name === file.name && upload.size === file.size
            && upload.mime === focusFileMime(file)
            && !uploads.value.some(item => item.id === upload.upload_id
                && ['queued', 'uploading', 'attaching'].includes(item.status)));
        if (record && enqueueDeferredFile(file, record)) accepted++;
    }
    if (accepted > 0) pumpTransfers();
    submitError.value = files.length > accepted
        ? 'Не все выбранные файлы совпали с ожидаемыми. Проверьте названия, размер и формат материалов.'
        : '';
}


const recommendationsDeferred = ref(false);
const draftRecommendationMedia = ref([]);
const recommendationMediaBusy = ref(false);
const recommendationMediaPartial = ref(false);
const recommendationMediaError = ref('');
const recommendationMediaProgress = ref(null);
const recommendationMediaLoaded = ref(false);
function recommendationMediaBase(id=run.value?.draft_id) {
    if (!id) return '';
    const url = new URL(props.draftUrl,location.href);
    url.pathname=url.pathname.replace(/\/draft\/?$/,'/drafts/'+encodeURIComponent(String(id))+'/recommendation-media');
    url.search='';url.hash='';
    return url.href;
}
async function loadDraftRecommendationMedia(){
    const id=run.value?.draft_id;
    if(testMode.value||!id||recommendationMediaBusy.value)return;
    recommendationMediaBusy.value=true;recommendationMediaLoaded.value=false;
    recommendationMediaError.value='';
    try{
        const data=await fetchJson(recommendationMediaBase(id));
        if(run.value?.draft_id!==id)return;
        draftRecommendationMedia.value=data.media??[];
        recommendationMediaPartial.value=!!data.partial;
        recommendationMediaLoaded.value=true;
    }catch(error){recommendationMediaError.value=focusErrorMessage(error,'Не удалось загрузить материалы рекомендаций.');}
    finally{recommendationMediaBusy.value=false;}
}
watch([stage,()=>run.value?.draft_id],([current,id],[previous,oldId])=>{
    if(id!==oldId){
        draftRecommendationMedia.value=[];recommendationMediaPartial.value=false;recommendationMediaLoaded.value=false;
        recommendationMediaError.value='';
    }
    if(current==='review'&&!testMode.value&&!recommendationMediaBusy.value)void loadDraftRecommendationMedia();
});
async function uploadDraftRecommendationMedia(event){
    const files=Array.from(event.target.files||[]);event.target.value='';
    if(!files.length||testMode.value||recommendationMediaBusy.value||submitting.value||!canEdit.value)return;
    recommendationMediaBusy.value=true;recommendationMediaError.value='';
    try{
        if(!await ensureSynced()||!run.value?.draft_id)throw new Error('Сначала сохраните контроль.');
        const id=run.value.draft_id;
        const base=recommendationMediaBase(id);
        const existing=await fetchJson(base);
        draftRecommendationMedia.value=existing.media??[];
        recommendationMediaPartial.value=!!existing.partial;
        recommendationMediaLoaded.value=true;
        for(const file of files){
            if(!file.size||file.size>256*1024*1024)throw new Error('Размер файла должен быть от 1 байта до 256 МБ.');
            if(draftRecommendationMedia.value.length>=10)throw new Error('Не более 10 материалов на контроль.');
            const upload=newUploadId(), size=512*1024;
            recommendationMediaProgress.value=0;
            recommendationMediaPartial.value=true;
            let data;
            for(let offset=0,index=0;offset<file.size;offset+=size,index++){
                const end=Math.min(offset+size,file.size);
                data=await fetchJson(base+'/chunks/'+upload+'/'+index,{
                    method:'PUT',
                    headers:{Accept:'application/json','Content-Type':'application/octet-stream',
                        'X-Upload-Size':String(file.size),'X-Upload-Name':encodeURIComponent(file.name)},
                    body:file.slice(offset,end),
                });
                recommendationMediaProgress.value=Math.round(end/file.size*100);
            }
            if(!data?.complete)throw new Error('Сервер не подтвердил загрузку.');
            draftRecommendationMedia.value=data.media??[];
            recommendationMediaPartial.value=false;
        }
    }catch(error){recommendationMediaError.value=focusErrorMessage(error,'Не удалось загрузить материал. Выберите его повторно.');}
    finally{recommendationMediaBusy.value=false;recommendationMediaProgress.value=null;}
}
async function removeDraftRecommendationMedia(item){
    if(recommendationMediaBusy.value||submitting.value)return;
    recommendationMediaBusy.value=true;
    try{
        const data=await fetchJson(item.delete_url,{method:'DELETE'});
        draftRecommendationMedia.value=data.media??[];
        recommendationMediaError.value='';
    }catch(error){recommendationMediaError.value=focusErrorMessage(error,'Не удалось удалить материал.');}
    finally{recommendationMediaBusy.value=false;}
}
async function discardPartialRecommendationMedia(){
    if(recommendationMediaBusy.value||submitting.value)return;
    recommendationMediaBusy.value=true;
    try{
        await fetchJson(recommendationMediaBase()+'/partial',{method:'DELETE'});
        recommendationMediaPartial.value=false;recommendationMediaError.value='';
    }catch(error){recommendationMediaError.value=focusErrorMessage(error,'Не удалось отменить загрузку.');}
    finally{recommendationMediaBusy.value=false;}
}

async function submitControl() {
    if (submitting.value || stage.value !== 'review' || !canEdit.value || recommendationMediaBusy.value || recommendationMediaPartial.value) return;
    const missing = firstMissing();
    if (missing) {
        goRoom(missing.roomIndex);
        blockedQuestion.value = missing.questionIndex;
        focusQuestion(missing.roomIndex, missing.questionIndex);
        return;
    }
    submitting.value = true;
    submitError.value = '';
    try {
         if (!canSubmitMedia.value) {
            throw new Error('Дождитесь завершения загрузки вложений.');
        }
        if (!(await ensureSynced())) {
            throw new Error(syncError.value || 'Сначала сохраните ответы.');
        }
        if (!run.value?.draft_id) {
            throw new Error('Черновик ещё не сохранён.');
        }
        await attachQueue;
        if (!canSubmitMedia.value) {
            throw new Error('Не все фото и видео подтверждены сервером.');
        }
        if (!(await ensureSynced())) {
            throw new Error(syncError.value || 'Не удалось синхронизировать ответы.');
        }
        const result = await fetchJson(props.submitUrl, {
            method: 'POST',
            body: JSON.stringify({
                control_id: control.value.id,
                run_id: run.value.id,
                schema_version: control.value.schema_version,
                draft_id: run.value.draft_id,
                expected_revision: run.value.revision,
                test_mode: testMode.value,
                recommendations_deferred: !testMode.value && recommendationsDeferred.value,
            }),
        });
        if (!result.submitted || (!testMode.value && !result.result_url)
            || (testMode.value && !result.test_mode)) {
            throw new Error('Сервер не подтвердил завершение проверки.');
        }
        finalResult.value = result;
        try { clearWorkPosition(window.localStorage, recoveryKey, run.value.id); } catch (_) {}
        stage.value = testMode.value ? 'done' : 'redirecting';
        state.value = 'synced';
        if (recoveryKey) void queueLocalWrite({ type: 'delete', scope: recoveryKey });
        // All actual controls open the canonical result. Its evidence section
        // links to the recovery screen if any files require attention.
        if (!testMode.value && result.result_url) {
            window.location.replace(result.result_url);
        }
    } catch (error) {
        if (error.status === 429 || serverWaiting.value) {
            submitError.value = '';
            if (error.status === 429) {
                clearServerWait();
                serverWaiting.value = true;
                retrySaveLater(Math.max(1000, error.retryDelay ?? 60_000));
            }
        } else {
            submitError.value = focusErrorMessage(error, 'Не удалось завершить контроль. Повторите отправку.');
            const field = Object.keys(error.fields ?? {}).find(key => /^answers\.\d+\.\d+$/.test(key));
            if (field && error.status === 422) {
                const [, room, question] = field.split('.').map(Number);
                if (rooms.value[room]?.items?.[question]) {
                    goRoom(room);
                    highlightedReviewQuestion.value = question;
                    syncError.value = submitError.value;
                    await nextTick();
                    document.getElementById('focus-question-' + room + '-' + question)?.scrollIntoView({ block: 'center' });
                }
            }
        }
        if (error.status === 409 && error.code !== 'submission_in_progress') {
            state.value = 'conflict';
        }
    } finally {
        submitting.value = false;
    }
    if (stage.value === 'done' && testMode.value && finalResult.value?.submitted) {
        await startNewSandboxTest();
        scrollFocusTop();
    }
}

function requestControlReset() {
    if (resetting.value || submitting.value) return;
    resetDialog.value = true;
    void nextTick(() => resetCancel.value?.focus({ preventScroll: true }));
}

async function resetControl() {
    resetDialog.value = false;
    if (!props.resetUrl || !run.value || testMode.value || stage.value === 'done' || resetting.value) return;
    if (submitting.value) return;
    if (!connectionOnline.value) {
        syncError.value = 'Для сброса нужно подключение к интернету. Черновик пока сохранён.';
        return;
    }
    let resetIdentity = run.value.schema_conflict ? run.value.reset_identity : {
        run_id: run.value.id,
        draft_id: run.value.draft_id,
        expected_revision: run.value.revision,
    };
    if (!resetIdentity) {
        syncError.value = 'Обновите страницу, чтобы получить данные старого черновика.';
        return;
    }
    resetting.value = true;
    clearTimeout(timer);
    timer = null;
    const oldRun = run.value.id;
    const oldScope = recoveryKey;
    const oldControl = control.value.id;
    const oldRecoveryRun = recoveryRecord.value?.run_id;
    let resetConfirmed = false;
    try {
        // Allow an already-issued save/attach to settle. No new writes are
        // permitted while resetting is true. Failed uploads are not a lock.
        if (inFlight) await inFlight;
        await attachQueue;
        if (run.value?.id !== oldRun || control.value?.id !== oldControl) {
            throw new Error('Контроль изменился. Откройте его заново.');
        }
        if (!run.value.schema_conflict) {
            resetIdentity = {
                run_id: oldRun, draft_id: run.value.draft_id,
                expected_revision: run.value.revision,
            };
        }
        const resetOnServer = identity => fetchJson(props.resetUrl, {
            method: 'POST',
            body: JSON.stringify({ control_id: oldControl, ...identity }),
        });
        let result;
        try {
            result = await resetOnServer(resetIdentity);
        } catch (error) {
            if (error.status !== 409) throw error;
            // A lost save acknowledgement may have advanced the revision.
            // Never reset a different run opened by another device.
            const fresh = await fetchJson(props.bootstrapUrl);
            const current = fresh.run?.schema_conflict ? fresh.run.reset_identity : {
                run_id: fresh.run?.id, draft_id: fresh.run?.draft_id,
                expected_revision: fresh.run?.revision,
            };
            if (Number(fresh.control?.id) !== Number(oldControl) || !current
                || !current.draft_id || current.run_id !== resetIdentity.run_id
                || (resetIdentity.draft_id != null && Number(current.draft_id) !== Number(resetIdentity.draft_id))) {
                throw error;
            }
            result = await resetOnServer(current);
        }
        if (!result?.reset) throw new Error('Сервер не подтвердил сброс.');
        resetConfirmed = true;
        // The server tombstone now prevents old uploads from attaching to
        // this or any later control. Only now discard the local queue.
        const items = [...uploads.value];
        const ids = new Set([...items.map(item => item.id), ...interruptedUploads.value.map(item => item.upload_id)]);
        for (const item of items) {
            clearTimeout(item.retryTimer);
            item.controller?.abort();
            item.status = 'cancelled';
        }
        await Promise.allSettled([...ids].map(async id => {
            await cancelBackgroundMedia(id);
            await discardCancelledBackgroundMedia(id);
        }));
        await Promise.allSettled(items.map(item => item.cachePromise).filter(Boolean));
        if (oldScope) {
            await queueLocalWrite({ type: 'delete', scope: oldScope }).catch(() => {});
            try {
                for (const photo of await readCachedFocusPhotos(oldScope)) {
                    if (photo.run_id === oldRun || photo.run_id === oldRecoveryRun) {
                        await forgetCachedFocusPhoto(oldScope, photo.upload_id).catch(() => {});
                    }
                }
            } catch (_) {}
        }
        try { clearWorkPosition(window.localStorage, oldScope, oldRun); } catch (_) {}
        clearTimeout(timer);
        cleanupPreviews();
        uploads.value = [];
        interruptedUploads.value = [];
        state.value = 'synced';
        syncError.value = '';
        // Reload after server confirmation rather than allowing old async
        // callbacks to mutate a freshly initialized run in the same Vue tree.
        window.location.reload();
    } catch (error) {
        syncError.value = focusErrorMessage(error, 'Не удалось сбросить контроль.');
    } finally {
        if (!resetConfirmed) {
            resetting.value = false;
            pumpTransfers();
        }
    }
}

async function openClassic() {
    if (submitting.value || stage.value === 'done') return;
    if (testMode.value) {
        exitTestMode();
        return;
    }
    if (recoveryMode.value) {
        syncError.value = 'Сначала выберите, какую версию черновика оставить.';
        return;
    }
    if (busyUploads.value) {
        syncError.value = 'Дождитесь завершения загрузки файлов или отмените их.';
        return;
    }
    if (!run.value || state.value === 'conflict') {
        window.location.assign(props.classicUrl);
        return;
    }
    const ok = await ensureSynced();
    if (ok) window.location.assign(props.classicUrl);
}


function pendingAt(room, question) {
    return uploads.value.filter(item => item.room === room && item.question === question
        && ['queued', 'uploading', 'attaching', 'error'].includes(item.status));
}
function mediaCountAt(room, question) {
    // The server may confirm an upload before the asynchronous client queue
    // removes its temporary tile. Count unique file IDs, never both states.
    const ids = new Set();
    for (const file of media.value[room]?.[question] ?? []) {
        ids.add(file.upload_id || 'attached:' + file.index);
    }
    for (const item of pendingAt(room, question)) ids.add(item.id);
    for (const item of interruptedUploads.value) {
        if (item.room_index === room && item.question_index === question) ids.add(item.upload_id);
    }
    return ids.size;
}

async function addFiles(event, room, question, confirmed = false) {
    const selected = Array.from(event.target.files ?? []);
    event.target.value = '';
    pickerFor.value = null;
    if (confirmed) {
        await queueSelectedFiles(selected, room, question);
        return;
    }
    if (selected.length === 1) {
        const mime = focusFileMime(selected[0]);
        if (mime.startsWith('image/') || mime.startsWith('video/')) {
            beginCapture(selected[0], room, question, mime.startsWith('image/') ? 'image' : 'video');
            return;
        }
    }
    if (selected.length > 1) {
        beginBatchPreview(selected, room, question);
        return;
    }
    await queueSelectedFiles(selected, room, question);
}

async function queueSelectedFiles(selected, room, question, options = {}) {
    if (!canEdit.value) return false;
    mediaError.value = '';
    // New files must not depend on WorkManager scheduling or a second copy.
    // IndexedDB is the emergency backup for the ordinary resumable transfer.
    if (!selected.length) return false;
    // Persist the first local run ID before its files. Otherwise a reload
    // before the initial server reservation generates a different run ID.
    let firstRunSaved = Promise.resolve();
    if (!run.value?.draft_id) {
        if (changeSerial === acknowledgedSerial) touch();
        firstRunSaved = Promise.resolve(saveLocalSnapshot()).catch(() => {
            if (!run.value?.draft_id) throw new Error('Не удалось сохранить локальный черновик.');
        });
        firstRunSaved.catch(() => {});
    }
    let accepted = 0;
    let reserved = mediaCountAt(room, question);
    for (const original of selected) {
        const mime = focusFileMime(original);
        const file = original.type === mime ? original : new File([original], original.name, { type: mime });
        const error = allowedFocusFile(file);
        if (error) {
            mediaError.value = error;
            continue;
        }
        if (reserved >= 12) {
            mediaError.value = 'На один вопрос можно добавить не больше 12 вложений.';
            break;
        }
        const id = newUploadId();
        // Show the thumbnail immediately. IndexedDB can take hundreds of
        // milliseconds for a multi-megabyte file; don't block the entire
        // gallery while the browser writes an emergency on-device backup.
        uploads.value.push({
            id, file, room, question, status: 'queued',
            progress: 0, error: '', retryHint: '', controller: null, info: null,
            replaceUploadId: options.replaceUploadId || null,
            preview_url: URL.createObjectURL(file), cached: false, cachePending: false,
            nativeStaging: false, nativeStaged: false,
        });
        const queued = uploads.value[uploads.value.length - 1];
        if (canCacheFocusMedia(file)) {
            queued.cachePending = true;
            const scope = recoveryKey, runId = run.value.id;
            queued.cachePromise = firstRunSaved.then(() => cacheFocusPhoto({
                scope, uploadId: id, runId, file, room, question,
            })).then(() => {
                queued.cached = true;
            }).catch(() => {
                cacheWarning.value = 'Не удалось сохранить локальную копию. Дождитесь подтверждения загрузки на сервере, прежде чем закрывать контроль.';
            }).finally(() => {
                queued.cachePending = false;
            });
        } else if (mime.startsWith('video/')) {
            cacheWarning.value = 'Локальная копия недоступна. Дождитесь подтверждения загрузки на сервере.';
        }
        reserved++;
        accepted++;
    }
    pumpTransfers();
    return accepted > 0;
}

function pumpTransfers() {
    if (serverWaiting.value || resetting.value) return;
    if (Date.now() < mediaCooldownUntil) {
        clearTimeout(mediaCooldownTimer);
        mediaCooldownTimer = setTimeout(pumpTransfers, mediaCooldownUntil - Date.now());
        return;
    }
    if (!connectionOnline.value) {
        if (outstandingMedia.value > 0) scheduleReachabilityCheck();
        return;
    }
    while (activeTransfers < 1 && (canEdit.value || stage.value === 'done')) {
        const next = uploads.value.find(item => item.status === 'queued' && !item.cancelling && !item.nativeStaging);
        if (!next) break;
        next.status = 'uploading';
        activeTransfers++;
        void sendOne(next).finally(() => {
            activeTransfers--;
            pumpTransfers();
            if (!activeTransfers && stage.value !== 'done') void autoAttachReadyDraftFiles();
        });
    }
}

async function sendOne(item) {
    const controller = new AbortController();
    item.controller = controller;
    item.error = '';
    item.retryHint = '';
    try {
        // A WebView that closes mid-upload must be able to resume this file.
        // Let emergency on-device caching finish before network transfer.
        // Normal upload can proceed in parallel with backup. A slow or full
        // IndexedDB must not prevent the original from reaching the server.
        if (controller.signal.aborted) return;
        // Before completion, the draft must be saved. Afterwards, transfers
        // resume against their original registered upload ID and result.
        if (!finalResult.value) {
            if (!run.value?.draft_id) {
                if (!inFlight && changeSerial === acknowledgedSerial) touch();
                if (!(await ensureSynced()) || !run.value?.draft_id) {
                    throw new Error(syncError.value || 'Не удалось создать черновик. Файл остаётся в очереди для повтора.');
                }
            }
            // Transfer bytes independently; synchronize only before attachment.
        }
        const context = item.record
            ? {
                control_id: item.record.control_id,
                draft_id: item.record.draft_id,
                run_id: item.record.run_id,
                schema_version: item.record.schema_version,
                test_mode: testMode.value,
            }
            : {
                control_id: control.value.id,
                draft_id: run.value.draft_id,
                run_id: run.value.id,
                schema_version: control.value.schema_version,
                test_mode: testMode.value,
            };

        const result = await transferFocusFile({
            startUrl: props.mediaStartUrl,
            file: item.file,
            uploadId: item.id,
            draft: context,
            room: item.room,
            question: item.question,
            csrf,
            signal: controller.signal,
            nativeStaged: item.nativeStaged === true,
            useNativeTransport: item.nativeStaged === true,
            onProgress: progress => {
                item.progress = progress;
                item.retryHint = '';
            },
            onInit: info => { item.info = info; },
            onRetry: notice => {
                item.retryHint = notice.label + ': восстанавливаем соединение (' + notice.attempt + '/2)';
            },
        });
        if (controller.signal.aborted) return;
        item.status = 'attaching';

        const task = attachQueue.catch(() => {}).then(async () => {
            if (resetting.value || controller.signal.aborted) throw new Error('Прикрепление приостановлено до окончания сброса.');
            if (!finalResult.value && !(await ensureSynced())) {
                throw new Error(syncError.value || 'Не удалось прикрепить файл. Повторите загрузку.');
            }
            attachInFlight = true;
            try {
                const attached = await focusMediaRequest(result.urls.attach, 'POST', {
                    draft_id: context.draft_id,
                    expected_revision: finalResult.value ? 0 : run.value.revision,
                }, csrf, controller.signal);
                if (finalResult.value) {
                    await refreshMediaReview();
                } else {
                    run.value = { ...run.value, ...attached.run };
                    if (changeSerial !== acknowledgedSerial) saveLocalSnapshot();
                    const arr = media.value[item.room] ?? (media.value[item.room] = []);
                    const files = arr[item.question] ?? (arr[item.question] = []);
                    if (!files.some(file => file.upload_id === attached.media_item.upload_id)) {
                        files.push(attached.media_item);
                    }
                    if (item.replaceUploadId) {
                        // Preserve the original evidence until the replacement
                        // was fully received and attached. Only then remove
                        // it using the same server revision lock.
                        const previous = files.find(file => file.upload_id === item.replaceUploadId);
                        if (previous) {
                            try {
                                const removed = await focusMediaRequest(
                                    props.mediaStartUrl + '/' + encodeURIComponent(previous.upload_id) + '/attached',
                                    'DELETE', { expected_revision: run.value.revision }, csrf, controller.signal);
                                run.value = { ...run.value, ...removed.run };
                                media.value[item.room][item.question] = files.filter(file => file.upload_id !== previous.upload_id);
                            } catch (replaceError) {
                                // Never discard either file when the final
                                // delete acknowledgement is lost.
                                mediaError.value = 'Новый файл сохранён, но старый не удалён. Удалите его вручную: '
                                    + (replaceError.message || 'сервер не подтвердил замену');
                            }
                        }
                    }
                }
            } finally {
                attachInFlight = false;
                if (!finalResult.value && changeSerial !== acknowledgedSerial) queueSave(0);
            }
        });
        attachQueue = task.catch(() => {});
        await task;
        interruptedUploads.value = interruptedUploads.value.filter(other => other.upload_id !== item.id);
        void backgroundMediaPlugin()?.resume({ uploadId: item.id, csrf: csrf.value }).catch(() => {});
        if (recoveryKey) {
            const scope = recoveryKey;
            // Wait for any in-flight local write before cleanup, without
            // keeping an upload slot busy after confirmed attachment.
            void Promise.resolve(item.cachePromise).then(() => forgetCachedFocusPhoto(scope, item.id)).catch(() => {});
        }
        if (item.preview_url) URL.revokeObjectURL(item.preview_url);
        dockTransferProgress.complete(item);
        uploads.value = uploads.value.filter(other => other.id !== item.id);
    } catch (error) {
        if (controller.signal.aborted) {
            // Cancellation may still be awaiting its own server confirmation.
            if (item.status !== 'error') item.status = 'cancelled';
            return;
        }
        item.status = 'error';
        item.retryable = isTransientFocusUploadError(error);
        item.error = focusErrorMessage(error, 'Не удалось загрузить файл.');
        if (item.retryable) {
            const cooldown = error.status === 429 ? Math.max(1000, error.retryDelay ?? 60_000) : 5000;
            item.retryDelay = cooldown;
            mediaCooldownUntil = Math.max(mediaCooldownUntil, Date.now() + cooldown);
            // Console metadata identifies the failing operation without
            // personal data, filenames, paths, tokens or payloads.
            console.warn('Focus media transport', { stage: error.uploadStage ?? 'draft or attachment', status: error.status ?? null, type: error.name });
        }
        schedulePhotoRetry(item);
        if (error.status === 409 && item.progress === 100) {
            syncError.value = 'Не удалось прикрепить файл из-за изменения черновика. Проверьте ответы перед повтором.';
        }
    }
}

function clearPhotoRetry(id) {
    clearTimeout(photoRetryTimers.get(id));
    photoRetryTimers.delete(id);
}

function schedulePhotoRetry(item) {
    const backoff = photoRetryDelays[item.autoRetries ?? 0];
    const delay = Math.max(backoff ?? 0, item.retryDelay ?? 0);
    item.retryHint = '';
    if (backoff === undefined || !item.file
        || item.status !== 'error' || !item.retryable || item.cancelling
        || photoRetryTimers.has(item.id)
        || !canRetryFocusFile(item, canEdit.value, finalResult.value?.response_id)) return;
    item.retryHint = connectionOnline.value ? 'Повторим загрузку автоматически' : 'Продолжим, когда вернётся связь';
    if (!connectionOnline.value) return;

    photoRetryTimers.set(item.id, setTimeout(() => {
        photoRetryTimers.delete(item.id);
        if (!uploads.value.some(current => current.id === item.id)
            || item.status !== 'error' || !item.retryable || item.cancelling) return;
        if (!connectionOnline.value) { schedulePhotoRetry(item); return; }
        item.autoRetries = (item.autoRetries ?? 0) + 1;
        retryFile(item, true);
    }, delay));
}

async function finishUploadedItem(item) {
    clearPhotoRetry(item.id);
    interruptedUploads.value = interruptedUploads.value.filter(other => other.upload_id !== item.id);
    if (item.cached && recoveryKey) {
        try { await forgetCachedFocusPhoto(recoveryKey, item.id); } catch (_) { /* Bootstrap will clear the confirmed copy. */ }
    }
    if (item.preview_url) URL.revokeObjectURL(item.preview_url);
    uploads.value = uploads.value.filter(other => other.id !== item.id);
}

function retryFile(item, automatic = false) {
    if (!item || item.cancelling) return;
    clearPhotoRetry(item.id);
    if (!automatic) item.autoRetries = 0;
    if (pendingMediaReplay?.uploadId === item.id) {
        void flush().then(ok => {
            if (!ok) schedulePhotoRetry(item);
            pumpTransfers();
        });
        return;
    }
    if (!canRetryFocusFile(item, canEdit.value, finalResult.value?.response_id)) return;
    clearTimeout(item.retryTimer);
    item.status = 'queued';
    item.error = '';
    item.retryHint = '';
    item.retryable = false;
    item.retryDelay = 0;
    pumpTransfers();
}

async function cancelFile(item) {
    if (!['queued', 'uploading', 'error'].includes(item.status)) return;

    // If attach succeeded but its response was lost, deleting from the
    // client must not falsely claim that the evidence was removed.
    if (item.status === 'error' && item.info?.urls?.status) {
        try {
            const current = await focusMediaRequest(item.info.urls.status, 'GET', undefined, csrf);
            if (current.status === 'attached') {
                item.error = 'Файл уже прикреплён на сервере. Нажмите «Повторить», чтобы восстановить подтверждение.';
                return;
            }
        } catch (ignored) {
            // A pending session is still eligible for server-side pruning.
        }
    }
    clearTimeout(item.retryTimer);
    item.controller?.abort();
    item.status = 'cancelled';
    try {
        if (item.nativeStaged || item.record?.native_local || item.record?.native_complete) await cancelBackgroundMedia(item.id);
    } catch (error) {
        item.status = 'error';
        item.error = 'Не удалось остановить фоновую отправку. Повторите отмену.';
        return;
    }
    if (!testMode.value || !item.file?.local) {
        try {
            // An abort can race a POST /media/start. If the client has not
            // received its reservation response, replay the same start ID
            // before cancel. This makes cancellation server-confirmed rather
            // than leaving a ghost pending upload blocking final submission.
            if (!item.info) {
                const context = item.record || {
                    control_id: control.value.id, draft_id: run.value.draft_id,
                    run_id: run.value.id, schema_version: control.value.schema_version,
                };
                item.info = await focusMediaRequest(props.mediaStartUrl, 'POST', {
                    upload_id: item.id, test_mode: testMode.value,
                    control_id: context.control_id, draft_id: context.draft_id,
                    run_id: context.run_id, schema_version: context.schema_version,
                    room_index: item.room, question_index: item.question,
                    original_name: item.file.name, mime: focusFileMime(item.file),
                    size: item.file.size,
                }, csrf);
            }
            if (item.info.status === 'attached') {
                throw new Error('Фото уже сохранено в черновике. Удалите его из галереи.');
            }
            await focusMediaRequest(item.info.urls.cancel, 'DELETE', undefined, csrf);
        } catch (error) {
            item.status = 'error';
            item.error = focusErrorMessage(error, 'Не удалось отменить файл на сервере. Повторите отмену после восстановления связи.');
            return;
        }
    }
    if (item.nativeStaged || item.record?.native_local || item.record?.native_complete) await discardCancelledBackgroundMedia(item.id).catch(() => {});
    interruptedUploads.value = interruptedUploads.value.filter(record => record.upload_id !== item.id);
    // Cancellation may happen while IndexedDB is still writing a backup.
    // Waiting avoids leaving a stale video/photo blob after server cancellation.
    if (item.cachePromise) await item.cachePromise;
    if (recoveryKey && item.cached) {
        void forgetCachedFocusPhoto(recoveryKey, item.id).catch(() => {});
    }
    if (item.preview_url) URL.revokeObjectURL(item.preview_url);
    uploads.value = uploads.value.filter(other => other.id !== item.id);
}

function dismissFile(item) {
    if (['queued', 'uploading', 'attaching'].includes(item.status)) return;
    if (item.preview_url) URL.revokeObjectURL(item.preview_url);
    uploads.value = uploads.value.filter(other => other.id !== item.id);
}
function cleanupPreviews() {
    uploads.value.forEach(item => { clearTimeout(item.retryTimer); if (item.preview_url) URL.revokeObjectURL(item.preview_url); });
    media.value.flat().flat().forEach(file => {
        if (file.local && file.url) URL.revokeObjectURL(file.url);
    });
}
function removeTestMedia(room, question, file) {
    if (!testMode.value) return;
    if (file.local && file.url) URL.revokeObjectURL(file.url);
    media.value[room][question] = media.value[room][question].filter(item => item !== file);
}
async function removeSavedMedia(room, question, file) {
    if (!canEdit.value || !file) return;
    if (testMode.value && file.local) {
        removeTestMedia(room, question, file);
        return;
    }
    if (!file.upload_id || busyUploads.value || attachInFlight) return;
    if (!window.confirm('Удалить это фото из черновика?')) return;
    mediaError.value = '';
    try {
        if (!(await ensureSynced())) throw new Error(syncError.value || 'Черновик не сохранён.');
        const data = await focusMediaRequest(props.mediaStartUrl + '/' + encodeURIComponent(file.upload_id) + '/attached',
            'DELETE', { expected_revision: run.value.revision }, csrf);
        run.value = { ...run.value, ...data.run };
        media.value[room][question] = media.value[room][question].filter(item => item !== file);
        if (recoveryKey) void forgetCachedFocusPhoto(recoveryKey, file.upload_id).catch(() => {});
    } catch (error) {
        mediaError.value = focusErrorMessage(error, 'Не удалось удалить фото. Повторите попытку.');
    }
}

function visibleMediaAt(room, question) {
    const savedIds = new Set((media.value[room]?.[question] ?? [])
        .map(file => file.upload_id).filter(Boolean));
    const saved = (media.value[room]?.[question] ?? []).map(file => ({
        kind: 'saved', key: file.upload_id || 'stored-' + file.index,
        source: file, url: mediaPreview(file), name: file.name,
        status: 'saved', mime: file.mime, progress: 100,
    }));
    const active = uploads.value.filter(item => item.room === room && item.question === question
        && item.status !== 'cancelled' && !savedIds.has(item.id)).map(item => ({
            kind: 'upload', key: item.id, source: item, url: mediaPreview(item),
            name: item.file?.name, status: item.status,
            mime: focusFileMime(item.file), progress: item.progress || 0,
        }));
    const interrupted = interruptedUploads.value.filter(item =>
        item.room_index === room && item.question_index === question
        && !savedIds.has(item.upload_id)
        && !uploads.value.some(current => current.id === item.upload_id))
        .map(item => ({
            kind: 'interrupted', key: item.upload_id, source: item,
            url: '', name: item.original_name, status: item.status,
            mime: item.mime, progress: 0,
        }));
    return [...saved, ...active, ...interrupted];
}

function pickerKey(room, question) { return room + '-' + question; }
function albumCollapsed(room, question) {
    const items = visibleMediaAt(room, question);
    return items.length > 4 && items.every(item => item.kind === 'saved')
        && !expandedAlbums.value[pickerKey(room, question)];
}
function toggleAlbum(room, question) {
    const key = pickerKey(room, question);
    expandedAlbums.value[key] = !expandedAlbums.value[key];
}
// Keep the native gallery invocation within the original tap. Awaiting a
// bridge call here loses user activation in some Android WebViews. New
// selections use the proven File-based transport until native handoff has
// passed on-device acceptance. Existing native jobs still recover below.
function togglePicker(room, question) {
    if (!canEdit.value) return;
    const key = pickerKey(room, question);
    if (useAndroidMediaInput()) {
        const input = document.getElementById('focus-native-gallery-' + room + '-' + question);
        if (input && !input.disabled) {
            pickerFor.value = null;
            input.accept = input.accept.split(',').filter(value => !value.trim().startsWith('application/x-tris-job-')).join(',');
            input.click();
            return;
        }
    }
    if (pickerFor.value === key) {
        pickerFor.value = null;
        return;
    }
    const focused = document.activeElement;
    if (focused?.matches('textarea, input:not([type=file])')) focused.blur();
    pickerFor.value = key;
}
function mediaIsVideo(file) { return String(file.mime || focusFileMime(file.file || {})).startsWith('video/'); }
function mediaPreview(file) {
    // Video thumbnails are images (or a placeholder). Never use them as the
    // <video src>, otherwise the player receives JPEG bytes and cannot play.
    if (mediaIsVideo(file)) return file.preview_url || file.url || '';
    return file.preview_url || file.thumbnail_url || file.url || '';
}

function handleNetworkUpdate() {
    const wasOnline = connectionOnline.value;
    connectionOnline.value = navigator.onLine !== false;
    if (!connectionOnline.value) return;
    if (!wasOnline) {
        if (['dirty', 'error'].includes(state.value)) queueSave(200);
        // Retry only errors caused by temporary transport failures;
        // permissions/invalid files must remain visible for manual action.
        for (const item of uploads.value) {
            if (item.status === 'error' && item.retryable) retryFile(item);
        }
        pumpTransfers();
        if (!activeTransfers && stage.value !== 'done') void autoAttachReadyDraftFiles();
        void resumeForegroundTransfers();
    }
}
let foregroundRecoveryRunning = false;
let backgroundPollRunning = false, backgroundPollTimer;
const backgroundResumeAttempted = new Set();
async function reconcileBackgroundTransfers() {
    const native = backgroundMediaPlugin();
    if (document.hidden || !canEdit.value || !connectionOnline.value || loading.value || backgroundPollRunning || stage.value === 'done' || !interruptedUploads.value.length) return;
    backgroundPollRunning = true;
    const runId = run.value?.id;
    try {
        for (const record of [...interruptedUploads.value]) {
            if (run.value?.id !== runId || !canEdit.value) return;
            if (uploads.value.some(item => item.id === record.upload_id)) continue;
            try {
                const latest = await focusMediaRequest(record.status_url, 'GET', undefined, csrf);
                if (resetting.value || run.value?.id !== runId || !interruptedUploads.value.includes(record)) return;
                if (latest.status === 'ready' || latest.status === 'attached') {
                    record.status = 'ready';
                    record.native_background = true;
                    record.native_progress = 100;
                } else if (latest.status === 'pending' && native) {
                    record.native_progress = latest.total_chunks > 0 ? Math.round(85 * (latest.received || []).length / latest.total_chunks) : 0;
                    const state = await native.status({ uploadId: record.upload_id });
                    record.native_background = state.state === 'active';
                    if (!record.native_background && !backgroundResumeAttempted.has(record.upload_id)) {
                        backgroundResumeAttempted.add(record.upload_id);
                        const result = await native.resume({ uploadId: record.upload_id, csrf: csrf.value });
                        record.native_background = !!result.resumed;
                    }
                }
            } catch (error) {
                // A local job may not have reached its initial reservation yet.
                if (native && error.status === 404 && record.native_local && record.native_complete) {
                    try {
                        const state = await native.status({ uploadId: record.upload_id });
                        record.native_background = state.state === 'active';
                        if (!record.native_background && !backgroundResumeAttempted.has(record.upload_id)) {
                            backgroundResumeAttempted.add(record.upload_id);
                            const result = await native.resume({ uploadId: record.upload_id, csrf: csrf.value });
                            record.native_background = !!result.resumed;
                        }
                    } catch (_) { /* Preserve the pending local record. */ }
                }
            }
        }
        if (!activeTransfers) await autoAttachReadyDraftFiles();
        if (interruptedUploads.value.some(record => record.native_complete && !record.native_background)) await restoreCachedPhotos();
        syncDockTransfers();
    } finally { backgroundPollRunning = false; }
}
async function resumeForegroundTransfers() {
    if (document.hidden || foregroundRecoveryRunning || loading.value || resetting.value || !run.value || stage.value === 'done') return;
    connectionOnline.value = navigator.onLine !== false;
    if (!connectionOnline.value || !canEdit.value) return;
    foregroundRecoveryRunning = true;
    try {
        if (['dirty', 'error'].includes(state.value)) queueSave(0);
        for (const item of uploads.value) {
            if (item.status === 'error' && item.retryable) retryFile(item);
        }
        backgroundResumeAttempted.clear();
        if (backgroundMediaPlugin() && props.sessionUrl) await csrf.refresh().catch(() => {});
        await restoreNativeStaged();
        await reconcileBackgroundTransfers();
        if (!activeTransfers) await autoAttachReadyDraftFiles();
        if (recoveryKey) await restoreCachedPhotos();
        pumpTransfers();
    } finally {
        foregroundRecoveryRunning = false;
    }
}
function warnBeforeUnload(event) {
    if (submitting.value || unsafeLocalMedia.value || state.value === 'dirty' || state.value === 'saving' || state.value === 'error') {
        event.preventDefault();
        event.returnValue = '';
    }
}

onMounted(() => {
    watch([stage, activeRoom, activeQuestion], rememberWorkPosition, {flush:'post'});
    watch([transferSnapshot, connectionOnline, recoveryNeedingInput], syncDockTransfers, {immediate:true, flush:'post'});
    questionScrollSurface = document.querySelector('[data-focus-scroll]') || window;
    questionScrollSurface.addEventListener('scroll', trackQuestionScroll, { passive: true });
    window.addEventListener('beforeunload', warnBeforeUnload);
    window.addEventListener('online', handleNetworkUpdate);
    window.addEventListener('offline', handleNetworkUpdate);
    document.addEventListener('visibilitychange', resumeForegroundTransfers);
    window.addEventListener('pageshow', resumeForegroundTransfers);
    window.addEventListener('pageshow', syncDockTransfers);
    window.addEventListener('pagehide', clearLiveControl);
    window.addEventListener('focus', resumeForegroundTransfers);
    window.addEventListener('tris-focus-media-replace', replaceFromGallery);
    void initialize().then(() => reconcileBackgroundTransfers());
    backgroundPollTimer = setInterval(() => {
        if (nativeQueueReadFailed.value) void restoreNativeStaged().then(() => reconcileBackgroundTransfers());
        else void reconcileBackgroundTransfers();
    }, 4000);
});
onBeforeUnmount(() => {
    clearLiveControl();
    rememberWorkPosition();
    clearInterval(backgroundPollTimer);
    clearServerWait();
    clearTimeout(mediaCooldownTimer);
    cancelReachabilityCheck();
    closePhotoCapture();
    closeBatchPreview();
    closeLightbox();
    closeVideoLightbox();
    galleryViewer.value = null;
    cleanupPreviews();
    clearTimeout(timer);
    questionScrollSurface?.removeEventListener('scroll', trackQuestionScroll);
    if (questionScrollFrame) cancelAnimationFrame(questionScrollFrame);
    window.removeEventListener('beforeunload', warnBeforeUnload);
    window.removeEventListener('online', handleNetworkUpdate);
    window.removeEventListener('offline', handleNetworkUpdate);
    document.removeEventListener('visibilitychange', resumeForegroundTransfers);
    window.removeEventListener('pageshow', resumeForegroundTransfers);
    window.removeEventListener('pageshow', syncDockTransfers);
    window.removeEventListener('pagehide', clearLiveControl);
    window.removeEventListener('focus', resumeForegroundTransfers);
    window.removeEventListener('tris-focus-media-replace', replaceFromGallery);

});
</script>

<template>
    <div class="focus-control min-h-full text-[#2A1F1A]" :class="stage === 'setup' ? 'focus-control--setup bg-[#F5F5F5]' : stage === 'questions' ? 'focus-control--work focus-control--questions bg-[#F5F5F5]' : stage === 'review' ? 'focus-control--work bg-[#F5F5F5]' : 'bg-white'">
        <Teleport to="body">
            <Transition name="focus-reset-dialog">
                <div v-if="resetDialog" class="fixed inset-0 z-[1200] flex items-center justify-center bg-black/40 px-[15px] backdrop-blur-[6px]" role="presentation" @click.self="resetDialog = false" @keydown.esc.prevent.stop="resetDialog = false">
                    <section class="w-full max-w-[360px] rounded-[24px] bg-white p-5 text-[#2A1F1A] [font-family:Manrope,sans-serif]" role="alertdialog" aria-modal="true" aria-labelledby="focus-reset-title" aria-describedby="focus-reset-description">
                        <h2 id="focus-reset-title" class="text-xl font-semibold tracking-tight">Сбросить контроль?</h2>
                        <p id="focus-reset-description" class="mt-2 text-[14px] leading-relaxed text-[#777]">{{ run?.schema_conflict ? 'Шаблон изменился. Старый черновик останется в архиве.' : 'Ответы и вложения текущего черновика будут сброшены. Незавершённые загрузки остановятся.' }}</p>
                        <div class="mt-5 grid grid-cols-2 gap-2">
                            <button ref="resetCancel" type="button" class="min-h-12 rounded-full bg-[#F5F5F5] text-[14px] font-semibold" @click="resetDialog = false">Отмена</button>
                            <button type="button" class="min-h-12 rounded-full bg-[#F8DEDE] text-[14px] font-semibold text-[#A83C3C]" @click="resetControl">Сбросить</button>
                        </div>
                    </section>
                </div>
            </Transition>
        </Teleport>
        <div v-if="photoCapture" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/85 p-3 sm:items-center"
            role="dialog" aria-modal="true" :aria-label="photoCapture.kind === 'video' ? 'Подтвердить видео' : 'Подтвердить фотографию'" @keydown.esc="closePhotoCapture">
            <div class="w-full max-w-lg overflow-hidden rounded-3xl bg-white">
                <div class="flex items-center justify-between p-4">
                    <h2 class="text-lg font-semibold">{{ photoCapture.kind === 'video' ? 'Оставляем видео?' : 'Оставляем снимок?' }}</h2>
                    <button type="button" :disabled="photoCapture.saving" class="rounded-full p-2 text-[#777777]"
                        aria-label="Закрыть предпросмотр" @click="closePhotoCapture">✕</button>
                </div>
                <div class="flex max-h-[56vh] min-h-48 items-center justify-center bg-slate-950">
                    <video v-if="photoCapture.kind === 'video'" :src="photoCapture.preview_url" controls playsinline preload="metadata"
                        class="max-h-[56vh] w-full object-contain" aria-label="Предпросмотр видео до отправки"></video>
                    <img v-else :src="photoCapture.preview_url" alt="Новое фото перед отправкой"
                        class="max-h-[56vh] w-full object-contain">
                </div>
                <div class="space-y-3 p-4">
                    <p v-if="photoCapture.replaceUploadId" class="rounded-lg bg-[#DDEAF8] p-2 text-xs font-semibold text-[#183C61]">
                        Старый файл останется в контроле, пока новый не будет полностью сохранён на сервере.
                    </p>
                    <p class="text-xs text-[#777777]">{{ photoCapture.kind === 'video'
                        ? 'Проверьте ролик. После подтверждения он появится в вопросе, а загрузка продолжится, пока Telegram открыт.'
                        : 'Фото появится в вопросе сразу после подтверждения. Сохранение на сервер продолжится автоматически.' }}</p>
                    <p v-if="mediaError" class="rounded-xl bg-[#F8DEDE] p-3 text-sm text-[#A83C3C]" role="alert">{{ mediaError }}</p>
                    <div class="grid grid-cols-2 gap-3">
                        <button type="button" :disabled="photoCapture.saving"
                            class="min-h-12 rounded-2xl bg-[#F5F5F5] px-3 text-sm font-semibold text-[#2A1F1A] disabled:opacity-50"
                            @click="retakePhoto">Переснять</button>
                        <button type="button" :disabled="photoCapture.saving"
                            class="min-h-12 focus-primary rounded-full px-3 text-sm font-semibold disabled:opacity-50"
                            @click="confirmPhoto">{{ photoCapture.saving ? 'Сохраняем…' : photoCapture.kind === 'video' ? 'Оставить видео' : 'Оставить фото' }}</button>
                    </div>
                </div>
            </div>
        </div>
        <div v-if="batchPreview" class="fixed inset-0 z-50 flex items-end justify-center bg-black/85 p-2 sm:items-center"
            role="dialog" aria-modal="true" aria-label="Предпросмотр выбранных файлов">
            <div class="flex w-full max-w-lg flex-col overflow-hidden rounded-3xl bg-white text-[#2A1F1A]"
                style="max-height: 92dvh">
                <header class="flex items-center justify-between gap-3 p-4">
                    <div>
                        <h2 class="text-lg font-bold">Выбранные фото и видео</h2>
                        <p class="text-xs text-[#777777]">{{ batchPreview.items.length }} файлов · сначала проверьте их</p>
                    </div>
                    <button type="button" class="grid size-11 place-items-center rounded-full bg-[#F5F5F5]"
                        :disabled="batchPreview.saving" aria-label="Закрыть предпросмотр файлов"
                        @click="closeBatchPreview">✕</button>
                </header>
                <div v-if="batchPreviewActive" class="relative flex min-h-40 flex-1 items-center justify-center overflow-hidden bg-slate-950"
                    style="max-height: 42dvh">
                    <video v-if="batchPreviewActive.mime.startsWith('video/')" :key="batchPreviewActive.id"
                        :src="batchPreviewActive.url" controls playsinline preload="metadata"
                        class="max-h-full w-full object-contain" aria-label="Просмотр выбранного видео"></video>
                    <img v-else :src="batchPreviewActive.url" alt="Просмотр выбранной фотографии"
                        class="max-h-full w-full object-contain">
                </div>
                <div class="flex gap-2 overflow-x-auto px-4 py-3">
                    <button v-for="(item, i) in batchPreview.items" :key="item.id" type="button"
                        class="relative size-16 shrink-0 overflow-hidden rounded-xl border-2"
                        :class="batchPreview.index === i ? 'border-blue-600' : 'border-[#EEEEEE]'"
                        :aria-label="'Посмотреть выбранный файл ' + (i + 1)" @click="batchPreview.index = i">
                        <img v-if="item.mime.startsWith('image/')" :src="item.url" alt="" class="size-full object-cover">
                        <span v-else class="grid size-full place-items-center bg-slate-900 text-2xl text-white">▶</span>
                    </button>
                </div>
                <div class="space-y-3 px-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                    <p class="text-xs text-[#777777]">Файлы начнут загружаться только после подтверждения. Можно убрать лишние.</p>
                    <p v-if="mediaError" class="rounded-xl bg-[#F8DEDE] p-2 text-xs text-[#A83C3C]" role="alert">{{ mediaError }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" :disabled="batchPreview.saving" class="min-h-12 rounded-xl bg-[#F5F5F5] px-2 text-sm font-semibold"
                            @click="dropBatchFile(batchPreviewActive?.id)">Убрать файл</button>
                        <button type="button" :disabled="batchPreview.saving || !batchPreview.items.length"
                            class="min-h-12 focus-primary rounded-full px-2 text-sm font-semibold disabled:opacity-50"
                            @click="confirmBatch">{{ batchPreview.saving ? 'Сохраняем…' : 'Добавить ' + batchPreview.items.length }}</button>
                    </div>
                </div>
            </div>
        </div>
        <FocusMediaViewer v-if="!usesSharedViewer && galleryViewer && galleryItems.length" :items="galleryItems"
            :initial-index="galleryViewer.index" :can-remove="canEdit"
            @close="galleryViewer = null" @remove="removeGalleryItem" @replace="replaceFromGallery" />
        <div class="focus-page-content mx-auto max-w-2xl px-5 pb-20 pt-[42px] sm:px-6">
            <header class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <button v-if="(stage === 'questions' || stage === 'review') && !loading && !loadError"
                        type="button" class="focus-header-link inline-flex min-h-8 items-center gap-1 text-[15px] font-medium text-[#858585]"
                        aria-label="Контроль — вернуться к исходным данным" :disabled="submitting || resetting || setupSwitching"
                        @click="returnToSetup">
                        <span>Контроль</span>
                        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                    </button>
                    <h1 class="break-words text-[32px] leading-tight font-semibold tracking-[-0.045em]">{{ stage === 'questions' ? reviewApartmentName : stage === 'review' ? 'Сводка' : 'Контроль' }}</h1>
                    <p v-if="stage === 'questions'" class="mt-1 break-words text-[15px] leading-snug text-[#858585]">{{ reviewCleanerName }}</p>
                </div>
                <button v-if="testMode" type="button" :disabled="busyUploads || submitting || state === 'saving'"
                    class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm font-semibold text-amber-900 disabled:opacity-50"
                    @click="exitTestMode">Выйти из теста</button>
                <a v-else-if="finalResult?.result_url" :href="finalResult.result_url" class="rounded-full bg-[#F5F5F5] px-3 py-2 text-xs font-medium text-[#555]">Результат</a>
            </header>

            <div v-if="loading" role="status" class="space-y-4" aria-label="Загружаем контроль">
                <span class="sr-only">Загружаем контроль…</span>
                <div class="h-[168px] animate-pulse rounded-[24px] bg-[#F5F5F5]" aria-hidden="true"></div>
                <div class="grid grid-cols-2 gap-2" aria-hidden="true"><div class="h-[72px] animate-pulse rounded-[20px] bg-[#F5F5F5]"></div><div class="h-[72px] animate-pulse rounded-[20px] bg-[#F5F5F5]"></div></div>
                <div class="h-[126px] animate-pulse rounded-[24px] bg-[#F5F5F5]" aria-hidden="true"></div>
            </div>
            <div v-else-if="loadError" role="alert" class="rounded-xl bg-white p-5">
                <p class="font-bold text-[#A83C3C]">{{ loadError }}</p>
                <button type="button" class="mt-3 focus-primary min-h-11 rounded-full px-4 font-semibold" @click="initialize">Повторить</button>
            </div>

            <template v-else>
                <span v-if="state !== 'idle'" class="sr-only" role="status" aria-live="polite">{{ statusLabel }}</span>
                <div v-if="!connectionOnline && stage !== 'done'" role="status" class="mb-3 rounded-[20px] bg-[#F5F5F5] px-4 py-3 text-sm text-[#2A1F1A]">
                    <p class="font-semibold">Нет интернета</p>
                    <p v-if="state === 'dirty' || state === 'saving'" class="mt-1 text-[#777]">Изменения ещё не подтверждены сервером. Не закрывайте приложение до восстановления связи.</p>
                    <p v-else class="mt-1 text-[#777]">Сохранение продолжится после восстановления связи.</p>
                </div>
                <section v-if="stage === 'questions'" data-focus-room-header class="focus-room-header sticky top-0 z-20 -mx-5 mb-4 pb-3 sm:-mx-6" aria-label="Навигация по контролю">
                    <nav ref="roomTabs" class="focus-room-tabs flex gap-1.5 overflow-x-auto overscroll-x-contain px-5 pb-1 sm:px-6" aria-label="Комнаты" data-no-page-swipe>
                        <button v-for="(room, index) in rooms" :key="index" type="button" class="flex min-h-10 shrink-0 items-center gap-2 rounded-full px-3.5 py-2 text-[14px] font-medium whitespace-nowrap" :class="activeRoom === index ? 'bg-[#2A1F1A] text-white' : 'bg-white text-[#2A1F1A]'" :aria-current="activeRoom === index ? 'step' : undefined" :aria-label="(room.title || 'Комната ' + (index + 1)) + ', осталось вопросов: ' + (roomRequired(index) - roomCompleted(index))" @click="goRoom(index)">
                            <span>{{ room.title || 'Комната ' + (index + 1) }}</span>
                            <span class="text-[12px] tabular-nums" :class="activeRoom === index ? 'text-white/65' : 'text-[#777]'">{{ roomRequired(index) - roomCompleted(index) }}</span>
                        </button>
                    </nav>
                </section>
                <p v-if="testMode && stage !== 'done'" class="mb-4 text-xs text-[#8B6B38]" role="status">Тестовый контроль · без статистики</p>
                <section v-if="recoveryMode && recoveryRecord" class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" role="alert">
                    <h2 class="font-bold">Найдена локальная копия ответов</h2>
                    <p v-if="recoveryMode === 'safe'" class="mt-2">
                        Эти изменения могли не успеть сохраниться на сервере. Выберите, какую версию продолжить.
                    </p>
                    <p v-else class="mt-2">
                        Серверный черновик изменился после создания локальной копии либо принадлежит другому запуску.
                        Чтобы не перезаписать более свежие ответы, автоматическое восстановление заблокировано.
                        Можно просмотреть локальную копию и перенести нужные ответы вручную.
                    </p>
                    <details v-if="recoveryMode === 'conflict'" class="mt-3 rounded-lg border border-amber-200 bg-white p-3">
                        <summary class="cursor-pointer font-semibold">Показать локальные ответы для копирования</summary>
                        <textarea readonly :value="JSON.stringify({ setup: recoveryRecord.setup, answers: recoveryRecord.answers }, null, 2)"
                            rows="8" class="mt-2 w-full rounded-lg border border-[#EEEEEE] p-2 font-mono text-xs"></textarea>
                    </details>
                    <p v-if="recoveryError" role="alert" class="mt-2 font-semibold text-[#A83C3C]">{{ recoveryError }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button v-if="recoveryMode === 'safe'" type="button" :disabled="recoveryBusy"
                            class="focus-primary min-h-11 rounded-full px-4 font-semibold"
                            @click="restoreLocalVersion">Восстановить локальные ответы</button>
                        <button type="button" :disabled="recoveryBusy" class="rounded-xl border border-amber-300 bg-white px-4 py-3 font-bold disabled:opacity-50"
                            @click="keepServerVersion">Оставить серверную версию</button>
                    </div>
                </section>
                <p v-if="persistingMedia" class="mb-3 rounded-xl bg-[#F5F5F5] p-3 text-sm text-[#555]" role="status">Сохраняем на устройстве · {{ persistingMedia }} {{ fileCountLabel(persistingMedia) }}. Можно продолжать контроль, но пока не закрывайте приложение.</p>
                <div v-if="mediaError" class="mb-3 rounded-xl border border-[#F8DEDE] bg-[#F8DEDE] p-3 text-sm text-[#A83C3C]" role="alert">{{ mediaError }}</div>
                <p v-if="nativeQueueReadFailed" role="status" class="mb-3 rounded-xl bg-[#F5F5F5] p-3 text-sm text-[#555]">Проверяем сохранённые на устройстве материалы…</p>
                <p v-if="cacheWarning && unsafeLocalMedia" class="mb-3 rounded-xl bg-[#F5F5F5] p-3 text-sm text-[#555]" role="status">{{ cacheWarning }}</p>

                <div v-if="syncError" role="alert" class="mb-4 rounded-xl border border-[#F8DEDE] bg-[#F8DEDE] px-4 py-3 text-sm text-[#A83C3C]">
                    {{ syncError }}
                    <p v-if="state === 'conflict'" class="mt-2 font-semibold">Не перезагружайте страницу, если есть несохранённые ответы. Для восстановления сначала разберите конфликт черновика.</p>
                    <button v-if="state === 'error' && canEdit" type="button" class="mt-2 rounded-full bg-white px-3 py-2 text-xs font-semibold text-[#2A1F1A]" @click="flush">Повторить сохранение</button>
                </div>

                <section v-if="stage !== 'done' && originalsNeeded.length" class="mb-4 rounded-[24px] bg-[#F5F5F5] p-4 text-sm text-[#2A1F1A]" aria-label="Восстановление вложений">
                    <h2 class="font-semibold">Не удалось восстановить некоторые вложения</h2>
                    <p class="mt-1 text-[#777]">Откройте нужный вопрос, уберите потерянное вложение и добавьте новое фото или видео. Остальные ответы и материалы сохранятся.</p>
                    <div v-for="record in originalsNeeded" :key="record.upload_id" class="mt-3 flex items-center justify-between gap-3 rounded-[15px] bg-white p-3">
                        <button type="button" class="min-w-0 flex-1 text-left" @click="goRoom(record.room_index); nextTick(() => focusQuestion(record.room_index, record.question_index))">
                            <span class="block text-xs text-[#777]">{{ rooms[record.room_index]?.title || ('Комната ' + (record.room_index + 1)) }}</span>
                            <span class="block break-words font-medium">{{ rooms[record.room_index]?.items?.[record.question_index]?.title || rooms[record.room_index]?.items?.[record.question_index]?.question || ('Вопрос ' + (record.question_index + 1)) }}</span>
                            <span class="text-xs text-[#C53B32]">{{ record.mime.startsWith('video/') ? 'Видео' : 'Фото' }} не сохранено</span>
                        </button>
                        <button type="button" class="shrink-0 rounded-full bg-[#F8DEDE] px-3 py-2 text-xs font-medium text-[#A83C3C]" :disabled="!canEdit" @click="removeInterruptedMedia(record)">Убрать</button>
                    </div>
                    <label class="relative mt-3 flex min-h-11 cursor-pointer items-center justify-center rounded-full bg-white px-4 font-medium text-[#183C61] focus-within:outline focus-within:outline-2 focus-within:outline-[#317AB4]">
                        Добавить исходные файлы (если сохранились)
                        <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm" class="absolute inset-0 size-full cursor-pointer opacity-0" aria-label="Выбрать оригиналы незагруженных материалов" data-focus-resume-originals :disabled="!canEdit" @change="resumeDraftFiles">
                    </label>
                </section>

                <template v-if="stage === 'setup'">
                    <section class="rounded-[24px] bg-white px-1 py-1" aria-label="Данные контроля">
                        <FocusSearchSelect id="focus-apartment" :items="apartments" :model-value="setup.apartment_id"
                            label="Квартира" placeholder="Выбрать квартиру" kind="apartment" :error="setupAttempted ? setupProblems.apartment : ''" :disabled="!canEdit || setupSwitching" @select="chooseApartment" />
                        <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                        <FocusSearchSelect id="focus-cleaner" :items="peopleOptions" :model-value="setup.cleaner_id"
                            label="Сотрудник" placeholder="Выбрать сотрудника" :error="setupAttempted ? setupProblems.cleaner : ''" :disabled="!canEdit || setupSwitching" @select="selectSetupPerson" />
                        <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                        <div class="grid grid-cols-2 divide-x divide-[#EEEEEE]">
                            <FocusDateSelect native-picker id="focus-cleaning-date" v-model="setup.cleaning_date" label="Уборка" :error="setupAttempted ? setupProblems.cleaning : ''" :disabled="!canEdit || setupSwitching" @change="touch" />
                            <FocusDateSelect native-picker id="focus-inspection-date" v-model="setup.inspection_date" label="Проверка" :error="setupAttempted ? setupProblems.inspection : ''" :disabled="!canEdit || setupSwitching" @change="touch" />
                        </div>
                        <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                        <div>
                            <label class="flex min-h-[56px] cursor-pointer items-center gap-3 px-3 py-2">
                                <span class="min-w-0 flex-1 text-[15px] font-medium">Закреплён за квартирой</span>
                                <span class="relative shrink-0">
                                    <input v-model="setup.is_assigned" type="checkbox" role="switch" :disabled="!canEdit || setupSwitching" class="peer sr-only" @change="touch">
                                    <span aria-hidden="true" class="block h-7 w-12 rounded-full bg-[#DADADA] transition-colors peer-checked:bg-[#2A1F1A] peer-focus-visible:ring-2 peer-focus-visible:ring-blue-400 peer-disabled:opacity-40"></span>
                                    <span aria-hidden="true" class="pointer-events-none absolute left-[3px] top-[3px] size-[22px] rounded-full bg-white transition-transform peer-checked:translate-x-5"></span>
                                </span>
                            </label>
                            <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                            <FocusSearchSelect id="focus-previous-cleaner" :items="previousPeopleOptions" :model-value="setup.previous_cleaner" label="Предыдущий сотрудник"
                                placeholder="Не указан" :disabled="!canEdit || setupSwitching" @select="choosePreviousCleaner" />
                        </div>
                    </section>
                    <div class="tris-page-actions focus-action-row" data-tris-page-actions>
                        <div class="tris-page-actions-inner">
                            <a href="/checks" class="tris-action-back" aria-label="Назад"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg></a>
                            <button v-if="resetUrl && run && !testMode && stage !== 'done' && !loading && !loadError"
                                type="button" class="tris-action-back focus-reset-action"
                                :disabled="resetting || submitting || setupSwitching"
                                :aria-label="resetting ? 'Сбрасываем контроль' : 'Сбросить контроль'" title="Сбросить контроль" @click="requestControlReset">
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :class="{'animate-spin': resetting}"><path d="M4.5 6.5h15M9 6.5V4.8h6v1.7M6.5 6.5l.8 12.1a2 2 0 0 0 2 1.9h5.4a2 2 0 0 0 2-1.9l.8-12.1M10 10v6.5M14 10v6.5"/></svg>
                            </button>
                            <div class="tris-page-actions-content">
                                <button type="button" :disabled="!canEdit || setupSwitching" class="tris-action-primary focus-primary" :class="{ 'focus-primary--pending': Object.keys(setupProblems).length > 0 }" @click="startQuestions">{{ setupSwitching ? 'Открываем…' : 'Далее' }}</button>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else-if="stage === 'questions'">


                    <div class="mb-4 flex items-start justify-between gap-2 px-1">
                        <h2 class="focus-room-title">{{ currentRoom.title }}</h2>
                    </div>

                    <div class="space-y-4">
                        <article v-for="(question, questionIndex) in currentRoom.items" :id="'focus-question-' + activeRoom + '-' + questionIndex"
                            :key="activeRoom + '-' + questionIndex" @pointerdown="selectQuestion(questionIndex)" @focusin="selectQuestion(questionIndex)" class="scroll-mt-24 rounded-[24px] bg-white px-3.5 py-3"
                            :class="blockedQuestion === questionIndex && !filled(activeRoom, questionIndex) ? 'focus-question-invalid' : highlightedReviewQuestion === questionIndex ? 'ring-2 ring-blue-200' : ''">
                            <div class="space-y-1 px-1">
                                <h3 class="focus-question-title">{{ question.question || 'Вопрос' }}</h3>
                                <span v-if="currentRoom.is_optional || question.is_optional" class="block text-xs text-[#858585]">Необязательно</span>
                            </div>
                            <p v-if="blockedQuestion === questionIndex && !filled(activeRoom, questionIndex)" role="alert" class="mt-2 flex items-center gap-1.5 px-1 text-[13px] font-medium text-[#B64D4D]"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4 shrink-0" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5m0 4h.01" stroke-linecap="round"/></svg>Без ответа</p>
                            <img v-if="question.question_image_url" :src="question.question_image_url" alt="" class="mt-3 max-h-48 rounded-xl object-contain">

                            <div v-if="['options', 'both'].includes(question.answer_type ?? 'options')" class="mt-3 grid gap-1">
                                <button v-for="(option, optionIndex) in question.answer_options_scored ?? []" :key="optionIndex" type="button" :disabled="!canEdit" :aria-pressed="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex)"
                                    class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] disabled:opacity-50"
                                    :class="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex) ? (isNegative(question, optionValue(option, optionIndex)) ? 'bg-[#F5E7CA]' : Number(option.points ?? 0) > 0 ? 'bg-[#DDEFE2]' : 'bg-[#E4E4E4]') : 'bg-transparent'"
                                    @click="changeAnswer(activeRoom, questionIndex, optionValue(option, optionIndex))">
                                    <span class="min-w-0 flex-1 break-words">{{ option.label ?? option.value }}</span>
                                    <svg v-if="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex)" class="size-5 shrink-0 text-[#2A1F1A]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 12.75 6 6 9-13.5"/></svg>
                                </button>
                            </div>




                            <div class="mt-2 border-t border-[#E4E4E4] pt-2">
                                <div v-if="visibleMediaAt(activeRoom, questionIndex).length" class="mb-2">
                                    <div class="grid grid-cols-3 gap-1.5" data-focus-media-grid>
                                    <div v-for="(item, mediaIndex) in visibleMediaAt(activeRoom, questionIndex)" :key="item.key"
                                        class="relative min-w-0 overflow-hidden rounded-[12px] bg-[#EAEAEA]" :data-media-status="item.status">
                                        <button v-if="item.url && !mediaIsVideo(item)" type="button"
                                            class="relative block aspect-square w-full overflow-hidden bg-[#EAEAEA]"
                                            :aria-label="'Открыть фото ' + (item.name || '')" @click="openGallery(activeRoom, questionIndex, item)">
                                            <img v-if="!item.source.previewFailed" :src="item.url" :alt="item.name || 'Фото'"
                                                class="size-full object-cover" loading="lazy" @error="item.source.previewFailed = true">
                                            <span v-else class="grid size-full place-items-center p-2 text-center text-xs font-semibold text-[#777777]">
                                                {{ ['image/heic','image/heif'].includes(item.mime) ? 'Фото HEIC' : 'Предпросмотр недоступен' }}
                                            </span>
                                        </button>
                                        <button v-else-if="item.url && mediaIsVideo(item)"
                                            type="button" class="relative flex aspect-square w-full items-center justify-center overflow-hidden bg-[#222]"
                                            :aria-label="'Просмотреть видео ' + (item.name || '')"
                                            @click="openGallery(activeRoom, questionIndex, item)">
                                            <FocusVideoThumb :src="item.url" :name="item.name || 'Видео'" />
                                            <span class="relative z-10 grid size-12 place-items-center rounded-full bg-black/60 text-2xl text-white">▶</span>
                                        </button>
                                        <div v-else class="grid aspect-square place-items-center bg-[#E4E4E4] p-2 text-center text-xs font-medium text-[#777777]">
                                            <span>{{ mediaIsVideo(item) ? 'Видео' : 'Фото' }}</span>
                                            <span v-if="item.kind === 'interrupted'" :class="(item.source.native_background || item.source.native_complete || item.status === 'ready') ? 'text-[#777]' : 'text-[#C53B32]'">{{ item.status === 'ready' ? 'Прикрепляем' : item.source.native_background ? 'Загружается' : item.source.native_complete ? 'Сохранено на устройстве' : 'Не загружено' }}</span>
                                            <button v-if="item.kind === 'interrupted' && item.status === 'ready'" type="button" class="font-semibold text-[#183C61]" :disabled="!canEdit" @click="attachReadyDraft(item.source)">Повторить</button>
                                            <button v-if="item.kind === 'interrupted' && item.status === 'pending'" type="button" class="font-semibold" :disabled="!canEdit" @click="removeInterruptedMedia(item.source)">Убрать</button>
                                        </div>
                                        <div v-if="item.kind === 'upload' && item.status !== 'error'" class="pointer-events-none absolute inset-0 z-10 grid place-items-center">
                                            <span class="grid size-10 place-items-center rounded-full bg-black/50 text-white" role="status" :aria-label="!connectionOnline ? 'Ожидает интернета' : item.status === 'queued' ? 'В очереди' : item.status === 'attaching' ? 'Сохранение' : 'Загрузка ' + item.progress + '%'">
                                                <span v-if="item.status === 'uploading' && connectionOnline" class="text-[11px] font-medium tabular-nums">{{ item.progress }}%</span>
                                                <svg v-else-if="item.status === 'attaching' && connectionOnline" class="size-6 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="2"/><path d="M12 3a9 9 0 0 1 9 9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                                                <svg v-else class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                                            </span>
                                        </div>
                                        <div v-if="item.kind === 'upload' && item.status === 'error'" class="absolute inset-x-0 bottom-0 bg-black/65 p-2 text-center text-white">
                                            <p class="break-words text-[11px]" role="alert">{{ item.source.error || 'Ошибка загрузки' }}</p>
                                            <button type="button" class="mt-1 text-[12px] font-semibold" @click="retryFile(item.source)">Повторить</button>
                                        </div>
                                        <button v-if="item.kind === 'upload' && ['queued', 'uploading', 'error'].includes(item.status)" type="button"
                                            class="absolute right-1.5 top-1.5 z-20 grid size-8 place-items-center rounded-full bg-black/45 text-white" aria-label="Убрать" @click="cancelFile(item.source)">
                                            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                                        </button>
                                        <template v-if="item.kind === 'saved'">
                                            <button v-if="(testMode || item.source.upload_id) && canEdit" type="button"
                                                class="absolute right-1.5 top-1.5 grid size-8 place-items-center rounded-full bg-black/45 text-white" aria-label="Удалить"
                                                @click="removeSavedMedia(activeRoom, questionIndex, item.source)">
                                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                                            </button>
                                        </template>
                                    </div>
                                    </div>
                                </div>
                                <div class="flex items-end justify-between gap-2">
                                    <label class="block min-w-0 flex-1 text-xs text-[#777777]">
                                        <span class="sr-only">{{ question.answer_type === 'text' ? 'Ответ' : question.custom_answer_label || 'Комментарий к ответу' }}</span>
                                        <textarea v-model="answers[activeRoom][questionIndex].custom" :disabled="!canEdit" rows="1" maxlength="2000"
                                            :placeholder="question.answer_type === 'text' ? 'Написать ответ…' : question.custom_answer_label || 'Комментарий к ответу…'"
                                            class="focus-comment block min-h-11 w-full resize-none rounded-none border-0 bg-transparent px-1 py-3 text-[16px] leading-5 text-[#2A1F1A] outline-none placeholder:text-[#858585] focus:border-0 focus:ring-0" style="field-sizing: content; max-height: 12rem; box-shadow: none" @input="touch"></textarea>
                                    </label>
                                    <div class="relative shrink-0">
                                        <button type="button" :disabled="!canEdit || mediaCountAt(activeRoom, questionIndex) >= 12"
                                            class="grid size-11 place-items-center rounded-full bg-transparent text-[#2A1F1A] disabled:opacity-40" aria-label="Добавить фото и видео" title="Добавить фото и видео"
                                            :aria-expanded="pickerFor === pickerKey(activeRoom, questionIndex)"
                                            @click="togglePicker(activeRoom, questionIndex)">
                                            <svg class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                                <rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/>
                                                <circle cx="15.7" cy="8.5" r="2" fill="#222"/>
                                                <path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/>
                                            </svg>
                                        </button>
                                        <Teleport to="body">
                                            <div v-if="pickerFor === pickerKey(activeRoom, questionIndex)"
                                                class="focus-media-sheet fixed inset-0 z-[1000] flex items-end justify-center bg-black/30"
                                                role="dialog" aria-modal="true" aria-label="Добавить фото или видео"
                                                @click.self="pickerFor = null" @keydown.esc="pickerFor = null">
                                                <div class="w-full max-w-[768px] overflow-y-auto rounded-t-[24px] bg-white px-5 pt-3 pb-[max(20px,env(safe-area-inset-bottom))]" style="max-height: 90dvh">
                                                    <div class="mx-auto mb-3 h-1 w-9 rounded-full bg-[#DADADA]" aria-hidden="true"></div>
                                                    <div class="mb-2 flex items-center justify-between gap-3">
                                                        <h4 class="text-[20px] font-semibold tracking-tight text-[#2A1F1A]">Фото и видео <span class="ml-1 text-[13px] font-medium text-[#777]">{{ mediaCountAt(activeRoom, questionIndex) }}/12</span></h4>
                                                        <button type="button" class="grid size-10 shrink-0 place-items-center bg-transparent text-[#2A1F1A]" aria-label="Закрыть выбор медиа" @click="pickerFor = null">
                                                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                                                        </button>
                                                    </div>
                                                    <div class="divide-y divide-[#EEEEEE]">
                                                        <label :for="'focus-camera-' + activeRoom + '-' + questionIndex" class="flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                                                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 8a3 3 0 0 1 3-3h2l1.5-2h5L16 5h2a3 3 0 0 1 3 3v10a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3z" fill="#B5B5B5"/><circle cx="12" cy="13" r="4" fill="#222"/></svg>
                                                            Сделать фото
                                                        </label>
                                                        <label :for="'focus-video-' + activeRoom + '-' + questionIndex" class="flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                                                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="5" width="13.5" height="14" rx="3" fill="#B5B5B5"/><path d="m16 10 5-3v10l-5-3z" fill="#222"/></svg>
                                                            Снять видео
                                                        </label>
                                                        <label class="relative flex min-h-[56px] cursor-pointer items-center gap-3 py-3 text-[15px] font-medium text-[#2A1F1A]">
                                                            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/><circle cx="15.7" cy="8.5" r="2" fill="#222"/><path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/></svg>
                                                            Выбрать из галереи
                                                            <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm" aria-label="Выбрать из галереи" class="absolute inset-0 size-full cursor-pointer opacity-0"
                                                                :disabled="!canEdit" @change="addFiles($event, activeRoom, questionIndex)">
                                                        </label>
                                                    </div>
                                                </div>
                                            </div>
                                        </Teleport>
                                    </div>
                                    <input :id="'focus-native-gallery-' + activeRoom + '-' + questionIndex"
                                        type="file" multiple
                                        :accept="'application/x-tris-gallery-' + Math.max(1, 12 - mediaCountAt(activeRoom, questionIndex)) + ',image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm'"
                                        class="sr-only" :disabled="!canEdit || mediaCountAt(activeRoom, questionIndex) >= 12"
                                        @change="addFiles($event, activeRoom, questionIndex, hasNativeMediaPicker())">
                                    <!-- capture=environment is advisory in Telegram; gallery remains an accessible fallback. -->
                                    <input :id="'focus-camera-' + activeRoom + '-' + questionIndex" type="file"
                                        accept="image/jpeg,image/png,image/webp,image/heic,image/heif"
                                        capture="environment" class="sr-only" :disabled="!canEdit"
                                        @change="takePhoto($event, activeRoom, questionIndex)">
                                    <input :id="'focus-video-' + activeRoom + '-' + questionIndex" type="file"
                                        accept="video/mp4,video/quicktime,video/webm"
                                        capture="environment" class="sr-only" :disabled="!canEdit"
                                        @change="takeVideo($event, activeRoom, questionIndex)">
                                </div>
                            </div>
                        </article>
                    </div>

                    <div class="tris-page-actions focus-action-row" data-tris-page-actions>
                        <div class="tris-page-actions-inner">
                            <button type="button" class="tris-action-back" aria-label="Назад" @click="activeRoom === 0 ? (stage = 'setup', scrollFocusTop()) : goRoom(activeRoom - 1)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg></button>
                            <button v-if="resetUrl && run && !testMode && stage !== 'done' && !loading && !loadError"
                                type="button" class="tris-action-back focus-reset-action"
                                :disabled="resetting || submitting || setupSwitching"
                                :aria-label="resetting ? 'Сбрасываем контроль' : 'Сбросить контроль'" title="Сбросить контроль" @click="requestControlReset">
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :class="{'animate-spin': resetting}"><path d="M4.5 6.5h15M9 6.5V4.8h6v1.7M6.5 6.5l.8 12.1a2 2 0 0 0 2 1.9h5.4a2 2 0 0 0 2-1.9l.8-12.1M10 10v6.5M14 10v6.5"/></svg>
                            </button>
                            <div class="tris-page-actions-content">
                                <button type="button" class="tris-action-primary focus-primary" @click="nextQuestion">{{ nextQuestionLabel }}</button>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else-if="stage === 'review'">
                    <section class="space-y-4" aria-label="Сводка контроля">
                        <div class="rounded-[24px] bg-white px-4 py-4">
                            <h2 class="text-[17px] font-semibold">Данные контроля</h2>
                            <div class="mt-4 divide-y divide-[#EEEEEE]">
                                <div v-for="row in [{label:'Квартира',name:reviewApartmentName,photo:reviewApartmentPhoto,apartment:true},{label:'Сотрудник',name:reviewCleanerName,photo:reviewCleanerPhoto},{label:'Предыдущий сотрудник',name:setup.previous_cleaner,photo:reviewPreviousPhoto}].filter(row=>row.name)" :key="row.label" class="flex items-center gap-3 py-3 first:pt-0">
                                    <span class="grid size-11 shrink-0 place-items-center overflow-hidden bg-[#F5F5F5] text-[#777]" :class="row.apartment?'rounded-xl':'rounded-full'">
                                        <img v-if="row.photo" :src="row.photo" alt="" class="size-full object-cover">
                                        <svg v-else-if="row.apartment" class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m3 10 9-7 9 7v10H3zM9 20v-6h6v6"/></svg>
                                        <span v-else>{{ row.name.slice(0,1) }}</span>
                                    </span>
                                    <span class="min-w-0 flex-1"><span class="block text-[12px] text-[#777]">{{ row.label }}</span><strong class="block break-words text-[15px] font-medium">{{ row.name }}</strong></span>
                                </div>
                                <div class="grid grid-cols-2 gap-3 pt-3">
                                    <div><span class="block text-[13px] text-[#777]">Уборка</span><strong class="mt-1 block text-[15px] font-medium">{{ reviewDate(setup.cleaning_date) }}</strong></div>
                                    <div><span class="block text-[13px] text-[#777]">Проверка</span><strong class="mt-1 block text-[15px] font-medium">{{ reviewDate(setup.inspection_date) }}</strong></div>
                                </div>
                            </div>
                        </div>
                        <details v-if="reviewFindings.length" class="group overflow-hidden rounded-[24px] bg-white px-4" aria-label="Обнаруженные ошибки">
                            <summary class="flex min-h-14 cursor-pointer list-none items-center gap-2 py-3 [&::-webkit-details-marker]:hidden">
                                <h2 class="text-[17px] font-semibold flex-1">Обнаруженные ошибки <span class="text-[15px] font-medium text-[#777]">{{ reviewFindings.length }}</span></h2>
                                <svg class="size-5 shrink-0 text-[#777] transition-transform group-open:rotate-180" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </summary>
                            <div class="border-t border-[#EEEEEE]">
                                <button v-for="finding in reviewFindings" :key="finding.key" type="button" class="flex w-full items-center gap-3 border-b border-[#EEEEEE] py-4 text-left last:border-b-0" :aria-label="'Открыть замечание ' + finding.title" @click="openReviewFinding(finding)">
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-[13px] text-[#777]">{{ finding.roomTitle }}</span>
                                        <strong class="mt-1 block text-[16px] font-semibold leading-snug">{{ finding.title }}</strong>
                                        <span class="mt-2 inline-flex rounded-full bg-[#F5E7CA] px-2.5 py-1 text-[13px] font-medium">{{ finding.answer }}</span>
                                        <span v-if="finding.comment" class="mt-2 block whitespace-pre-wrap break-words text-[14px]">{{ finding.comment }}</span>
                                        <span v-if="finding.mediaCount" class="mt-2 flex items-center gap-1.5 text-[13px] text-[#777]"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="m3 16 6-6 5 5 3-3 4 4"/><circle cx="16" cy="8" r="1.5"/></svg>{{ finding.mediaCount }} влож.</span>
                                    </span>
                                    <svg class="size-5 shrink-0 text-[#777]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                                </button>
                            </div>
                        </details>
                        <section class="space-y-3 rounded-[24px] bg-white p-4">
                            <h2 class="text-[17px] font-semibold">Рекомендации</h2>
                            <div>
                                <RecommendationTextField id="focus-summary-comment" v-model="setup.comment" :disabled="!canEdit||submitting"
                                    placeholder="Написать рекомендации…" @change="touch">
                                    <template #media v-if="draftRecommendationMedia.length || recommendationMediaProgress!==null">
                                        <div v-for="item in draftRecommendationMedia" :key="item.id" class="relative overflow-hidden rounded-xl bg-[#F5F5F5]">
                                        <video v-if="item.mime.startsWith('video/')" :src="item.url" controls playsinline preload="metadata" class="aspect-square w-full object-contain"></video>
                                        <a v-else :href="item.url" target="_blank" rel="noopener"><img :src="item.url" :alt="item.name" class="aspect-square w-full object-cover"></a>
                                        <button type="button" class="absolute right-1.5 top-1.5 grid size-8 place-items-center rounded-full bg-black/45 text-white" aria-label="Удалить вложение" :disabled="recommendationMediaBusy||submitting" @click="removeDraftRecommendationMedia(item)"><svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                                    </div>
                                        <div v-if="recommendationMediaProgress!==null" class="grid aspect-square place-items-center rounded-xl bg-[#E4E4E4]">
                                            <span class="grid size-10 place-items-center rounded-full bg-black/50 text-[11px] font-medium tabular-nums text-white" role="status" :aria-label="'Загрузка '+recommendationMediaProgress+'%'">{{ recommendationMediaProgress }}%</span>
                                        </div>
                                    </template>
                                    <RecommendationMediaPicker v-if="!testMode" :count="draftRecommendationMedia.length" :disabled="!canEdit||submitting||recommendationMediaBusy" @select="uploadDraftRecommendationMedia" />
                                </RecommendationTextField>
                                <p v-if="recommendationMediaError" role="alert" class="mt-2 text-[13px] text-[#A72B2B]">{{ recommendationMediaError }} <button v-if="!recommendationMediaLoaded&&!recommendationMediaBusy" type="button" class="underline" @click="loadDraftRecommendationMedia">Повторить</button></p>
                                <p v-if="recommendationMediaPartial&&!recommendationMediaBusy" class="mt-2 text-[13px] text-[#A72B2B]">Незавершённая загрузка. Выберите файл повторно или <button type="button" class="underline" @click="discardPartialRecommendationMedia">отмените загрузку</button>.</p>
                                <span class="mt-2 block text-[12px] text-[#777]">Необязательно</span>
                                <label v-if="!testMode" class="mt-4 flex min-h-11 items-center justify-between gap-3 border-t border-[#EEE] pt-3 text-[15px]"><span>Дополнить позже</span><input v-model="recommendationsDeferred" type="checkbox" :disabled="!canEdit || submitting" class="size-5 rounded accent-[#285B86]"></label>
                            </div>
                        </section>
                        <button v-if="failedMediaTransfers.length || originalsNeeded.length" type="button" class="px-1 text-left text-[13px] font-medium text-[#C53B32]" @click="openFirstFailedMedia">Проверить незагруженные вложения</button>
                        <div v-if="testMode" class="px-1 text-[13px] text-[#777]">Тестовый контроль не попадёт в рабочие результаты и статистику.</div>
                        <div v-if="submitError" class="rounded-[24px] bg-white p-4 text-[14px] text-[#C53B32]" role="alert">{{ submitError }}</div>
                        <div class="tris-page-actions focus-action-row" data-tris-page-actions>
                            <div class="tris-page-actions-inner">
                                <button type="button" class="tris-action-back" aria-label="Назад" :disabled="submitting" @click="goRoom(rooms.length - 1)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg></button>
                                <button v-if="resetUrl && run && !testMode && stage !== 'done' && !loading && !loadError"
                                    type="button" class="tris-action-back focus-reset-action"
                                    :disabled="resetting || submitting || setupSwitching"
                                    :aria-label="resetting ? 'Сбрасываем контроль' : 'Сбросить контроль'" title="Сбросить контроль" @click="requestControlReset">
                                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :class="{'animate-spin': resetting}"><path d="M4.5 6.5h15M9 6.5V4.8h6v1.7M6.5 6.5l.8 12.1a2 2 0 0 0 2 1.9h5.4a2 2 0 0 0 2-1.9l.8-12.1M10 10v6.5M14 10v6.5"/></svg>
                                </button>
                                <div class="tris-page-actions-content">
                                    <button type="button" :disabled="!canEdit || submitting || !canSubmitMedia || recommendationMediaBusy || recommendationMediaPartial" class="tris-action-primary focus-primary" @click="submitControl">{{ submitting ? 'Завершаем…' : testMode ? 'Завершить тест без статистики' : 'Отправить контроль' }}</button>
                                </div>
                            </div>
                        </div>
                    </section>
                </template>
                <template v-else-if="stage === 'redirecting'">
                    <div class="py-4 text-sm text-[#777]" role="status">Открываем контроль… <a v-if="finalResult?.result_url" :href="finalResult.result_url" class="underline">Открыть</a></div>
                </template>
                <template v-else-if="stage === 'done'">
                    <section class="space-y-5 bg-white" aria-live="polite">
                        <div class="text-3xl" aria-hidden="true">✓</div>
                        <h2 class="text-xl font-semibold text-emerald-800">{{ testMode ? 'Тест завершён' : 'Материалы контроля' }}</h2>
                        <p v-if="testMode" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
                            Тест завершён на сервере. Фото и видео сохранены отдельно, без рабочего контроля, статистики, наград и уведомлений Telegram.
                        </p>
                        <p v-else-if="finalResult?.media?.state === 'complete'" class="text-sm text-[#777777]">Ответы и оценка сохранены. Фото и видео подтверждены сервером.</p>
                        <p v-else class="text-sm text-amber-900">Это ранее завершённый контроль. Материалы требуют восстановления.</p>
                        <div class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <p class="text-sm text-[#777777]">Оценка уборки</p>
                            <p class="mt-1 text-[40px] leading-tight font-semibold tracking-[-0.045em]">{{ finalResult?.score_percent }}%</p>
                            <p class="mt-1 text-sm text-[#777]">{{ finalResult?.total_points }} / {{ finalResult?.max_points }} баллов</p>
                            <p class="mt-2 text-sm font-bold" :class="finalResult?.result_zone === 'green' ? 'text-emerald-700' : finalResult?.result_zone === 'red' ? 'text-[#A83C3C]' : 'text-amber-700'">
                                {{ finalResult?.result_zone === 'green' ? 'Зелёная зона' : finalResult?.result_zone === 'red' ? 'Красная зона' : 'Жёлтая зона' }}
                            </p>
                            <p v-if="finalResult?.result_zone_reason" class="mt-1 text-xs text-[#777777]">{{ finalResult.result_zone_reason }}</p>
                        </div>
                        <div v-if="!testMode && finalResult?.media?.state !== 'complete'" class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <div class="flex items-center justify-between gap-3">
                                <h3 class="text-base font-bold">Фото и видео</h3>
                                <button type="button" class="rounded-xl bg-[#DDEAF8] px-3 py-2 text-xs font-bold text-[#183C61]" @click="refreshMediaReview">Обновить</button>
                            </div>
                            <p v-if="finalResult?.media?.state === 'complete'" class="mt-2 text-sm font-bold text-emerald-700">✓ Все зарегистрированные материалы получены.</p>
                            <p v-else-if="finalResult?.media?.state === 'awaiting_media'" class="mt-2 text-sm font-bold text-amber-800">⏳ Контроль завершён · Ожидаются материалы.</p>
                            <p v-else-if="finalResult?.media?.state === 'needs_review'" class="mt-2 text-sm font-bold text-[#A83C3C]">⚠ Материалы требуют проверки: есть отменённые загрузки.</p>
                            <div class="mt-3 grid grid-cols-3 gap-2 text-center text-xs">
                                <div class="rounded-xl bg-emerald-50 p-2"><strong class="block text-lg">{{ finalResult?.media?.attached ?? 0 }}</strong>Прикреплено</div>
                                <div class="rounded-xl bg-amber-50 p-2"><strong class="block text-lg">{{ (finalResult?.media?.pending ?? 0) + (finalResult?.media?.ready_to_attach ?? 0) }}</strong>Ожидается</div>
                                <div class="rounded-xl bg-[#F8DEDE] p-2"><strong class="block text-lg">{{ finalResult?.media?.cancelled ?? 0 }}</strong>Отменено</div>
                            </div>
                            <p v-if="!finalResult?.media?.total" class="mt-3 text-xs text-[#777777]">Новых загрузок нет. Вложения из черновика сохранены вместе с результатом.</p>
                            <label v-if="(finalResult?.media?.pending ?? 0) > 0" class="mt-3 inline-flex cursor-pointer rounded-xl bg-[#DDEAF8] px-4 py-3 text-xs font-bold text-[#183C61]">
                                Возобновить сразу несколько фото и видео
                                <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm" class="sr-only" @change="resumeDeferredFiles">
                            </label>
                            <div v-for="record in finalResult?.media?.uploads ?? []" :key="record.upload_id" class="mt-3 rounded-xl border border-[#EEEEEE] bg-[#F5F5F5] p-3 text-xs">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="truncate font-bold">{{ record.original_name }}</p>
                                        <p class="text-[#777777]">{{ record.mime.startsWith('video/') ? 'Видео' : 'Фото' }} · {{ Math.ceil(record.size / 1024) }} КБ · Комната {{ record.room_index + 1 }}, вопрос {{ record.question_index + 1 }}</p>
                                    </div>
                                    <span class="shrink-0 font-semibold" :class="record.status === 'attached' ? 'text-emerald-700' : record.status === 'cancelled' ? 'text-[#A83C3C]' : 'text-amber-800'">
                                        {{ record.status === 'attached' ? 'Сохранено' : record.status === 'cancelled' ? 'Не получено' : record.status === 'ready' ? 'Нужно прикрепить' : 'Ожидает загрузки' }}
                                    </span>
                                </div>
                                <div v-if="uploads.some(item => item.id === record.upload_id && ['queued','uploading','attaching'].includes(item.status))" class="mt-2 text-[#183C61]">
                                    Загружается · {{ uploads.find(item => item.id === record.upload_id)?.progress ?? 0 }}%
                                </div>
                                <div v-if="uploads.some(item => item.id === record.upload_id && item.status === 'error')" class="mt-2 space-y-2 text-[#A83C3C]" role="alert">
                                    <p>{{ uploads.find(item => item.id === record.upload_id)?.error }}</p>
                                    <button type="button"
                                        class="focus-primary min-h-11 rounded-full px-3 font-semibold"
                                        @click="retryFile(uploads.find(item => item.id === record.upload_id))">
                                        Повторить загрузку
                                    </button>
                                </div>
                                <div v-if="record.status === 'pending'" class="mt-2">
                                    <label class="inline-flex cursor-pointer rounded-lg bg-[#DDEAF8] px-3 py-2 font-bold text-[#183C61]">
                                        Выбрать исходный файл и продолжить
                                        <input type="file" class="sr-only" :accept="record.mime" @change="resumeDeferredFile($event, record)">
                                    </label>
                                </div>
                                <button v-if="record.status === 'ready'" type="button" class="mt-2 rounded-lg bg-[#DDEAF8] px-3 py-2 font-bold text-[#183C61]" @click="attachReadyEvidence(record)">
                                    Прикрепить готовый файл
                                </button>
                            </div>
                            <p v-if="finalResult?.media?.state !== 'complete'" class="mt-4 rounded-xl bg-amber-50 p-3 text-xs text-amber-900">
                                Это архивная запись с неполной загрузкой. Если оригиналы сохранились, их можно добавить повторно. Уже полученные сервером части будут пропущены.
                            </p>
                            <div v-if="submitError" role="alert" class="mt-3 rounded-xl bg-[#F8DEDE] p-3 text-xs text-[#A83C3C]">{{ submitError }}</div>
                        </div>
                        <a v-if="finalResult?.media_review_url" :href="finalResult.media_review_url" class="block rounded-full bg-[#F5F5F5] p-3 text-center text-sm font-medium text-[#2A1F1A]">Открыть проверку материалов позже</a>
                        <a v-if="finalResult?.result_url" :href="finalResult.result_url" class="block w-full focus-primary rounded-full p-4 text-center text-sm font-semibold">Открыть результат</a>
                        <button v-if="testMode" type="button" class="block w-full focus-primary rounded-full p-4 text-center text-sm font-semibold" @click="startNewSandboxTest">Начать новый тест</button>
                        <button v-if="testMode" type="button" class="block w-full rounded-full bg-[#F5F5F5] p-4 text-center text-sm font-medium text-[#2A1F1A]" @click="exitTestMode">Вернуться к настоящим контролям</button>
                        <a v-else href="/checks" class="block w-full rounded-full bg-[#F5F5F5] p-3 text-center text-sm font-medium text-[#2A1F1A]">Все контроли</a>
                    </section>
                </template>
            </template>
        </div>
    </div>
</template>

<style scoped>
.focus-control, .focus-media-sheet { font-family: "Manrope", system-ui, sans-serif; -webkit-tap-highlight-color: transparent; }
.focus-control :is(button,input,textarea) { font-family: inherit; }
.focus-primary { background: radial-gradient(ellipse at 50% -22%, #78b3f5 0%, #b9dcfb 58%, #e6f4ff 100%); color: #183c61; }
.focus-primary:disabled { background: #eaeaea; color: #777; }
.focus-action-row .focus-primary--pending { background: #E4E4E4; color: #777; }
.focus-setup-invalid { box-shadow: inset 0 0 0 1px #C53B32; background: #FFF7F6; }
.focus-room-header { background: transparent; isolation: isolate; top: 0; padding-top: 12px; }
.focus-control article { transition: background-color 200ms ease, box-shadow 200ms ease; }
.focus-control .focus-question-invalid { background-color: #FCEDED; box-shadow: inset 0 0 0 1px #F0CACA; }
.focus-question-invalid button[aria-pressed=false] { background-color: white; }
@media(prefers-reduced-motion:reduce){.focus-control article{transition:none}}
.focus-control--questions > .focus-page-content { padding-top: 8px; }
:global(.tris-focus-shell:has(.focus-control--questions) > main) { margin-top: max(36px, env(safe-area-inset-top, 0px)); }
:global(body:not(:has(.tris-focus-shell)) .focus-control--questions) { padding-top: env(safe-area-inset-top, 0px); }
/* Mirrored Academy dock fade: soft tint and progressively masked blur, no flat panel. */
.focus-room-header::before,
.focus-room-header::after { content: ""; position: absolute; inset: 0 0 -12px; pointer-events: none; z-index: -1; }
.focus-room-header::after { background: linear-gradient(to top, transparent 0%, rgba(245,245,245,.76) 30%, #F5F5F5 68%); }
@supports ((backdrop-filter: blur(7px)) or (-webkit-backdrop-filter: blur(7px))) {
    .focus-room-header::before {
        backdrop-filter: blur(7px);
        -webkit-backdrop-filter: blur(7px);
        mask-image: linear-gradient(to top, transparent 0%, #000 68%);
        -webkit-mask-image: linear-gradient(to top, transparent 0%, #000 68%);
    }
}
.focus-room-header .focus-room-tabs { position: relative; z-index: 1; }
.focus-control .focus-room-title { font-size: 20px; font-weight: 600; line-height: 1.3; letter-spacing: -.02em; }
.focus-control .focus-question-title { font-size: 16px; font-weight: 600; line-height: 1.4; letter-spacing: -.02em; }
.focus-room-tabs { scrollbar-width: none; }
.focus-room-tabs::-webkit-scrollbar { display: none; }
.focus-control textarea.focus-comment,
.focus-control textarea.focus-comment:focus,
.focus-control textarea.focus-comment:focus-visible { border: 0; outline: none; box-shadow: none; background: transparent; -webkit-appearance: none; }
:global(.tris-focus-shell[data-bottom-fade]:has(.focus-control--setup)) { --tris-fade-color: #F5F5F5; background: #F5F5F5; }
:global(.tris-focus-shell:has(.focus-control--setup) > main) { background: #F5F5F5; }
:global(body:not(:has(.tris-focus-shell)):has(.focus-control--setup)) { background: #F5F5F5; }
:global(.tris-focus-shell[data-bottom-fade]:has(.focus-control--work)) { --tris-fade-color: #F5F5F5; background: #F5F5F5; }
:global(.tris-focus-shell:has(.focus-control--work) > main) { background: #F5F5F5; }
:global(body:not(:has(.tris-focus-shell)):has(.focus-control--work)) { background: #F5F5F5; }
/* Use the dock's real dimensions, with a fixed fallback for the standalone browser. */
.focus-action-row { position: fixed; z-index: 34; bottom: calc(var(--tris-dock-bottom, 12px) + var(--tris-dock-lift, 0px)); left: 50%; width: min(100%, 768px); transform: translateX(-50%); pointer-events: none; }
.focus-action-row .tris-page-actions-inner { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 0 12px; }
.focus-action-row .tris-page-actions-content { margin-left: auto; display: flex; align-items: center; pointer-events: auto; }
.focus-action-row :is(.tris-action-back,.tris-action-primary) { display: inline-flex; min-height: var(--tris-nav-height, 44px); align-items: center; justify-content: center; border-radius: 999px; padding: 0 16px; font-size: 14px; font-weight: 600; pointer-events: auto; }
.focus-action-row .tris-action-back { background: #f5f5f5; padding: 0; width: var(--tris-nav-cell,44px); }
.focus-action-row .focus-reset-action { flex: 0 0 var(--tris-nav-cell,44px); color: #777; }
.focus-action-row .focus-reset-action:disabled { opacity: .45; cursor: default; }
.focus-reset-dialog-enter-active,.focus-reset-dialog-leave-active{transition:opacity 180ms ease}
.focus-reset-dialog-enter-from,.focus-reset-dialog-leave-to{opacity:0}
@media(prefers-reduced-motion:reduce){.focus-reset-dialog-enter-active,.focus-reset-dialog-leave-active{transition:none}}
.focus-header-link:active { color: #2A1F1A; }
.focus-header-link:focus-visible { outline: 2px solid #317ab4; outline-offset: 3px; border-radius: 6px; }
.focus-header-link:disabled { opacity: .5; }
/* Native date picker, no secondary frame or overflow on narrow phones. */
.focus-date { min-height: 28px; }
.focus-date::-webkit-date-and-time-value { text-align: left; min-height: 1.4em; }
.focus-date::-webkit-calendar-picker-indicator { opacity: .6; margin: 0; padding: 0; }
</style>
