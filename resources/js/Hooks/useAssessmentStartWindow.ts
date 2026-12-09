import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

export type AssessmentStartWindow = {
    server_now: string;
    minimum_minutes: number;
    can_start: boolean;
    start_opens_at: string | null;
    start_closes_at: string | null;
    session_ends_at: string | null;
    next_schedule: { id: number; session_number: number; starts_at: string; ends_at: string } | null;
};

export default function useAssessmentStartWindow(window: AssessmentStartWindow | null | undefined) {
    const [clock, setClock] = useState(() => ({ receivedAt: Date.now(), now: Date.now() }));
    const refreshed = useRef<string | null>(null);
    useEffect(() => {
        const receivedAt = Date.now();
        setClock({ receivedAt, now: receivedAt });
        if (!window) return;
        const timer = globalThis.setInterval(() => setClock({ receivedAt, now: Date.now() }), 1000);
        return () => globalThis.clearInterval(timer);
    }, [window?.server_now]);
    const now = window ? Date.parse(window.server_now) + clock.now - clock.receivedAt : clock.now;
    const canStart = !window || (!!window.start_opens_at && !!window.start_closes_at
        && now >= Date.parse(window.start_opens_at) && now <= Date.parse(window.start_closes_at));
    const next = window?.next_schedule;
    const nextStart = next ? Date.parse(next.starts_at) : null;
    useEffect(() => {
        if (nextStart === null || now < nextStart || refreshed.current === next?.starts_at) return;
        refreshed.current = next!.starts_at;
        // Fetch the current eligibility once when the booked session begins.
        router.reload();
    }, [now, nextStart, next?.starts_at]);
    const seconds = nextStart === null ? 0 : Math.max(0, Math.ceil((nextStart - now) / 1000));
    const countdown = [Math.floor(seconds / 3600), Math.floor(seconds % 3600 / 60), seconds % 60]
        .map(value => String(value).padStart(2, '0')).join(':');

    return { canStart, countdown, next, now, awaitingSession: nextStart !== null && now >= nextStart };
}
