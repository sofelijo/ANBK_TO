export type AnswerResponse = { option_ids?: number[]; text?: string; matches?: Record<string, string>; matrix_answers?: Record<string, string> };
export type QueuedAnswer = { question_id: number; expected_version: number; response: AnswerResponse };
type Responses = Record<number, AnswerResponse>;
type Versions = Record<number, number>;
export type QueueState = { status: 'saved' | 'queued' | 'saving' | 'retrying' | 'blocked'; pendingIds: number[]; savingIds: number[]; message?: string };
export class AnswerSaveError extends Error {
    retryable: boolean;
    constructor(message: string, retryable = true) { super(message); this.retryable = retryable; }
}
export type AnswerBackup = { format: 2; responses: Responses; acknowledged: Responses; versions: Versions; pending: QueuedAnswer[] | null; firstChangedAt?: number | null };
type Options = {
    send: (answers: QueuedAnswer[]) => Promise<Versions>;
    persist: (backup: AnswerBackup) => void;
    changed: (state: QueueState) => void;
    online?: () => boolean;
    delay?: number | (() => number);
    retryDelay?: (attempt: number) => number;
    batchSize?: number;
    thresholdDelay?: number;
};
const same = (a: AnswerResponse | undefined, b: AnswerResponse | undefined) => JSON.stringify(a ?? {}) === JSON.stringify(b ?? {});
const copy = <T>(value: T): T => JSON.parse(JSON.stringify(value));
const validResponse = (value: unknown): value is AnswerResponse => value !== null && typeof value === 'object' && !Array.isArray(value);

// One batch in flight. Failed batches are retried unchanged, before newer edits.
export class AnswerQueue {
    responses: Responses;
    private acknowledged: Responses;
    private versions: Versions;
    private dirty = new Set<number>();
    private pending: QueuedAnswer[] | null = null;
    private active: Promise<boolean> | null = null;
    private savingIds: number[] = [];
    private timer: ReturnType<typeof setTimeout> | null = null;
    private timerReason: 'delay' | 'threshold' | 'retry' | null = null;
    private firstChangedAt: number | null = null;
    private options: Options;
    private failures = 0;
    private blocked: string | undefined;
    private disposed = false;

    constructor(server: Responses, versions: Versions, options: Options, stored?: string | null) {
        this.responses = copy(server);
        this.acknowledged = copy(server);
        this.versions = Object.fromEntries(Object.keys(server).map((id) => [id, versions[Number(id)] ?? 0]));
        this.options = options;
        try {
            const parsed = stored ? JSON.parse(stored) : null;
            const modern = parsed?.format === 2;
            const local = modern ? parsed.responses : parsed;
            if (local && typeof local === 'object' && !Array.isArray(local)) {
                for (const [key, response] of Object.entries(local)) {
                    const id = Number(key);
                    if (!(id in server) || !validResponse(response)) continue;
                    // A clean browser copy must not overwrite changes made on another device.
                    if (modern && same(response, parsed.acknowledged?.[id])) continue;
                    if (same(response, server[id])) continue;
                    this.responses[id] = copy(response);
                    this.dirty.add(id);
                    if (modern && Number.isSafeInteger(parsed.versions?.[id]) && parsed.versions[id] >= 0) this.versions[id] = parsed.versions[id];
                }
                if (modern && Array.isArray(parsed.pending) && parsed.pending.length <= 100) {
                    const pending = parsed.pending.filter((item: QueuedAnswer) => item && item.question_id in server && Number.isSafeInteger(item.expected_version) && item.expected_version >= 0 && validResponse(item.response));
                    if (pending.length) this.pending = copy(pending);
                }
            }
            if (this.hasPending()) {
                this.firstChangedAt = modern && Number.isFinite(parsed.firstChangedAt) && parsed.firstChangedAt > 0
                    ? Math.min(Date.now(), parsed.firstChangedAt) : Date.now();
            }
        } catch { /* Invalid local data never changes the server answers. */ }
    }

