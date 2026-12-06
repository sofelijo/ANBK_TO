export type SubmissionReceipt = { accepted: true; public_id: string; received_at: string; status: 'processing' | 'submitted'; result_url: string };
export class SubmissionError extends Error {
    constructor(message: string, public retryable = false) { super(message); }
}
type Options = {
    send: () => Promise<unknown>;
    signal?: AbortSignal;
    waiting?: (attempt: number, delay: number) => void;
    sleep?: (delay: number) => Promise<void>;
    random?: () => number;
};
export const gradingPollDelay = (polls: number, random = Math.random) => Math.min(60000, 10000 + Math.floor(polls / 3) * 5000) + Math.floor(random() * 5000);
export type ResultAccessStatus = { status?: string; result_ready?: boolean; result_after_seconds?: number | null };
export const canOpenResult = (status: ResultAccessStatus) => status.status === 'submitted' && status.result_ready === true;
export const resultPollDelay = (status: ResultAccessStatus, polls: number, random = Math.random) => {
    const wait = status.result_after_seconds;
    if (status.status === 'submitted' && !status.result_ready && typeof wait === 'number' && Number.isFinite(wait) && wait > 0) {
        return Math.min(3600, Math.ceil(wait)) * 1000 + Math.floor(random() * 1500);
    }
    return gradingPollDelay(polls, random);
};
const pause = (delay: number, signal?: AbortSignal) => new Promise<void>((resolve, reject) => {
    const abort = () => { clearTimeout(timer); reject(new DOMException('Aborted', 'AbortError')); };
    const timer = setTimeout(() => { signal?.removeEventListener('abort', abort); resolve(); }, delay);
    signal?.addEventListener('abort', abort, { once: true });
    if (signal?.aborted) abort();
});
export async function submitWithRetry(publicId: string, options: Options): Promise<SubmissionReceipt> {
    for (let attempt = 0; ; attempt++) {
        options.signal?.throwIfAborted();
        try {
            const data = await options.send() as Partial<SubmissionReceipt> | null;
            options.signal?.throwIfAborted();
            if (!data || data.accepted !== true || data.public_id !== publicId || !data.received_at || !Number.isFinite(Date.parse(data.received_at)) || !['processing', 'submitted'].includes(data.status ?? '') || typeof data.result_url !== 'string') {
                throw new SubmissionError('Pengiriman belum terkonfirmasi. Cadangan jawaban tetap disimpan.');
            }
            return data as SubmissionReceipt;
        } catch (error) {
            options.signal?.throwIfAborted();
            const failure = error as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
            const status = failure.response?.status;
            const retryable = error instanceof SubmissionError ? error.retryable : !status || status === 408 || status === 429 || status >= 500;
            if (!retryable || attempt >= 5) {
                const message = failure.response?.data?.errors ? Object.values(failure.response.data.errors).flat()[0] : failure.response?.data?.message;
                throw new SubmissionError(message || (error instanceof SubmissionError ? error.message : 'Pengiriman belum berhasil. Cadangan tetap disimpan; coba kirim kembali.'), retryable);
            }
            const delay = Math.min(20000, 1000 * 2 ** attempt) + Math.floor((options.random ?? Math.random)() * 3000);
            options.waiting?.(attempt + 1, delay);
            await (options.sleep ? options.sleep(delay) : pause(delay, options.signal));
        }
    }
}
