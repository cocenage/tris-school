const fields = {
    'setup': 'данные контроля', 'setup.cleaner_id': 'сотрудник',
    'setup.apartment_id': 'квартира', 'setup.is_assigned': 'закрепление за квартирой',
    'setup.previous_cleaner': 'предыдущий сотрудник', 'setup.cleaning_date': 'дата уборки',
    'setup.inspection_date': 'дата проверки', 'setup.comment': 'комментарий',
    cleaner_id: 'сотрудник', apartment_id: 'квартира', cleaning_date: 'дата уборки',
    inspection_date: 'дата проверки', is_assigned: 'закрепление за квартирой',
    answers: 'ответы', questions: 'вопросы', control_id: 'шаблон контроля',
    run_id: 'идентификатор контроля', draft_id: 'черновик', expected_revision: 'версия черновика',
    schema_version: 'версия шаблона', test_mode: 'тестовый режим', file: 'файл',
    upload_id: 'идентификатор загрузки', original_name: 'имя файла', mime: 'формат файла',
    size: 'размер файла', room_index: 'комната', question_index: 'вопрос',
};
function fieldLabel(key) {
    if (fields[key]) return fields[key];
    const answer = /^answers\.(\d+)\.(\d+)/.exec(key);
    if (answer) return 'комната ' + (Number(answer[1]) + 1) + ', вопрос ' + (Number(answer[2]) + 1);
    return key.startsWith('answers.') ? 'ответы' : 'данные контроля';
}
const russian = value => typeof value === 'string' && /[А-Яа-яЁё]/.test(value);
export function focusErrorMessage(error, fallback = 'Не удалось выполнить действие. Повторите попытку.') {
    if (error?.name === 'AbortError') return 'Действие отменено.';
    if (error?.name === 'TimeoutError') return 'Сервер не ответил вовремя. Повторите попытку.';
    if (russian(error?.message)) return error.message;
    if (error instanceof TypeError || /failed to fetch|network error|load failed|networkerror/i.test(error?.message ?? '')) {
        return 'Нет связи с сервером. Проверьте интернет и повторите попытку.';
    }
    return fallback;
}
export function focusResponseError(status, data = {}, fallback) {
    let message;
    if (status === 401) message = 'Вход не подтверждён (401). Войдите снова. Не сбрасывайте контроль.';
    else if (status === 419) message = 'Токен страницы устарел (419). Откройте контроль заново. Не сбрасывайте черновик.';
    else if (status === 403) message = 'У вас нет доступа к этому действию.';
    else if (status === 422) {
        const [key, values] = Object.entries(data.errors ?? {})[0] ?? [];
        const original = Array.isArray(values) ? values[0] : values;
        if (russian(original)) message = original;
        else if (key) {
            const label = fieldLabel(key);
            if (/required|must be present/i.test(original ?? '')) message = 'Заполните поле «' + label + '».';
            else if (/invalid|selected|exists/i.test(original ?? '')) message = 'Недопустимое значение: «' + label + '». Выберите заново.';
            else if (/after or equal|after_or_equal/i.test(original ?? '')) message = 'Дата проверки не может быть раньше уборки.';
            else if (/max|greater|less|between/i.test(original ?? '')) message = 'Значение поля «' + label + '» выходит за допустимые пределы.';
            else message = 'Проверьте поле «' + label + '».';
        } else message = russian(data.message) ? data.message : 'Проверьте заполненные данные контроля.';
    } else if (status >= 500) message = 'Ошибка на сервере (' + status + '). Повторите попытку. Если ошибка сохраняется, обратитесь к администратору.';
    else if (russian(data.message)) message = data.message;
    else if (status === 409) message = 'Черновик изменился. Не сбрасывайте контроль; проверьте восстановление данных.';
    else if (status === 404) message = 'Контроль или запрошенные данные не найдены.';
    else if (status === 429) message = 'Слишком много запросов. Повторите чуть позже.';
    else if (status === 413) message = 'Файл слишком большой.';
    else message = fallback || 'Сервер отклонил запрос (' + status + ').';
    const error = new Error(message);
    error.status = status;
    error.code = data.error;
    error.fields = data.errors ?? {};
    return error;
}
