// User-facing errors for Focus and Planner mutations. Never expose raw transport errors.
export function actionErrorMessage(status, fallback, validation = null) {
    if (status === 401 || status === 419) return 'Сессия истекла. Откройте Академию заново и повторите действие.';
    if (status === 403) return 'У вас нет доступа к этому действию.';
    if (status === 404) return 'Данные изменились. Обновите страницу и повторите действие.';
    if (status === 409) return 'Данные изменились. Обновите страницу и повторите действие.';
    if (status === 429) return 'Слишком много запросов. Повторите немного позже.';
    if (status === 422 && validation && typeof validation === 'object') {
        const message = Object.values(validation).flat().find(value => typeof value === 'string' && value.trim());
        if (message) return message;
    }
    return fallback;
}

export function networkActionError(online, fallback) {
    return online === false ? 'Нет интернета. Подключитесь к сети и повторите действие.' : fallback;
}