    start() { this.disposed = false; this.persist(); this.publish(); this.schedule(); }
    update(id: number, response: AnswerResponse) {
        if (this.disposed || !(id in this.responses)) return;
        this.responses[id] = copy(response);
        if (same(response, this.acknowledged[id])) this.dirty.delete(id);
        else this.dirty.add(id);
        if (!this.hasPending()) this.firstChangedAt = null;
        else this.firstChangedAt ??= Date.now();
        this.persist();
        this.publish();
        this.schedule();
    }
    getVersions(): Versions { return { ...this.versions }; }
    hasPending(): boolean { return this.dirty.size > 0 || !!this.pending?.length; }
    getBackup(): AnswerBackup { return copy({ format: 2, responses: this.responses, acknowledged: this.acknowledged, versions: this.versions, pending: this.pending, firstChangedAt: this.firstChangedAt }); }
    dispose() { this.disposed = true; this.clearTimer(); }
    private persist() { this.options.persist(this.getBackup()); }
    private clearTimer() { if (this.timer !== null) clearTimeout(this.timer); this.timer = null; this.timerReason = null; }
    private publish(status?: QueueState['status'], message?: string) {
        if (this.disposed) return;
        const pendingIds = [...new Set([...this.dirty, ...(this.pending ?? []).map((item) => item.question_id)])];
        this.options.changed({ status: this.blocked ? 'blocked' : status ?? (this.savingIds.length ? 'saving' : pendingIds.length ? 'queued' : 'saved'), pendingIds, savingIds: [...this.savingIds], message: this.blocked ?? message });
    }
    private schedule(retry = false) {
        if (this.disposed || this.blocked || this.active) return;
        if (!this.hasPending()) { this.clearTimer(); return; }
        retry = retry || this.failures > 0 || this.pending !== null;
        const threshold = !retry && this.options.batchSize !== undefined && this.dirty.size >= this.options.batchSize;
        // A fifth distinct question may bring forward the timer, but edits never bypass retry backoff.
        if (this.timer !== null) {
            const reachedThreshold = threshold && this.timerReason === 'delay';
            const revertedThreshold = !threshold && this.timerReason === 'threshold';
            if (!reachedThreshold && !revertedThreshold) return;
            this.clearTimer();
        }
        const maxWait = typeof this.options.delay === 'function' ? this.options.delay() : this.options.delay ?? 1200 + Math.random() * 500;
        const delay = retry
            ? (this.options.retryDelay?.(this.failures) ?? Math.min(30000, 1000 * 2 ** Math.min(this.failures, 5)) + Math.random() * 1000)
            : threshold ? Math.max(0, this.options.thresholdDelay ?? 0) : Math.max(0, maxWait - (Date.now() - (this.firstChangedAt ?? Date.now())));
        this.timerReason = retry ? 'retry' : threshold ? 'threshold' : 'delay';
        this.timer = setTimeout(() => { this.timer = null; this.timerReason = null; void this.flush(false); }, delay);
    }
    async flush(drain = true): Promise<boolean> {
        this.clearTimer();
        if (this.disposed || this.blocked) return false;
        if (this.active) {
            const saved = await this.active;
            return drain && saved && this.hasPending() ? this.flush() : saved;
        }
        // Start on the next microtask so even an immediate transport failure has one active owner.
        this.active = Promise.resolve().then(async () => {
            while (this.hasPending() && !this.disposed) {
                if (this.options.online?.() === false) {
                    this.failures++;
                    this.publish('retrying', 'Koneksi terputus; jawaban menunggu dikirim ulang.');
                    return false;
                }
                this.pending ??= [...this.dirty].slice(0, 100).map((id) => ({ question_id: id, expected_version: this.versions[id] ?? 0, response: copy(this.responses[id]) }));
                const batch = this.pending;
                this.persist();
                this.savingIds = batch.map((item) => item.question_id);
                this.publish('saving');
                try {
                    const versions = await this.options.send(copy(batch));
                    this.savingIds = [];
                    if (this.disposed) return false;
                    if (!versions || typeof versions !== 'object') throw new AnswerSaveError('Balasan penyimpanan tidak valid.', false);
                    for (const item of batch) {
                        if (!Number.isSafeInteger(versions[item.question_id]) || versions[item.question_id] < item.expected_version) throw new AnswerSaveError('Balasan penyimpanan tidak valid.', false);
                    }
                    for (const item of batch) {
                        this.versions[item.question_id] = versions[item.question_id];
                        this.acknowledged[item.question_id] = copy(item.response);
                        if (same(this.responses[item.question_id], item.response)) this.dirty.delete(item.question_id);
                        else this.dirty.add(item.question_id);
                    }
                    this.pending = null;
                    this.failures = 0;
                    if (!this.hasPending()) this.firstChangedAt = null;
                    this.persist();
                    if (!drain) break;
                } catch (error) {
                    this.savingIds = [];
                    if (this.disposed) return false;
                    this.failures++;
                    const message = error instanceof Error ? error.message : 'Penyimpanan belum berhasil.';
                    if (error instanceof AnswerSaveError && !error.retryable) this.blocked = message;
                    this.persist();
                    this.publish('retrying', message);
                    return false;
                }
            }
            this.publish();
            return !this.disposed;
        });
        try { return await this.active; }
        finally { this.active = null; this.schedule(this.failures > 0); }
    }
}

export function hasUnconfirmedBackup(stored: string | null): boolean {
    if (!stored) return false;
    try {
        const backup = JSON.parse(stored);
        if (!backup || typeof backup !== 'object' || Array.isArray(backup)) return false;
        if (backup.format !== 2) return Object.values(backup).some((response) => validResponse(response) && Object.keys(response).length > 0);
        return !!backup.pending?.length || Object.entries(backup.responses ?? {}).some(([id, response]) => !same(response as AnswerResponse, backup.acknowledged?.[id]));
    } catch { return false; }
}

// Keep the existing maximum wait; only spread the short synchronization window.
export function finalAutosaveDelay(random = Math.random): number {
    return 1200 + Math.floor(random() * 801);
}
