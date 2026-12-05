export type PacketDescriptor = {
    version: string; hash: string; key: string; iv: string; url: string; bytes: number; slotUrl: string;
};
export type PersonalizedPacket = PacketDescriptor & {
    order: number[];
    choices: Record<string, { options: number[]; matching: string[]; matrix: string[] }>;
};
const CACHE_NAME = 'toa-exam-packets-v1';
const memory = new Map<string, Uint8Array>();

export const supportsExamPackets = () => typeof window !== 'undefined' && window.isSecureContext
    && Boolean(globalThis.crypto?.subtle && globalThis.caches);
const hex = (bytes: ArrayBuffer) => [...new Uint8Array(bytes)].map(byte => byte.toString(16).padStart(2, '0')).join('');
const hashBytes = async (bytes: Uint8Array) => hex(await crypto.subtle.digest('SHA-256', bytes as BufferSource));
const unbase64 = (text: string) => Uint8Array.from(atob(text), char => char.charCodeAt(0));
function checkDescriptor(packet: PacketDescriptor) {
    if (!/^[a-f0-9]{64}$/.test(packet.hash) || !/^[a-f0-9]{64}$/.test(packet.version)
        || packet.url !== `/storage/exam-packets/v1/${packet.hash}.bin` || packet.bytes > 16 * 1024 * 1024) {
        throw new Error('Versi soal tidak valid.');
    }
}
const canceled = () => new DOMException('Persiapan dihentikan.', 'AbortError');
async function pause(ms: number, signal?: AbortSignal) {
    if (signal?.aborted) throw canceled();
    await new Promise<void>((resolve, reject) => {
        const abort = () => { clearTimeout(timer); reject(canceled()); };
        const timer = setTimeout(() => { signal?.removeEventListener('abort', abort); resolve(); }, ms);
        signal?.addEventListener('abort', abort, { once: true });
    });
}
function remember(hash: string, bytes: Uint8Array) {
    memory.set(hash, bytes);
    while (memory.size > 4) memory.delete(memory.keys().next().value!);
}
async function stored(packet: PacketDescriptor): Promise<Uint8Array | null> {
    if (memory.has(packet.hash)) return memory.get(packet.hash)!;
    try {
        const cache = await caches.open(CACHE_NAME);
        const response = await cache.match(packet.url);
        if (!response) return null;
        const bytes = new Uint8Array(await response.arrayBuffer());
        if (bytes.byteLength === packet.bytes && await hashBytes(bytes) === packet.hash) {
            remember(packet.hash, bytes);
            return bytes;
        }
        await cache.delete(packet.url);
    } catch { /* Storage restrictions do not prevent an exam. */ }
    return null;
}

