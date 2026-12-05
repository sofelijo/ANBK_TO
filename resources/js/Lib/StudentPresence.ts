// Only one heartbeat is in flight; tab visibility changes cannot bypass the interval.
export function startStudentPresence(attemptId?: string): () => void {
    let pending = false;
    let stopped = false;
    let nextAllowedAt = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;
    const heartbeat = async () => {
        if (pending || stopped) return;
        if (Date.now() < nextAllowedAt) return;
        if (timer !== undefined) clearTimeout(timer);
        if (document.visibilityState !== 'visible') {
            timer = setTimeout(() => void heartbeat(), 120000 + Math.floor(Math.random() * 15000));
            return;
        }
        nextAllowedAt = Date.now() + 120000 + Math.floor(Math.random() * 15000);
        pending = true;
        try {
            await window.axios.post(route('student.presence'), { attempt_id: attemptId ?? null }, { timeout: 10000 });
        } catch (error) {
            const status = (error as { response?: { status?: number } }).response?.status;
            if (status === 401 || status === 403 || status === 419) stopped = true;
        } finally { pending = false; }
        if (!stopped) timer = setTimeout(() => void heartbeat(), Math.max(0, nextAllowedAt - Date.now()));
    };
    const onVisibility = () => {
        if (document.visibilityState === 'visible') void heartbeat();
    };
    void heartbeat();
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
        stopped = true;
        if (timer !== undefined) clearTimeout(timer);
        document.removeEventListener('visibilitychange', onVisibility);
    };
}
