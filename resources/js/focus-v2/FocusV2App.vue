<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import FocusSearchSelect from './FocusSearchSelect.vue';
import { focusErrorMessage, focusResponseError } from './errors.js';
import FocusMediaViewer from './FocusMediaViewer.vue';
import FocusVideoThumb from './FocusVideoThumb.vue';
import { allowedFocusFile, canRetryFocusFile, focusFileMime, focusMediaRequest, isTransientFocusUploadError, transferFocusFile } from './media-upload';
import { cacheFocusPhoto, canCacheFocusMedia, chooseLocalRecovery, createLocalRecoveryQueue, deleteLocalRecovery, forgetCachedFocusPhoto, readCachedFocusPhotos, readLocalRecovery, recoveryScope, writeLocalRecovery } from './local-recovery';

const props = defineProps({
    bootstrapUrl: { type: String, required: true },
    draftUrl: { type: String, required: true },
    resetUrl: { type: String, default: '' },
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
const blockedQuestion = ref(null);
const highlightedReviewQuestion = ref(null);
const submitting = ref(false);
const resetting = ref(false);
const submitError = ref('');
const finalResult = ref(null);
const uploads = ref([]);
const interruptedUploads = ref([]);
const viewerRole = ref('');
const viewerId = ref(null);
const testMode = ref(false);
const pickerFor = ref(null);
// Only the rebuilt Android DEV shell advertises this native picker.
// Browsers, Telegram and older APKs keep the working web attachment sheet.
const nativeMediaPicker = Boolean(window.Capacitor?.isNativePlatform?.() && window.Capacitor?.isPluginAvailable?.('TrisMediaPicker'));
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
    void queueLocalWrite({
        type: 'write',
        record: {
            scope: recoveryKey,
            saved_at: Date.now(),
            run_id: run.value.id,
            draft_id: run.value.draft_id,
            base_revision: run.value.revision,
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
function restoreLocalVersion() {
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
    void restoreCachedPhotos();
}
const busyUploads = computed(() => uploads.value.some(item => ['queued', 'uploading', 'attaching', 'error'].includes(item.status)));
let activeTransfers = 0;
let attachInFlight = false;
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
const canSubmitMedia = computed(() => outstandingMedia.value === 0);
const currentMediaTransfers = computed(() => uploads.value.filter(item =>
    ['queued', 'uploading', 'attaching'].includes(item.status)));
const failedMediaTransfers = computed(() => uploads.value.filter(item => item.status === 'error'));
const mediaTransferProgress = computed(() => {
    const pending = currentMediaTransfers.value;
    const totalBytes = pending.reduce((sum, item) => sum + (item.file?.size || 0), 0);
    if (totalBytes === 0) return 0;
    return Math.min(100, Math.round(pending.reduce((sum, item) =>
        sum + (item.file?.size || 0) * (item.progress || 0) / 100, 0) * 100 / totalBytes));
});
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

const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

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
        response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                ...(options.body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf } : {}),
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

async function initialize() {
    // The same component can switch between real and test runs.
    // Never retain draft revisions, recovery prompts or old-run timers.
    clearTimeout(timer);
    timer = null;
    changeSerial = 0;
    acknowledgedSerial = 0;
    uncertainSnapshot = null;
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
    uploads.value = [];
    try {
        if (props.reviewStatusUrl) {
            finalResult.value = await fetchJson(props.reviewStatusUrl);
            stage.value = 'done';
            state.value = 'synced';
            return;
        }
        const data = await fetchJson(props.bootstrapUrl);
        viewerRole.value = data.viewer?.role ?? '';
        viewerId.value = data.viewer?.id ?? null;
        interruptedUploads.value = data.pending_uploads ?? [];
        control.value = data.control;
        run.value = data.run;
        rooms.value = data.rooms ?? [];
        people.value = data.people ?? [];
        apartments.value = data.apartments ?? [];
        setup.value = data.setup ?? {};
        answers.value = data.answers ?? [];
        media.value = data.media ?? [];
        if (data.run?.schema_conflict) {
            state.value = 'conflict';
            syncError.value = 'Шаблон контроля изменился. Нажмите «Сбросить контроль», чтобы начать заново. Старый черновик сохранится отдельно.';
        } else {
            state.value = 'idle';
            recoveryKey = recoveryScope(data.viewer?.id, data.control?.id, data.control?.schema_version);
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
        if (recoveryKey && !recoveryMode.value && !data.run?.schema_conflict) {
            await autoAttachReadyDraftFiles();
            await restoreCachedPhotos();
        }
    } catch (error) {
        loadError.value = focusErrorMessage(error, 'Не удалось загрузить контроль.');
    } finally {
        loading.value = false;
    }
}

async function restoreCachedPhotos() {
    if (!recoveryKey || recoveryMode.value || !run.value || recoveringPhotos.value) return;
    recoveringPhotos.value = true;
    try {
        const cached = await readCachedFocusPhotos(recoveryKey);
        for (const saved of cached) {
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
            const file = new File([saved.blob], saved.name, { type: saved.mime });
            if (allowedFocusFile(file)) continue;
            uploads.value.push({
                id: saved.upload_id, file, room: saved.room, question: saved.question,
                record: record || null, status: 'queued', progress: 0, error: '',
                info: null, controller: null, preview_url: URL.createObjectURL(file),
                cached: true,
            });
        }
        pumpTransfers();
    } catch (error) {
        cacheWarning.value = 'Не удалось прочитать локальные фото или видео. Выберите исходные файлы повторно.';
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
    galleryViewer.value = { room, question, index };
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
        try {
            // New or resumed test draft comes from the same authenticated
            // backend, but lives in state=sandbox, never in real controls.
            const data = await fetchJson(props.bootstrapUrl + '?test_mode=1');
            if (!data.test_mode || data.viewer?.role !== 'admin') {
                throw new Error('Сервер не подтвердил безопасный тестовый режим.');
            }
            cleanupPreviews();
            testMode.value = true;
            uploads.value = [];
            pickerFor.value = null;
            mediaError.value = '';
            cacheWarning.value = '';
            control.value = data.control;
            rooms.value = data.rooms;
            people.value = data.people ?? [];
            apartments.value = data.apartments ?? [];
            setup.value = data.setup;
            answers.value = data.answers;
            media.value = data.media;
            interruptedUploads.value = data.pending_uploads ?? [];
            run.value = data.run;
            recoveryKey = recoveryScope(data.viewer.id, data.control.id, data.control.schema_version) + ':sandbox';
            changeSerial = 0;
            acknowledgedSerial = 0;
            uncertainSnapshot = null;
            clearTimeout(timer);
            finalResult.value = null;
            state.value = data.run?.schema_conflict ? 'conflict' : 'synced';
            syncError.value = data.run?.schema_conflict ? 'Тестовый шаблон изменился. Завершите старый тест отдельно.' : '';
            stage.value = 'setup';
            if (!data.run?.schema_conflict) {
                await autoAttachReadyDraftFiles();
                await restoreCachedPhotos();
                if (!data.run?.draft_id) touch();
            }
        } catch (error) {
            syncError.value = focusErrorMessage(error, 'Не удалось открыть серверный тестовый режим.');
        }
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
    await initialize(); // Restore the real server-owned draft, never test values.
}
async function startNewSandboxTest() {
    if (!testMode.value || stage.value !== 'done' || submitting.value || busyUploads.value) return;
    finalResult.value = null;
    await initialize();
    if (!loadError.value) await choosePerson('__test__');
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
        mediaError.value = 'Не все файлы совпали с прерванными загрузками. Выберите оригиналы с тем же названием, размером и форматом.';
    }
}
async function autoAttachReadyDraftFiles() {
    // A "ready" upload already exists in full on the server. Avoid forcing
    // supervisors to search for an original file or press Attach by hand
    // after reopening Telegram. Serialize attachment revision updates.
    for (const record of [...interruptedUploads.value]) {
        if (!canEdit.value) return;
        if (record.status === 'ready') await attachReadyDraft(record);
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
        if (!(await ensureSynced())) throw new Error('Не удалось сохранить ответы.');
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

const reviewCleanerName = computed(() => testMode.value || setup.value.cleaner_id === '__test__'
    ? 'Тестовый сотрудник'
    : people.value.find(person => String(person.id) === String(setup.value.cleaner_id))?.name || 'Не выбран');
const reviewApartmentName = computed(() => apartments.value
    .find(apartment => String(apartment.id) === String(setup.value.apartment_id))?.name || 'Не выбрана');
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
    await nextTick();
    document.getElementById('focus-question-' + finding.roomIndex + '-' + finding.questionIndex)
        ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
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

    inFlight = (async () => {
        try {
            const result = await fetchJson(props.draftUrl, {
                method: 'POST',
                body: JSON.stringify(body),
            });
            run.value = { ...run.value, ...result.run };
            uncertainSnapshot = null;
            acknowledgedSerial = Math.max(acknowledgedSerial, serial);
            state.value = changeSerial === acknowledgedSerial ? 'synced' : 'dirty';
            syncError.value = '';
            settleLocalSnapshot();
            return true;
        } catch (error) {
            // Retry the identical body before sending any newer edits. The backend
            // detects a lost acknowledgement and returns the original revision.
            uncertainSnapshot = error.status === 422 ? null : { body, serial };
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
    clearTimeout(timer);
    for (let attempt = 0; attempt < 5; attempt++) {
        const ok = await flush();
        if (!ok) return false;
        if (changeSerial === acknowledgedSerial && !inFlight) return true;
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
        void nextTick(() => document.querySelector('[data-focus-setup-error]')?.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' }));
        return;
    }
    if (!rooms.value.length) {
        syncError.value = 'В шаблоне контроля нет комнат. Обратитесь к администратору.';
        return;
    }
    setupAttempted.value = false;
    goRoom(0);
}

function goRoom(index) {
    if (index >= 0 && index < rooms.value.length) {
        activeRoom.value = index;
        blockedQuestion.value = null;
        highlightedReviewQuestion.value = null;
        stage.value = 'questions';
        scrollFocusTop();
    }
}

function nextRoom() {
    if (activeRoom.value + 1 < rooms.value.length) {
        goRoom(activeRoom.value + 1);
        return;
    }
    openReview();
}

function openReview() {
    const missing = firstMissing();
    if (missing) {
        goRoom(missing.roomIndex);
        blockedQuestion.value = missing.questionIndex;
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


async function submitControl() {
    if (submitting.value || stage.value !== 'review' || !canEdit.value) return;
    const missing = firstMissing();
    if (missing) {
        goRoom(missing.roomIndex);
        blockedQuestion.value = missing.questionIndex;
        return;
    }
    submitting.value = true;
    submitError.value = '';
    try {
         if (!canSubmitMedia.value) {
            throw new Error('Дождитесь загрузки всех фото и видео. Ошибочные файлы повторите или отмените. При восстановлении выберите исходные файлы.');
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
            }),
        });
        if (!result.submitted || (!testMode.value && !result.result_url)
            || (testMode.value && !result.test_mode)) {
            throw new Error('Сервер не подтвердил завершение проверки.');
        }
        finalResult.value = result;
        stage.value = 'done';
        state.value = 'synced';
        if (recoveryKey) void queueLocalWrite({ type: 'delete', scope: recoveryKey });
    } catch (error) {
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
        if (error.status === 409 && error.code !== 'submission_in_progress') {
            state.value = 'conflict';
        }
    } finally {
        submitting.value = false;
    }
}

async function resetControl() {
    if (!props.resetUrl || !run.value || testMode.value || stage.value === 'done' || resetting.value) return;
    if (busyUploads.value || recoveringPhotos.value || attachInFlight || inFlight || submitting.value || uncertainSnapshot) {
        syncError.value = 'Дождитесь сохранения или отмените загрузки перед сбросом.';
        return;
    }
    const resetIdentity = run.value.schema_conflict ? run.value.reset_identity : {
        run_id: run.value.id,
        draft_id: run.value.draft_id,
        expected_revision: run.value.revision,
    };
    if (!resetIdentity) {
        syncError.value = 'Обновите страницу, чтобы получить данные старого черновика.';
        return;
    }
    const confirmation = run.value.schema_conflict
        ? 'Шаблон контроля изменился. Начать заново? Старый черновик и его материалы останутся в архивном состоянии.'
        : 'Сбросить контроль? Все ответы и материалы текущего черновика будут убраны.';
    if (!window.confirm(confirmation)) return;

    resetting.value = true;
    clearTimeout(timer);
    timer = null;
    try {
        await fetchJson(props.resetUrl, {
            method: 'POST',
            body: JSON.stringify({
                control_id: control.value.id,
                ...resetIdentity,
            }),
        });
        if (recoveryKey) {
            await queueLocalWrite({ type: 'delete', scope: recoveryKey });
            for (const photo of await readCachedFocusPhotos(recoveryKey)) {
                if (photo.run_id === run.value.id || photo.run_id === recoveryRecord.value?.run_id) {
                    await forgetCachedFocusPhoto(recoveryKey, photo.upload_id);
                }
            }
        }
        finalResult.value = null;
        syncError.value = '';
        setupAttempted.value = false;
        await initialize();
        scrollFocusTop('smooth');
    } catch (error) {
        syncError.value = focusErrorMessage(error, 'Не удалось сбросить контроль.');
    } finally {
        resetting.value = false;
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

async function addFiles(event, room, question) {
    const selected = Array.from(event.target.files ?? []);
    event.target.value = '';
    pickerFor.value = null;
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
    if (selected.length && !run.value?.draft_id) {
        touch();
        if (!(await ensureSynced()) || !run.value?.draft_id) {
            mediaError.value = 'Нет связи с сервером. Сначала сохраните черновик, затем добавьте файл.';
            return false;
        }
    }
    let accepted = 0;
    let reserved = mediaCountAt(room, question);
    for (const original of selected) {
        const mime = focusFileMime(original);
        const file = original.type ? original : new File([original], original.name, { type: mime });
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
        });
        const queued = uploads.value[uploads.value.length - 1];
        if (canCacheFocusMedia(file)) {
            queued.cachePending = true;
            queued.cachePromise = cacheFocusPhoto({
                scope: recoveryKey, uploadId: id, runId: run.value.id,
                file, room, question,
            }).then(() => {
                queued.cached = true;
            }).catch(() => {
                cacheWarning.value = 'Не удалось сохранить резервную копию на устройстве. Не закрывайте Telegram до подтверждения загрузки.';
            }).finally(() => {
                queued.cachePending = false;
            });
        } else if (mime.startsWith('video/')) {
            cacheWarning.value = 'Большое видео нельзя безопасно хранить в памяти Telegram. Дождитесь сохранения на сервере или сохраните исходник для восстановления.';
        }
        reserved++;
        accepted++;
    }
    pumpTransfers();
    return accepted > 0;
}

function pumpTransfers() {
    if (!connectionOnline.value) return;
    while (activeTransfers < 2 && (canEdit.value || stage.value === 'done')) {
        const next = uploads.value.find(item => item.status === 'queued');
        if (!next) break;
        next.status = 'uploading';
        activeTransfers++;
        void sendOne(next).finally(() => {
            activeTransfers--;
            pumpTransfers();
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
        if (item.cachePromise) await item.cachePromise;
        if (controller.signal.aborted) return;
        // Before completion, the draft must be saved. Afterwards, transfers
        // resume against their original registered upload ID and result.
        if (!finalResult.value) {
            if (!run.value?.draft_id) touch();
            if (!(await ensureSynced())) throw new Error('Сначала сохраните ответы. Затем повторите загрузку.');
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
            if (!finalResult.value && !(await ensureSynced())) {
                throw new Error('Ответы не сохранены. Повторите прикрепление.');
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
        if (item.cached && recoveryKey) {
            try {
                await forgetCachedFocusPhoto(recoveryKey, item.id);
            } catch (_) {
                // The next bootstrap detects the already-attached upload ID
                // and clears its stale local copy without sending it again.
            }
        }
        if (item.preview_url) URL.revokeObjectURL(item.preview_url);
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
        if (error.status === 409 && item.progress === 100) {
            syncError.value = 'Не удалось прикрепить файл из-за изменения черновика. Проверьте ответы перед повтором.';
        }
    }
}

function retryFile(item) {
    if (!canRetryFocusFile(item, canEdit.value, finalResult.value?.response_id)) return;
    item.status = 'queued';
    item.error = '';
    item.retryHint = '';
    item.retryable = false;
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
    item.controller?.abort();
    item.status = 'cancelled';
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
    uploads.value.forEach(item => { if (item.preview_url) URL.revokeObjectURL(item.preview_url); });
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
function togglePicker(room, question) {
    const key = pickerKey(room, question);
    if (nativeMediaPicker) {
        const input = document.getElementById('focus-native-gallery-' + room + '-' + question);
        if (input && !input.disabled) input.click();
        return;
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
    }
}
function warnBeforeUnload(event) {
    if (submitting.value || busyUploads.value || state.value === 'dirty' || state.value === 'saving' || state.value === 'error') {
        event.preventDefault();
        event.returnValue = '';
    }
}

onMounted(() => {
    window.addEventListener('beforeunload', warnBeforeUnload);
    window.addEventListener('online', handleNetworkUpdate);
    window.addEventListener('offline', handleNetworkUpdate);
    void initialize();
});
onBeforeUnmount(() => {
    closePhotoCapture();
    closeBatchPreview();
    closeLightbox();
    closeVideoLightbox();
    galleryViewer.value = null;
    cleanupPreviews();
    clearTimeout(timer);
    window.removeEventListener('beforeunload', warnBeforeUnload);
    window.removeEventListener('online', handleNetworkUpdate);
    window.removeEventListener('offline', handleNetworkUpdate);
});
</script>

<template>
    <div class="focus-control min-h-full text-[#2A1F1A]" :class="stage === 'setup' ? 'focus-control--setup bg-[#F5F5F5]' : 'bg-white'">
        <div v-if="photoCapture" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/85 p-3 sm:items-center"
            role="dialog" aria-modal="true" :aria-label="photoCapture.kind === 'video' ? 'Подтвердить видео' : 'Подтвердить фотографию'" @keydown.esc="closePhotoCapture">
            <div class="w-full max-w-lg overflow-hidden rounded-3xl bg-white shadow-2xl">
                <div class="flex items-center justify-between p-4">
                    <h2 class="text-lg font-semibold">{{ photoCapture.kind === 'video' ? 'Оставляем видео?' : 'Оставляем снимок?' }}</h2>
                    <button type="button" :disabled="photoCapture.saving" class="rounded-full p-2 text-slate-600"
                        aria-label="Закрыть предпросмотр" @click="closePhotoCapture">✕</button>
                </div>
                <div class="flex max-h-[56vh] min-h-48 items-center justify-center bg-slate-950">
                    <video v-if="photoCapture.kind === 'video'" :src="photoCapture.preview_url" controls playsinline preload="metadata"
                        class="max-h-[56vh] w-full object-contain" aria-label="Предпросмотр видео до отправки"></video>
                    <img v-else :src="photoCapture.preview_url" alt="Новое фото перед отправкой"
                        class="max-h-[56vh] w-full object-contain">
                </div>
                <div class="space-y-3 p-4">
                    <p v-if="photoCapture.replaceUploadId" class="rounded-lg bg-blue-50 p-2 text-xs font-semibold text-blue-800">
                        Старый файл останется в контроле, пока новый не будет полностью сохранён на сервере.
                    </p>
                    <p class="text-xs text-slate-600">{{ photoCapture.kind === 'video'
                        ? 'Проверьте ролик. После подтверждения он появится в вопросе, а загрузка продолжится, пока Telegram открыт.'
                        : 'Фото появится в вопросе сразу после подтверждения. Сохранение на сервер продолжится автоматически.' }}</p>
                    <p v-if="mediaError" class="rounded-xl bg-red-50 p-3 text-sm text-red-700" role="alert">{{ mediaError }}</p>
                    <div class="grid grid-cols-2 gap-3">
                        <button type="button" :disabled="photoCapture.saving"
                            class="min-h-12 rounded-2xl bg-slate-100 px-3 text-sm font-semibold text-slate-800 disabled:opacity-50"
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
            <div class="flex w-full max-w-lg flex-col overflow-hidden rounded-3xl bg-white text-slate-900 shadow-2xl"
                style="max-height: 92dvh">
                <header class="flex items-center justify-between gap-3 p-4">
                    <div>
                        <h2 class="text-lg font-bold">Выбранные фото и видео</h2>
                        <p class="text-xs text-slate-500">{{ batchPreview.items.length }} файлов · сначала проверьте их</p>
                    </div>
                    <button type="button" class="grid size-11 place-items-center rounded-full bg-slate-100"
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
                        :class="batchPreview.index === i ? 'border-blue-600' : 'border-slate-200'"
                        :aria-label="'Посмотреть выбранный файл ' + (i + 1)" @click="batchPreview.index = i">
                        <img v-if="item.mime.startsWith('image/')" :src="item.url" alt="" class="size-full object-cover">
                        <span v-else class="grid size-full place-items-center bg-slate-900 text-2xl text-white">▶</span>
                    </button>
                </div>
                <div class="space-y-3 px-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                    <p class="text-xs text-slate-600">Файлы начнут загружаться только после подтверждения. Можно убрать лишние.</p>
                    <p v-if="mediaError" class="rounded-xl bg-red-50 p-2 text-xs text-red-700" role="alert">{{ mediaError }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" :disabled="batchPreview.saving" class="min-h-12 rounded-xl bg-slate-100 px-2 text-sm font-semibold"
                            @click="dropBatchFile(batchPreviewActive?.id)">Убрать файл</button>
                        <button type="button" :disabled="batchPreview.saving || !batchPreview.items.length"
                            class="min-h-12 focus-primary rounded-full px-2 text-sm font-semibold disabled:opacity-50"
                            @click="confirmBatch">{{ batchPreview.saving ? 'Сохраняем…' : 'Добавить ' + batchPreview.items.length }}</button>
                    </div>
                </div>
            </div>
        </div>
        <FocusMediaViewer v-if="galleryViewer && galleryItems.length" :items="galleryItems"
            :initial-index="galleryViewer.index" :can-remove="canEdit"
            @close="galleryViewer = null" @remove="removeGalleryItem" />
        <div class="mx-auto max-w-2xl px-5 pb-20 pt-[42px] sm:px-6">
            <header class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-[32px] leading-tight font-semibold tracking-[-0.045em]">Контроль</h1>
                    <p v-if="stage === 'questions'" class="mt-1 text-[14px] text-[#777]">{{ reviewApartmentName }} · {{ reviewCleanerName }}</p>
                </div>
                <button v-if="resetUrl && run && !testMode && stage !== 'done' && !loading && !loadError"
                    type="button" :disabled="resetting || busyUploads || submitting || recoveringPhotos || state === 'saving'"
                    class="ml-auto rounded-full px-3 py-2 text-xs font-medium text-[#555] disabled:opacity-50" :class="stage === 'setup' ? 'bg-white' : 'bg-[#F5F5F5]'"
                    @click="resetControl">{{ resetting ? 'Сброс…' : 'Сбросить контроль' }}</button>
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
                <p class="font-bold text-red-700">{{ loadError }}</p>
                <button type="button" class="mt-3 rounded-xl bg-blue-600 px-4 py-2 font-semibold text-white" @click="initialize">Повторить</button>
            </div>

            <template v-else>
                <div v-if="stage === 'questions' || outstandingMedia > 0 || state !== 'idle'" class="sticky top-0 z-20 space-y-2 bg-white"
                    :class="stage === 'questions' || outstandingMedia > 0 ? 'mb-3 px-1 py-2' : 'h-0'">
                    <span v-if="state !== 'idle'" class="sr-only" role="status" aria-live="polite">{{ statusLabel }}</span>
                    <div v-if="outstandingMedia > 0" class="space-y-2" role="status" aria-live="polite">
                        <div class="flex items-start justify-between gap-2 text-xs">
                            <span class="font-semibold" :class="failedMediaTransfers.length ? 'text-red-800' : 'text-blue-800'">
                                {{ failedMediaTransfers.length
                                    ? 'Ошибка: ' + failedMediaTransfers.length + ' ' + fileCountLabel(failedMediaTransfers.length)
                                    : currentMediaTransfers.length
                                        ? 'Сохраняем фото и видео · ' + currentMediaTransfers.length + ' ' + fileCountLabel(currentMediaTransfers.length)
                                        : 'Требуется восстановить материалы' }}
                            </span>
                            <span v-if="currentMediaTransfers.length" class="shrink-0 tabular-nums font-bold text-blue-800">{{ mediaTransferProgress }}%</span>
                        </div>
                        <div v-if="currentMediaTransfers.length" class="h-1.5 overflow-hidden rounded-full bg-blue-100"
                            role="progressbar" aria-label="Передача фото и видео" :aria-valuenow="mediaTransferProgress" aria-valuemin="0" aria-valuemax="100">
                            <div class="h-full rounded-full bg-blue-600 transition-[width] duration-200" :style="{ width: mediaTransferProgress + '%' }"></div>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] leading-tight text-slate-600">
                                {{ failedMediaTransfers.length
                                    ? 'Повторите ошибочные файлы или удалите их из очереди. Ответы сохранены отдельно.'
                                    : currentMediaTransfers.length
                                        ? 'Можете отвечать дальше. Не закрывайте Telegram до подтверждения загрузки.'
                                        : 'Откройте восстановление файлов ниже. Отправка пока недоступна.' }}
                            </p>
                            <button v-if="failedMediaTransfers.length" type="button" class="shrink-0 rounded-lg bg-blue-600 px-3 py-2 text-xs font-semibold text-white"
                                @click="retryFailedFiles">Повторить</button>
                        </div>
                    </div>
                    <section v-if="stage === 'questions'" class="pt-2 pb-1">
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <strong class="text-sm">Заполнено {{ completedRequired }} из {{ totalRequired }}</strong>
                            <span class="text-xs text-slate-500">{{ rooms.length }} комнат</span>
                        </div>
                        <div class="h-1 overflow-hidden rounded-full bg-[#EEEEEE]" role="progressbar" :aria-valuenow="completedRequired" :aria-valuemax="totalRequired" aria-valuemin="0">
                            <div class="h-full rounded-full bg-[#2A1F1A] transition-[width]" :style="{ width: (totalRequired ? completedRequired / totalRequired * 100 : 100) + '%' }"></div>
                        </div>
                        <nav class="mt-3 flex gap-1.5 overflow-x-auto pb-1" aria-label="Комнаты">
                            <button v-for="(room, index) in rooms" :key="index" type="button" class="shrink-0 rounded-full px-3 py-2.5 text-sm font-medium" :class="activeRoom === index ? 'bg-[#2A1F1A] text-white' : 'bg-[#F5F5F5] text-[#777777]'" :aria-current="activeRoom === index ? 'step' : undefined" @click="goRoom(index)">
                                {{ room.title || 'Комната ' + (index + 1) }} · {{ roomCompleted(index) }}/{{ roomRequired(index) }}
                            </button>
                        </nav>
                    </section>
                </div>

                <p v-if="testMode && stage !== 'done'" class="mb-4 text-xs text-[#8B6B38]" role="status">Тестовый контроль · без статистики</p>
                <div v-if="!connectionOnline && stage !== 'done'"
                    class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950"
                    role="status" aria-live="polite">
                    <strong>Нет интернета</strong>
                    <p class="mt-1">Продолжайте отвечать. Локальная копия создаётся, если браузер разрешает хранение. Файлы и ответы считаются сохранёнными только после подтверждения сервера.</p>
                </div>
                <div v-if="!localStorageAvailable && stage !== 'done'" role="status" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                    Локальное восстановление недоступно в этом браузере. Дождитесь статуса «Сохранено» перед закрытием Telegram.
                </div>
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
                            rows="8" class="mt-2 w-full rounded-lg border border-slate-200 p-2 font-mono text-xs"></textarea>
                    </details>
                    <p v-if="recoveryError" role="alert" class="mt-2 font-semibold text-red-700">{{ recoveryError }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button v-if="recoveryMode === 'safe'" type="button" :disabled="recoveryBusy"
                            class="rounded-xl bg-blue-600 px-4 py-3 font-bold text-white disabled:opacity-50"
                            @click="restoreLocalVersion">Восстановить локальные ответы</button>
                        <button type="button" :disabled="recoveryBusy" class="rounded-xl border border-amber-300 bg-white px-4 py-3 font-bold disabled:opacity-50"
                            @click="keepServerVersion">Оставить серверную версию</button>
                    </div>
                </section>
                <section v-if="recoveryNeedingInput.length" class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" role="alert">
                    <h2 class="font-bold">Восстановим материалы · {{ recoveryNeedingInput.length }}</h2>
                    <p class="mt-2">Снимки уже есть на сервере частично или полностью, но им нужно завершить сохранение. Выберите исходные файлы, если автоматическое восстановление не сработало.</p>
                    <label v-if="interruptedUploads.some(item => item.status === 'pending')" class="mt-3 inline-flex cursor-pointer rounded-xl bg-blue-700 px-4 py-3 font-semibold text-white">
                        Выбрать исходные фото и видео
                        <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm" class="sr-only" @change="resumeDraftFiles">
                    </label>
                    <div v-for="record in recoveryNeedingInput" :key="record.upload_id" class="mt-3 flex items-center justify-between gap-2 rounded-lg bg-white p-3">
                        <span class="min-w-0 truncate text-xs font-semibold">{{ record.original_name }} · {{ record.status === 'ready' ? 'Получено сервером' : 'Нужно продолжить' }}</span>
                        <button v-if="record.status === 'ready'" type="button" class="shrink-0 rounded-lg bg-blue-50 px-3 py-2 text-xs font-bold text-blue-800" @click="attachReadyDraft(record)">Прикрепить</button>
                    </div>
                </section>
                <div v-if="mediaError" class="mb-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ mediaError }}</div>
                <div v-if="cacheWarning && outstandingMedia > 0"
                    class="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900" role="status">{{ cacheWarning }}</div>

                <div v-if="syncError" role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ syncError }}
                    <p v-if="state === 'conflict'" class="mt-2 font-semibold">Не перезагружайте страницу, если есть несохранённые ответы. Для восстановления сначала разберите конфликт черновика.</p>
                    <button v-if="state === 'error' && canEdit" type="button" class="mt-2 rounded-full bg-white px-3 py-2 text-xs font-semibold text-[#2A1F1A]" @click="flush">Повторить сохранение</button>
                </div>

                <template v-if="stage === 'setup'">
                    <section class="rounded-[24px] bg-white px-1 py-1" aria-label="Данные контроля">
                        <FocusSearchSelect id="focus-apartment" :items="apartments" :model-value="setup.apartment_id"
                            label="Квартира" placeholder="Выбрать квартиру" kind="apartment" :error="setupAttempted ? setupProblems.apartment : ''" :disabled="!canEdit || setupSwitching" @select="chooseApartment" />
                        <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                        <FocusSearchSelect id="focus-cleaner" :items="peopleOptions" :model-value="setup.cleaner_id"
                            label="Сотрудник" placeholder="Выбрать сотрудника" :error="setupAttempted ? setupProblems.cleaner : ''" :disabled="!canEdit || setupSwitching" @select="selectSetupPerson" />
                        <div class="mx-3 h-px bg-[#EEEEEE]" aria-hidden="true"></div>
                        <div class="grid grid-cols-2 divide-x divide-[#EEEEEE]">
                            <label class="relative min-w-0 rounded-[16px] px-3 py-3" :class="{ 'focus-setup-invalid': setupAttempted && setupProblems.cleaning }" :data-focus-setup-error="setupAttempted && setupProblems.cleaning ? '' : undefined">
                                <span class="block text-[12px] leading-5" :class="setupAttempted && setupProblems.cleaning ? 'text-[#C53B32]' : 'text-[#777]'">{{ setupAttempted && setupProblems.cleaning ? 'Укажите дату' : 'Уборка' }}</span>
                                <input v-model="setup.cleaning_date" aria-label="Дата уборки" :aria-invalid="Boolean(setupAttempted && setupProblems.cleaning)" type="date" :disabled="!canEdit || setupSwitching" class="focus-date mt-1 min-w-0 w-full border-0 bg-transparent p-0 text-[15px] font-medium text-[#2A1F1A] focus:ring-0" @change="touch">
                            </label>
                            <label class="relative min-w-0 rounded-[16px] px-3 py-3" :class="{ 'focus-setup-invalid': setupAttempted && setupProblems.inspection }" :data-focus-setup-error="setupAttempted && setupProblems.inspection ? '' : undefined">
                                <span class="block text-[12px] leading-5" :class="setupAttempted && setupProblems.inspection ? 'text-[#C53B32]' : 'text-[#777]'">{{ setupAttempted && setupProblems.inspection ? (setup.inspection_date ? 'Раньше уборки' : 'Укажите дату') : 'Проверка' }}</span>
                                <input v-model="setup.inspection_date" aria-label="Дата проверки" :aria-invalid="Boolean(setupAttempted && setupProblems.inspection)" :aria-describedby="setupAttempted && setupProblems.inspection ? 'focus-inspection-error' : undefined" type="date" :disabled="!canEdit || setupSwitching" class="focus-date mt-1 min-w-0 w-full border-0 bg-transparent p-0 text-[15px] font-medium text-[#2A1F1A] focus:ring-0" @change="touch">
                                <span v-if="setupAttempted && setupProblems.inspection" id="focus-inspection-error" class="sr-only">{{ setupProblems.inspection }}</span>
                            </label>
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
                                placeholder="Не указан" compact :disabled="!canEdit || setupSwitching" @select="choosePreviousCleaner" />
                        </div>
                    </section>
                    <div class="tris-page-actions focus-action-row" data-tris-page-actions>
                        <div class="tris-page-actions-inner">
                            <a href="/checks" class="tris-action-back" aria-label="Назад"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg></a>
                            <div class="tris-page-actions-content">
                                <button type="button" :disabled="!canEdit || setupSwitching" class="tris-action-primary focus-primary" :class="{ 'focus-primary--pending': Object.keys(setupProblems).length > 0 }" @click="startQuestions">{{ setupSwitching ? 'Открываем…' : 'Далее' }}</button>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else-if="stage === 'questions'">


                    <div class="mb-4 flex items-start justify-between gap-2 px-1">
                        <h2 class="text-xl font-semibold">{{ currentRoom.title }}</h2>
                        <span class="whitespace-nowrap text-xs font-semibold text-slate-500">{{ activeRoom + 1 }}/{{ rooms.length }}</span>
                    </div>

                    <div class="space-y-4">
                        <article v-for="(question, questionIndex) in currentRoom.items" :id="'focus-question-' + activeRoom + '-' + questionIndex"
                            :key="activeRoom + '-' + questionIndex" class="scroll-mt-48 rounded-[24px] bg-[#F5F5F5] px-3.5 py-3"
                            :class="blockedQuestion === questionIndex ? 'ring-2 ring-red-400' : highlightedReviewQuestion === questionIndex ? 'ring-2 ring-blue-200' : ''">
                            <div class="space-y-1 px-1">
                                <h3 class="text-[16px] font-semibold leading-[1.4] tracking-[-0.012em]">{{ question.question || 'Вопрос' }}</h3>
                                <span v-if="currentRoom.is_optional || question.is_optional" class="block text-xs text-[#858585]">Необязательно</span>
                            </div>
                            <p v-if="blockedQuestion === questionIndex" class="mt-2 text-xs font-semibold text-red-600">Нужно ответить на этот вопрос.</p>
                            <img v-if="question.question_image_url" :src="question.question_image_url" alt="" class="mt-3 max-h-48 rounded-xl object-contain">

                            <div v-if="['options', 'both'].includes(question.answer_type ?? 'options')" class="mt-3 grid gap-1">
                                <button v-for="(option, optionIndex) in question.answer_options_scored ?? []" :key="optionIndex" type="button" :disabled="!canEdit" :aria-pressed="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex)"
                                    class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] leading-[1.4] disabled:opacity-50"
                                    :class="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex) ? (isNegative(question, optionValue(option, optionIndex)) ? 'bg-[#F5E7CA]' : Number(option.points ?? 0) > 0 ? 'bg-[#DDEFE2]' : 'bg-[#E4E4E4]') : 'bg-transparent'"
                                    @click="changeAnswer(activeRoom, questionIndex, optionValue(option, optionIndex))">
                                    <span class="grid size-[18px] shrink-0 place-items-center rounded-full border-[1.5px]" aria-hidden="true"
                                        :class="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex) ? (isNegative(question, optionValue(option, optionIndex)) ? 'border-[#AA8347] bg-[#AA8347] text-white' : Number(option.points ?? 0) > 0 ? 'border-[#518061] bg-[#518061] text-white' : 'border-[#777] bg-[#777] text-white') : 'border-[#C8C8C8]'">
                                        <span v-if="answers[activeRoom][questionIndex].selected === optionValue(option, optionIndex)" class="text-xs">✓</span>
                                    </span>
                                    <span class="min-w-0 flex-1 break-words">{{ option.label ?? option.value }}</span>
                                </button>
                            </div>




                            <div class="mt-2 border-t border-[#E4E4E4] pt-2">
                                <div v-if="visibleMediaAt(activeRoom, questionIndex).length" class="mb-2">
                                    <button v-if="visibleMediaAt(activeRoom, questionIndex).length > 4 && visibleMediaAt(activeRoom, questionIndex).every(item => item.kind === 'saved')" type="button"
                                        class="mb-2 flex w-full items-center justify-between px-1 py-1 text-xs text-[#777777]"
                                        :aria-expanded="!albumCollapsed(activeRoom, questionIndex)" @click="toggleAlbum(activeRoom, questionIndex)">
                                        <span>{{ mediaCountAt(activeRoom, questionIndex) }} из 12</span><span>{{ albumCollapsed(activeRoom, questionIndex) ? 'Показать все' : 'Свернуть' }}</span>
                                    </button>
                                    <div class="grid gap-1" :class="albumCollapsed(activeRoom, questionIndex) ? 'grid-cols-4' : 'grid-cols-3'">
                                    <div v-for="(item, mediaIndex) in visibleMediaAt(activeRoom, questionIndex)" :key="item.key"
                                        v-show="!albumCollapsed(activeRoom, questionIndex) || mediaIndex < 3"
                                        class="min-w-0 overflow-hidden rounded-xl bg-[#EAEAEA]">
                                        <button v-if="item.url && !mediaIsVideo(item)" type="button"
                                            class="relative block aspect-square w-full overflow-hidden bg-slate-200"
                                            :aria-label="'Открыть фото ' + (item.name || '')" @click="openGallery(activeRoom, questionIndex, item)">
                                            <img v-if="!item.source.previewFailed" :src="item.url" :alt="item.name || 'Фото'"
                                                class="size-full object-cover" loading="lazy" @error="item.source.previewFailed = true">
                                            <span v-else class="grid size-full place-items-center p-2 text-center text-xs font-semibold text-slate-600">
                                                {{ ['image/heic','image/heif'].includes(item.mime) ? 'Фото HEIC' : 'Предпросмотр недоступен' }}
                                            </span>
                                            <span v-if="item.kind === 'upload'"
                                                class="absolute inset-x-0 bottom-0 bg-slate-950/75 p-1.5 text-center text-[11px] font-semibold text-white">
                                                {{ item.status === 'error' ? 'Ошибка загрузки' : item.status === 'queued' ? (item.source.cached ? 'На устройстве' : 'В очереди') : item.status === 'attaching' ? 'Сохраняем на сервере' : 'Загружаем ' + item.progress + '%' }}
                                            </span>
                                            <span v-else class="absolute bottom-1 right-1 rounded-full bg-emerald-600 px-1.5 py-0.5 text-[10px] font-bold text-white">✓</span>
                                        </button>
                                        <button v-else-if="item.url && mediaIsVideo(item)"
                                            type="button" class="relative flex aspect-square w-full items-center justify-center overflow-hidden bg-slate-900"
                                            :aria-label="'Просмотреть видео ' + (item.name || '')"
                                            @click="openGallery(activeRoom, questionIndex, item)">
                                            <FocusVideoThumb :src="item.url" :name="item.name || 'Видео'" />
                                            <span class="relative z-10 grid size-12 place-items-center rounded-full bg-black/60 text-2xl text-white">▶</span>
                                            <span v-if="item.kind === 'upload'" class="absolute bottom-1 inset-x-1 rounded-lg bg-slate-950/75 py-1 text-[11px] font-semibold text-white">
                                                {{ item.status === 'error' ? 'Ошибка загрузки' : item.status === 'attaching' ? 'Сохраняем на сервере' : 'Загрузка ' + item.progress + '%' }}
                                            </span>
                                        </button>
                                        <div v-else class="grid aspect-square place-items-center bg-slate-200 p-2 text-center text-xs font-medium text-slate-600">
                                            {{ mediaIsVideo(item) ? 'Видео' : 'Фото' }} · требуется восстановление
                                        </div>
                                        <div v-if="item.kind === 'upload'" class="px-1.5 py-2 text-center text-[11px]">
                                            <div v-if="item.status === 'uploading'" class="mb-1.5 h-1 overflow-hidden rounded-full bg-slate-300">
                                                <div class="h-full bg-blue-600" :style="{ width: item.progress + '%' }"></div>
                                            </div>
                                            <p v-if="item.source.retryHint" class="mb-1 break-words text-amber-800" role="status">{{ item.source.retryHint }}</p>
                                            <p v-if="item.source.error" class="break-words text-red-700" role="alert">{{ item.source.error }}</p>
                                            <button v-if="item.status === 'error'" type="button" class="rounded-lg bg-blue-600 px-2 py-1.5 font-semibold text-white"
                                                @click="retryFile(item.source)">Повторить</button>
                                            <button v-if="['queued', 'uploading', 'error'].includes(item.status)" type="button"
                                                class="ml-1 rounded-lg px-2 py-1.5 font-semibold text-slate-700"
                                                @click="cancelFile(item.source)">Убрать</button>
                                        </div>
                                        <div v-else-if="item.kind === 'saved' && !albumCollapsed(activeRoom, questionIndex)" class="flex flex-wrap items-center justify-center gap-1 p-1.5 text-center">
                                            <label v-if="item.source.upload_id && canEdit && mediaCountAt(activeRoom, questionIndex) < 12"
                                                class="cursor-pointer rounded-lg bg-blue-50 px-2 py-1.5 text-[11px] font-semibold text-blue-700">
                                                Заменить
                                                <input type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm"
                                                    class="sr-only" :disabled="!canEdit"
                                                    @change="beginSavedReplacement($event, activeRoom, questionIndex, item.source)">
                                            </label>
                                            <button v-if="testMode || item.source.upload_id" type="button"
                                                class="rounded-lg px-2 py-1.5 text-[11px] font-semibold text-slate-600"
                                                @click="removeSavedMedia(activeRoom, questionIndex, item.source)">Удалить</button>
                                            <span v-else class="text-[11px] text-emerald-700">Сохранено</span>
                                        </div>
                                    </div>
                                    <button v-if="albumCollapsed(activeRoom, questionIndex)" type="button" class="grid aspect-square place-items-center rounded-xl bg-[#777D79] text-xl font-semibold text-white"
                                        :aria-label="'Показать все вложения: ' + visibleMediaAt(activeRoom, questionIndex).length" @click="toggleAlbum(activeRoom, questionIndex)">+{{ visibleMediaAt(activeRoom, questionIndex).length - 3 }}</button>
                                    </div>
                                </div>
                                <div class="flex items-end justify-between gap-2">
                                    <label class="block min-w-0 flex-1 text-xs text-[#777777]">
                                        <span class="sr-only">{{ question.answer_type === 'text' ? 'Ответ' : question.custom_answer_label || 'Комментарий к ответу' }}</span>
                                        <textarea v-model="answers[activeRoom][questionIndex].custom" :disabled="!canEdit" rows="1" maxlength="2000"
                                            :placeholder="question.answer_type === 'text' ? 'Написать ответ…' : question.custom_answer_label || 'Комментарий к ответу…'"
                                            class="block min-h-11 w-full resize-none rounded-xl border-0 bg-transparent px-1 py-3 text-[16px] leading-5 text-[#2A1F1A] placeholder:text-[#858585] focus:ring-0" style="field-sizing: content; max-height: 12rem" @input="touch"></textarea>
                                    </label>
                                    <div class="relative shrink-0">
                                        <button type="button" :disabled="!canEdit || mediaCountAt(activeRoom, questionIndex) >= 12"
                                            class="grid size-11 place-items-center rounded-full bg-white text-[#2A1F1A] disabled:opacity-40" aria-label="Добавить"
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
                                    <input v-if="nativeMediaPicker" :id="'focus-native-gallery-' + activeRoom + '-' + questionIndex"
                                        type="file" multiple
                                        :accept="'application/x-tris-gallery-' + Math.max(1, 12 - mediaCountAt(activeRoom, questionIndex)) + ',image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm'"
                                        class="sr-only" :disabled="!canEdit || mediaCountAt(activeRoom, questionIndex) >= 12"
                                        @change="addFiles($event, activeRoom, questionIndex)">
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

                                <p v-if="!testMode && visibleMediaAt(activeRoom, questionIndex).some(item => item.kind === 'upload')"
                                    class="mt-2 text-xs text-slate-500">
                                    Можно перейти к следующему вопросу. Отправка контроля станет доступна после сохранения файлов.
                                </p>
                            </div>
                        </article>
                    </div>

                    <div class="tris-page-actions focus-action-row" data-tris-page-actions>
                        <div class="tris-page-actions-inner">
                            <button type="button" class="tris-action-back" aria-label="Назад" @click="activeRoom === 0 ? (stage = 'setup', scrollFocusTop()) : goRoom(activeRoom - 1)"><svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg></button>
                            <div class="tris-page-actions-content">
                                <button type="button" class="tris-action-primary focus-primary" @click="nextRoom">{{ activeRoom === rooms.length - 1 ? 'К сводке' : 'Далее' }}</button>
                            </div>
                        </div>
                    </div>
                </template>

                <template v-else-if="stage === 'review'">
                    <section class="space-y-5 bg-white">
                        <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Перед отправкой</p>
                        <h2 class="text-xl font-semibold">Проверьте данные контроля</h2>
                        <div class="space-y-3 rounded-[22px] bg-[#F5F5F5] p-4 text-sm">
                            <div class="flex items-start justify-between gap-3">
                                <span class="text-slate-500">Квартира</span><strong class="max-w-[65%] text-right">{{ reviewApartmentName }}</strong>
                            </div>
                            <div class="flex items-start justify-between gap-3">
                                <span class="text-slate-500">Сотрудник</span><strong class="max-w-[65%] text-right">{{ reviewCleanerName }}</strong>
                            </div>
                            <div v-if="setup.previous_cleaner" class="flex items-start justify-between gap-3">
                                <span class="text-slate-500">Предыдущий сотрудник</span><strong class="max-w-[65%] text-right">{{ setup.previous_cleaner }}</strong>
                            </div>
                            <div class="flex items-start justify-between gap-3">
                                <span class="text-slate-500">Уборка / проверка</span>
                                <strong class="text-right">{{ setup.cleaning_date || '—' }} / {{ setup.inspection_date || '—' }}</strong>
                            </div>
                        </div>
                        <div v-if="setup.comment?.trim()" class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <h3 class="mb-2 text-sm font-bold">Комментарий к проверке</h3>
                            <p class="whitespace-pre-wrap break-words text-sm text-slate-700">{{ setup.comment }}</p>
                        </div>
                        <div class="grid grid-cols-3 gap-2 text-center text-xs">
                            <div class="rounded-2xl bg-[#F5F5F5] p-3"><strong class="block text-xl text-[#2A1F1A]">{{ completedRequired }}/{{ totalRequired }}</strong>Ответы</div>
                            <div class="rounded-2xl bg-[#F5F5F5] p-3"><strong class="block text-xl text-[#2A1F1A]">{{ reviewFindings.length }}</strong>Замечания</div>
                            <div class="rounded-2xl bg-[#F5F5F5] p-3"><strong class="block text-xl text-[#2A1F1A]">{{ reviewMediaStats.total }}</strong>Медиа</div>
                        </div>
                        <p class="text-xs text-slate-500">
                            Фото: {{ reviewMediaStats.photos }} · Видео: {{ reviewMediaStats.videos }} ·
                            {{ canSubmitMedia ? 'Все вложения подтверждены сервером' : 'Ожидается сохранение: ' + reviewMediaStats.waiting }}
                        </p>
                        <div v-if="reviewFindings.length" class="space-y-2">
                            <h3 class="text-sm font-bold">Замечания — проверьте перед отправкой</h3>
                            <button v-for="finding in reviewFindings" :key="finding.key" type="button"
                                class="flex min-h-14 w-full items-center justify-between gap-3 rounded-2xl bg-[#FFF2DC] p-3 text-left"
                                :aria-label="'Открыть замечание ' + finding.title"
                                @click="openReviewFinding(finding)">
                                <span class="min-w-0">
                                    <span class="block text-xs text-amber-800">{{ finding.roomTitle }} · {{ finding.answer }}</span>
                                    <strong class="mt-1 block text-sm text-slate-900">{{ finding.title }}</strong>
                                    <span class="text-xs text-slate-600">Вложений: {{ finding.mediaCount }}</span>
                                </span>
                                <span class="shrink-0 text-lg text-blue-700" aria-hidden="true">›</span>
                            </button>
                        </div>
                        <p v-else class="text-sm text-emerald-700">По выбранным ответам замечаний нет.</p>
                        <details class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <summary class="cursor-pointer text-sm font-bold">Все комнаты · {{ rooms.length }}</summary>
                            <div v-for="(room, index) in rooms" :key="index"
                                class="flex items-center justify-between border-b border-slate-100 py-3 last:border-b-0">
                                <span class="text-sm font-semibold">{{ room.title }}</span>
                                <span class="text-sm font-bold text-blue-700">{{ roomCompleted(index) }}/{{ roomRequired(index) }}</span>
                            </div>
                        </details>
                        <div v-if="!canSubmitMedia" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="alert">
                            Остались файлы без подтверждения · {{ outstandingMedia }}. Дождитесь завершения загрузки, повторите ошибочные файлы или восстановите их после закрытия Telegram. До этого отправка недоступна.
                        </div>
                        <p v-else-if="testMode" class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                            Тест проходит настоящий серверный цикл, но не попадает в рабочие результаты, статистику, награды и Telegram.
                        </p>
                        <div v-if="submitError" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
                            {{ submitError }}
                        </div>
                        <button type="button" :disabled="!canEdit || submitting || !canSubmitMedia" class="w-full focus-primary rounded-full p-4 text-sm font-semibold disabled:opacity-50" @click="submitControl">
                            {{ submitting ? 'Завершаем…' : testMode ? 'Завершить тест без статистики' : 'Отправить контроль' }}
                        </button>
                        <button type="button" :disabled="submitting" class="w-full rounded-full bg-[#F5F5F5] p-3 text-sm font-medium disabled:opacity-50" @click="goRoom(rooms.length - 1)">Вернуться к вопросам</button>
                    </section>
                </template>
                <template v-else-if="stage === 'done'">
                    <section class="space-y-5 bg-white" aria-live="polite">
                        <div class="text-3xl" aria-hidden="true">✓</div>
                        <h2 class="text-xl font-semibold text-emerald-800">{{ testMode ? 'Тест завершён' : 'Контроль завершён' }}</h2>
                        <p v-if="testMode" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
                            Тест завершён на сервере. Фото и видео сохранены отдельно, без рабочего контроля, статистики, наград и уведомлений Telegram.
                        </p>
                        <p v-else-if="finalResult?.media?.state === 'complete'" class="text-sm text-slate-600">Ответы и оценка сохранены. Фото и видео подтверждены сервером.</p>
                        <p v-else class="text-sm text-amber-900">Это ранее завершённый контроль. Материалы требуют восстановления.</p>
                        <div class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <p class="text-sm text-slate-600">Оценка уборки</p>
                            <p class="mt-1 text-[40px] leading-tight font-semibold tracking-[-0.045em]">{{ finalResult?.score_percent }}%</p>
                            <p class="mt-1 text-sm text-[#777]">{{ finalResult?.total_points }} / {{ finalResult?.max_points }} баллов</p>
                            <p class="mt-2 text-sm font-bold" :class="finalResult?.result_zone === 'green' ? 'text-emerald-700' : finalResult?.result_zone === 'red' ? 'text-red-700' : 'text-amber-700'">
                                {{ finalResult?.result_zone === 'green' ? 'Зелёная зона' : finalResult?.result_zone === 'red' ? 'Красная зона' : 'Жёлтая зона' }}
                            </p>
                            <p v-if="finalResult?.result_zone_reason" class="mt-1 text-xs text-slate-500">{{ finalResult.result_zone_reason }}</p>
                        </div>
                        <div v-if="!testMode" class="rounded-[22px] bg-[#F5F5F5] p-4">
                            <div class="flex items-center justify-between gap-3">
                                <h3 class="text-base font-bold">Фото и видео</h3>
                                <button type="button" class="rounded-xl bg-blue-50 px-3 py-2 text-xs font-bold text-blue-700" @click="refreshMediaReview">Обновить</button>
                            </div>
                            <p v-if="finalResult?.media?.state === 'complete'" class="mt-2 text-sm font-bold text-emerald-700">✓ Все зарегистрированные материалы получены.</p>
                            <p v-else-if="finalResult?.media?.state === 'awaiting_media'" class="mt-2 text-sm font-bold text-amber-800">⏳ Контроль завершён · Ожидаются материалы.</p>
                            <p v-else-if="finalResult?.media?.state === 'needs_review'" class="mt-2 text-sm font-bold text-red-700">⚠ Материалы требуют проверки: есть отменённые загрузки.</p>
                            <div class="mt-3 grid grid-cols-3 gap-2 text-center text-xs">
                                <div class="rounded-xl bg-emerald-50 p-2"><strong class="block text-lg">{{ finalResult?.media?.attached ?? 0 }}</strong>Прикреплено</div>
                                <div class="rounded-xl bg-amber-50 p-2"><strong class="block text-lg">{{ (finalResult?.media?.pending ?? 0) + (finalResult?.media?.ready_to_attach ?? 0) }}</strong>Ожидается</div>
                                <div class="rounded-xl bg-red-50 p-2"><strong class="block text-lg">{{ finalResult?.media?.cancelled ?? 0 }}</strong>Отменено</div>
                            </div>
                            <p v-if="!finalResult?.media?.total" class="mt-3 text-xs text-slate-500">Новых загрузок нет. Вложения из черновика сохранены вместе с результатом.</p>
                            <label v-if="(finalResult?.media?.pending ?? 0) > 0" class="mt-3 inline-flex cursor-pointer rounded-xl bg-blue-50 px-4 py-3 text-xs font-bold text-blue-700">
                                Возобновить сразу несколько фото и видео
                                <input type="file" multiple accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm" class="sr-only" @change="resumeDeferredFiles">
                            </label>
                            <div v-for="record in finalResult?.media?.uploads ?? []" :key="record.upload_id" class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="truncate font-bold">{{ record.original_name }}</p>
                                        <p class="text-slate-500">{{ record.mime.startsWith('video/') ? 'Видео' : 'Фото' }} · {{ Math.ceil(record.size / 1024) }} КБ · Комната {{ record.room_index + 1 }}, вопрос {{ record.question_index + 1 }}</p>
                                    </div>
                                    <span class="shrink-0 font-semibold" :class="record.status === 'attached' ? 'text-emerald-700' : record.status === 'cancelled' ? 'text-red-700' : 'text-amber-800'">
                                        {{ record.status === 'attached' ? 'Сохранено' : record.status === 'cancelled' ? 'Не получено' : record.status === 'ready' ? 'Нужно прикрепить' : 'Ожидает загрузки' }}
                                    </span>
                                </div>
                                <div v-if="uploads.some(item => item.id === record.upload_id && ['queued','uploading','attaching'].includes(item.status))" class="mt-2 text-blue-700">
                                    Загружается · {{ uploads.find(item => item.id === record.upload_id)?.progress ?? 0 }}%
                                </div>
                                <div v-if="uploads.some(item => item.id === record.upload_id && item.status === 'error')" class="mt-2 space-y-2 text-red-700" role="alert">
                                    <p>{{ uploads.find(item => item.id === record.upload_id)?.error }}</p>
                                    <button type="button"
                                        class="rounded-lg bg-blue-600 px-3 py-2 font-bold text-white"
                                        @click="retryFile(uploads.find(item => item.id === record.upload_id))">
                                        Повторить загрузку
                                    </button>
                                </div>
                                <div v-if="record.status === 'pending'" class="mt-2">
                                    <label class="inline-flex cursor-pointer rounded-lg bg-blue-50 px-3 py-2 font-bold text-blue-700">
                                        Выбрать исходный файл и продолжить
                                        <input type="file" class="sr-only" :accept="record.mime" @change="resumeDeferredFile($event, record)">
                                    </label>
                                </div>
                                <button v-if="record.status === 'ready'" type="button" class="mt-2 rounded-lg bg-blue-50 px-3 py-2 font-bold text-blue-700" @click="attachReadyEvidence(record)">
                                    Прикрепить готовый файл
                                </button>
                            </div>
                            <p v-if="finalResult?.media?.state !== 'complete'" class="mt-4 rounded-xl bg-amber-50 p-3 text-xs text-amber-900">
                                Передача продолжается, пока открыта эта страница. После закрытия Telegram откройте проверку материалов снова и выберите те же фото/видео: ранее полученные сервером части будут пропущены. Исходные файлы остаются на вашем устройстве.
                            </p>
                            <div v-if="submitError" role="alert" class="mt-3 rounded-xl bg-red-50 p-3 text-xs text-red-700">{{ submitError }}</div>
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
.focus-control, .focus-media-sheet { font-family: "Manrope", "Akt", sans-serif; -webkit-tap-highlight-color: transparent; }
.focus-control :is(button,input,textarea) { font-family: inherit; }
.focus-primary { background: radial-gradient(ellipse at 50% -22%, #78b3f5 0%, #b9dcfb 58%, #e6f4ff 100%); color: #183c61; }
.focus-primary:disabled { background: #eaeaea; color: #777; }
.focus-action-row .focus-primary--pending { background: #E4E4E4; color: #777; }
.focus-setup-invalid { box-shadow: inset 0 0 0 1px #C53B32; background: #FFF7F6; }
:global(.tris-focus-shell[data-bottom-fade]:has(.focus-control--setup)) { --tris-fade-color: #F5F5F5; background: #F5F5F5; }
:global(.tris-focus-shell:has(.focus-control--setup) > main) { background: #F5F5F5; }
:global(body:not(:has(.tris-focus-shell)):has(.focus-control--setup)) { background: #F5F5F5; }
/* Use the dock's real dimensions, with a fixed fallback for the standalone browser. */
.focus-action-row { position: fixed; z-index: 34; bottom: calc(var(--tris-dock-bottom, 12px) + var(--tris-dock-lift, 0px)); left: 50%; width: min(100%, 768px); transform: translateX(-50%); pointer-events: none; }
.focus-action-row .tris-page-actions-inner { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 0 12px; }
.focus-action-row .tris-page-actions-content { margin-left: auto; display: flex; align-items: center; pointer-events: auto; }
.focus-action-row :is(.tris-action-back,.tris-action-primary) { display: inline-flex; min-height: var(--tris-nav-height, 44px); align-items: center; justify-content: center; border-radius: 999px; padding: 0 16px; font-size: 14px; font-weight: 600; pointer-events: auto; }
.focus-action-row .tris-action-back { background: #f5f5f5; padding: 0; width: var(--tris-nav-cell,44px); }
/* Native date picker, no secondary frame or overflow on narrow phones. */
.focus-date { min-height: 28px; }
.focus-date::-webkit-date-and-time-value { text-align: left; min-height: 1.4em; }
.focus-date::-webkit-calendar-picker-indicator { opacity: .6; margin: 0; padding: 0; }
</style>
