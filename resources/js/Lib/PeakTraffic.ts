export type PeakTrafficWindow = { startsAt: string; endsAt: string };
export type PeakTrafficPolicy = { serverNow: string; windows: PeakTrafficWindow[] };

// Anchor the browser's schedule to server time, including browsers with a wrong clock.
export function createPeakTrafficClock(initialPolicy: PeakTrafficPolicy | null, clientNow = Date.now()) {
    let policy = initialPolicy;
    let offset = policy ? Date.parse(policy.serverNow) - clientNow : 0;
    const updatePolicy = (next: PeakTrafficPolicy | null, now = Date.now()) => {
        // Partial Inertia reloads retain the old shared prop. Do not rewind the clock.
        if (JSON.stringify(policy) === JSON.stringify(next)) return;
        policy = next;
        offset = policy ? Date.parse(policy.serverNow) - now : 0;
    };
    const currentWindow = (now = Date.now()): PeakTrafficWindow | null =>
        policy?.windows.find(window => now + offset >= Date.parse(window.startsAt) && now + offset < Date.parse(window.endsAt)) ?? null;
    const nextBoundary = (now = Date.now()): number | null => {
        const boundaries = policy?.windows.flatMap(window => [Date.parse(window.startsAt), Date.parse(window.endsAt)])
            .filter(time => time > now + offset).sort((a, b) => a - b) ?? [];
        return boundaries.length ? boundaries[0] - offset : null;
    };

    return { currentWindow, nextBoundary, updatePolicy };
}

// Returning before send() is important: a hidden page's delayed poll must not reach the server.
export function guardPeakTrafficRequest<T>(clock: ReturnType<typeof createPeakTrafficClock>, onBlocked: (window: PeakTrafficWindow) => void, send: () => T): T {
    const window = clock.currentWindow();
    if (window) {
        onBlocked(window);
        throw new DOMException('Akses dihentikan sementara selama sesi ujian.', 'AbortError');
    }
    return send();
}
