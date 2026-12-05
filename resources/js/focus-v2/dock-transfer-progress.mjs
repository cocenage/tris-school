// UI-only batch accounting. The server attachment acknowledgement, not
// transfer completion, adds completed bytes. Nothing here owns files or retries.
export function createDockTransferProgress() {
    const completed = new Map();
    return {
        reset() { completed.clear(); },
        complete(item) {
            if (item?.id) completed.set(item.id, Math.max(0, Number(item.file?.size) || 0));
        },
        read(items) {
            const outstanding = items.filter(item => ['queued', 'uploading', 'attaching', 'error'].includes(item.status));
            if (!outstanding.length) {
                completed.clear();
                return { count: 0, percent: 0 };
            }
            const activeIds = new Set(outstanding.map(item => item.id));
            const savedBytes = [...completed].reduce((sum, [id, size]) => sum + (activeIds.has(id) ? 0 : size), 0);
            let total = savedBytes, transferred = savedBytes;
            for (const item of outstanding) {
                const size = Math.max(0, Number(item.file?.size) || 0);
                const percent = Math.max(0, Math.min(100, Number(item.progress) || 0));
                total += size;
                transferred += size * percent / 100;
            }
            return { count: outstanding.length, percent: total > 0 ? Math.min(99, Math.round(100 * transferred / total)) : 0 };
        },
    };
}