export async function ensureExamPacket(packet: PacketDescriptor, signal?: AbortSignal, spread = false): Promise<Uint8Array> {
    checkDescriptor(packet);
    if (!supportsExamPackets()) throw new Error('Pemuatan biasa diperlukan.');
    const fetchOnce = async () => {
        if (signal?.aborted) throw canceled();
        const cached = await stored(packet);
        if (cached) return cached;
        if (spread) await pause(1500 + Math.random() * 6500, signal);
        const until = Date.now() + 60000;
        let lease: string | undefined;
        while (!lease) {
            if (signal?.aborted) throw canceled();
            try {
                const response = await window.axios.post(packet.slotUrl, { hash: packet.hash }, { signal, timeout: 10000 });
                lease = response.data.lease;
                if (typeof lease !== 'string' || !/^[a-f0-9-]{36}$/.test(lease)) throw new Error('Giliran persiapan tidak valid.');
            } catch (error) {
                const failure = error as { response?: { status?: number; headers?: Record<string, string> } };
                if (failure.response?.status !== 429 || Date.now() >= until) throw error;
                const seconds = Number(failure.response.headers?.['retry-after']) || 3;
                await pause(Math.min(10000, Math.max(1000, seconds * 1000)) + Math.random() * 2000, signal);
            }
        }
        const controller = new AbortController();
        const abort = () => controller.abort();
        signal?.addEventListener('abort', abort, { once: true });
        const timeout = setTimeout(abort, 20000);
        try {
            if (signal?.aborted) throw canceled();
            const response = await fetch(packet.url, { signal: controller.signal, cache: 'reload', credentials: 'same-origin' });
            if (!response.ok) throw new Error('Soal belum selesai disiapkan.');
            const bytes = new Uint8Array(await response.arrayBuffer());
            if (bytes.byteLength !== packet.bytes || await hashBytes(bytes) !== packet.hash) throw new Error('Berkas soal belum lengkap.');
            remember(packet.hash, bytes);
            try {
                const cache = await caches.open(CACHE_NAME);
                await cache.put(packet.url, new Response(bytes as BodyInit, { headers: { 'Content-Type': 'application/octet-stream', 'X-TOA-Saved': String(Date.now()) } }));
                for (const request of await cache.keys()) {
                    const entry = await cache.match(request);
                    if (Number(entry?.headers.get('X-TOA-Saved') ?? 0) < Date.now() - 14 * 86400000) await cache.delete(request);
                }
                const keys = await cache.keys();
                for (const request of keys.slice(0, Math.max(0, keys.length - 8))) await cache.delete(request);
            } catch { /* A full cache can fall back to memory without losing answers. */ }
            return bytes;
        } finally {
            clearTimeout(timeout);
            signal?.removeEventListener('abort', abort);
            void window.axios.delete(route('exam-packets.release', lease), { timeout: 5000 }).catch(() => {});
        }
    };
    // Different tabs on one computer share a single packet fill.
    if (!navigator.locks) return fetchOnce();
    const waiting = new AbortController();
    const abortWaiting = () => waiting.abort();
    signal?.addEventListener('abort', abortWaiting, { once: true });
    if (signal?.aborted) waiting.abort();
    const timeout = setTimeout(abortWaiting, 60000);
    try {
        return await navigator.locks.request(`toa-packet:${packet.hash}`, { signal: waiting.signal }, () => {
            clearTimeout(timeout);
            return fetchOnce();
        });
    } finally {
        clearTimeout(timeout);
        signal?.removeEventListener('abort', abortWaiting);
    }
}

type BaseQuestion = { id: number; numbered_options: boolean; options: { id: number; label: string }[];
    matching?: { right_items: { id: string }[] } | null; matrix?: { columns: { id: string }[] } | null; [key: string]: unknown };
export async function loadExamPacket(packet: PersonalizedPacket, responses: Record<number, unknown>, signal?: AbortSignal): Promise<BaseQuestion[]> {
    const bytes = await ensureExamPacket(packet, signal);
    const key = await crypto.subtle.importKey('raw', unbase64(packet.key), 'AES-GCM', false, ['decrypt']);
    const plaintext = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unbase64(packet.iv), additionalData: new TextEncoder().encode(packet.version), tagLength: 128 }, key, bytes as BufferSource);
    if (hex(await crypto.subtle.digest('SHA-256', plaintext)) !== packet.version) throw new Error('Versi soal tidak sesuai.');
    const decoded = JSON.parse(new TextDecoder().decode(plaintext));
    if (decoded.schema !== 1 || !Array.isArray(decoded.questions)) throw new Error('Format soal tidak valid.');
    return personalizePacket(decoded.questions, packet, responses);
}

export function personalizePacket(base: BaseQuestion[], packet: Pick<PersonalizedPacket, 'order' | 'choices'>, responses: Record<number, unknown>): BaseQuestion[] {
    const byId = new Map(base.map(question => [question.id, question]));
    const orderItems = <T extends { id: number | string }>(items: T[], ids: (number | string)[]) => {
        const indexed = new Map(items.map(item => [item.id, item]));
        if (ids.length !== items.length || new Set(ids).size !== ids.length || ids.some(id => !indexed.has(id))) throw new Error('Susunan soal tidak valid.');
        return ids.map(id => indexed.get(id)!);
    };
    if (packet.order.length !== base.length || new Set(packet.order).size !== base.length) throw new Error('Daftar soal tidak valid.');
    return packet.order.map((id, index) => {
        const source = byId.get(id), choices = packet.choices[id];
        if (!source || !choices) throw new Error('Soal tidak tersedia.');
        const row: BaseQuestion = JSON.parse(JSON.stringify(source));
        row.position = index + 1;
        row.response = responses[id] ?? null;
        row.options = orderItems(row.options, choices.options).map((option, i) => ({ ...option, label: row.numbered_options ? String(i + 1) : String.fromCharCode(65 + i) }));
        if (row.matching) row.matching.right_items = orderItems(row.matching.right_items, choices.matching);
        if (row.matrix) row.matrix.columns = orderItems(row.matrix.columns, choices.matrix);
        return row;
    });
}
