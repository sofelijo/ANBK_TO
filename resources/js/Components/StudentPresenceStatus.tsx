import { useEffect, useRef, useState } from 'react';

export type StudentPresenceData = {
    student_id: number;
    is_online: boolean;
    working_on: string | null;
    last_seen_at: string | null;
    last_login_at: string | null;
    checked_at: string;
    next_refresh_at: string;
    refresh_after_seconds: number;
};
type Student = { id: number; name: string; is_online: boolean; working_on: string | null; last_seen_at?: string | null; checked_at?: string; refresh_after_seconds?: number };
const time = (value: string) => new Date(value).toLocaleString('id-ID', { dateStyle: 'short', timeStyle: 'medium', timeZone: 'Asia/Jakarta' });

export default function StudentPresenceStatus({ student, onChecked }: { student: Student; onChecked: (data: StudentPresenceData) => void }) {
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [checkedAt, setCheckedAt] = useState<string | null>(student.checked_at ?? null);
    const [availableAt, setAvailableAt] = useState(() => Date.now() + (student.refresh_after_seconds ?? 0) * 1000);
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        setCheckedAt(student.checked_at ?? null);
        setAvailableAt(Date.now() + (student.refresh_after_seconds ?? 0) * 1000);
        setNow(Date.now());
    }, [student.id, student.checked_at, student.refresh_after_seconds]);
    useEffect(() => {
        if (Date.now() >= availableAt) return;
        // Countdown only: expiry never sends a request.
        const timer = setInterval(() => {
            const current = Date.now();
            setNow(current);
            if (current >= availableAt) clearInterval(timer);
        }, 1000);
        return () => clearInterval(timer);
    }, [availableAt]);
    const remaining = Math.max(0, Math.ceil((availableAt - now) / 1000));
    const countdown = `${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}`;
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const refresh = async () => {
        if (request.current || Date.now() < availableAt) return;
        const controller = new AbortController();
        request.current = controller;
        setLoading(true);
        setError('');
        try {
            const response = await window.axios.get<StudentPresenceData>(route('school.students.presence', student.id), { signal: controller.signal, timeout: 10000 });
            if (controller.signal.aborted) return;
            const activity = { ...response.data, refresh_after_seconds: response.data.refresh_after_seconds ?? 30 };
            onChecked(activity);
            setCheckedAt(activity.checked_at);
            setAvailableAt(Date.now() + activity.refresh_after_seconds * 1000);
            setNow(Date.now());
        } catch (failure) {
            if (controller.signal.aborted) return;
            const response = (failure as { response?: { status?: number; headers?: Record<string, string> } }).response;
            const status = response?.status;
            if (status === 429) {
                const retryAfter = Number(response?.headers?.['retry-after']);
                setAvailableAt(Date.now() + (Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter : 30) * 1000);
                setNow(Date.now());
            }
            setError(status === 429 ? 'Terlalu sering mengecek. Tunggu sebentar.' : 'Status belum dapat dicek. Coba lagi.');
        } finally {
            if (!controller.signal.aborted) setLoading(false);
            request.current = null;
        }
    };
    return <div className="min-w-40">
        <div className="flex items-center gap-2">
            <span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${student.is_online ? 'bg-sky-50 text-sky-700' : 'bg-slate-100 text-slate-500'}`}>{student.working_on ? 'Sedang mengerjakan' : student.is_online ? 'Online' : 'Offline'}</span>
            <button type="button" onClick={() => void refresh()} disabled={loading || remaining > 0} aria-label={`Cek status ${student.name}`} title={remaining > 0 ? `Cek lagi dalam ${countdown}` : "Cek aktivitas terbaru yang diterima server"} className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:border-sky-300 hover:bg-sky-50 hover:text-sky-700 disabled:opacity-50">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`}><path strokeLinecap="round" strokeLinejoin="round" d="M20 7v5h-5M4 17v-5h5M6.1 7a7 7 0 0 1 11.6-1L20 9M4 15l2.3 3A7 7 0 0 0 17.9 17" /></svg>
            </button>
        </div>
        {student.working_on && <p className="mt-1 text-xs text-slate-600">{student.working_on}</p>}
        <p className="mt-1 text-xs text-slate-500">{student.last_seen_at ? `Aktivitas terakhir ${time(student.last_seen_at)} WIB` : 'Belum ada kabar perangkat terbaru'}</p>
        {remaining > 0 && <p className="mt-1 text-xs text-slate-500">Cek lagi dalam {countdown}</p>}
        {checkedAt && <p role="status" className="mt-1 text-xs text-slate-500">Dicek {time(checkedAt)} WIB</p>}
        {error && <p role="alert" className="mt-1 text-xs text-rose-600">{error}</p>}
    </div>;
}
