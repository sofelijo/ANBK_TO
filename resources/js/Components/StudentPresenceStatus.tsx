import { useEffect, useRef, useState } from 'react';

export type StudentPresenceData = {
    student_id: number;
    is_online: boolean;
    working_on: string | null;
    last_seen_at: string | null;
    last_login_at: string | null;
    checked_at: string;
};
type Student = { id: number; name: string; is_online: boolean; working_on: string | null; last_seen_at?: string | null };
const time = (value: string) => new Date(value).toLocaleString('id-ID', { dateStyle: 'short', timeStyle: 'medium', timeZone: 'Asia/Jakarta' });

export default function StudentPresenceStatus({ student, onChecked }: { student: Student; onChecked: (data: StudentPresenceData) => void }) {
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [checkedAt, setCheckedAt] = useState<string | null>(null);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const refresh = async () => {
        if (request.current) return;
        const controller = new AbortController();
        request.current = controller;
        setLoading(true);
        setError('');
        try {
            const response = await window.axios.get<StudentPresenceData>(route('school.students.presence', student.id), { signal: controller.signal, timeout: 10000 });
            if (controller.signal.aborted) return;
            onChecked(response.data);
            setCheckedAt(response.data.checked_at);
        } catch (failure) {
            if (controller.signal.aborted) return;
            const status = (failure as { response?: { status?: number } }).response?.status;
            setError(status === 429 ? 'Terlalu sering mengecek. Tunggu sebentar.' : 'Status belum dapat dicek. Coba lagi.');
        } finally {
            if (!controller.signal.aborted) setLoading(false);
            request.current = null;
        }
    };
    return <div className="min-w-40">
        <div className="flex items-center gap-2">
            <span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${student.is_online ? 'bg-sky-50 text-sky-700' : 'bg-slate-100 text-slate-500'}`}>{student.working_on ? 'Sedang mengerjakan' : student.is_online ? 'Online' : 'Offline'}</span>
            <button type="button" onClick={() => void refresh()} disabled={loading} aria-label={`Cek status ${student.name}`} title="Cek aktivitas terbaru yang diterima server" className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:border-sky-300 hover:bg-sky-50 hover:text-sky-700 disabled:opacity-50">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`}><path strokeLinecap="round" strokeLinejoin="round" d="M20 7v5h-5M4 17v-5h5M6.1 7a7 7 0 0 1 11.6-1L20 9M4 15l2.3 3A7 7 0 0 0 17.9 17" /></svg>
            </button>
        </div>
        {student.working_on && <p className="mt-1 text-xs text-slate-600">{student.working_on}</p>}
        <p className="mt-1 text-xs text-slate-500">{student.last_seen_at ? `Aktivitas terakhir ${time(student.last_seen_at)} WIB` : 'Belum ada kabar perangkat terbaru'}</p>
        {checkedAt && <p role="status" className="mt-1 text-xs text-slate-500">Dicek {time(checkedAt)} WIB</p>}
        {error && <p role="alert" className="mt-1 text-xs text-rose-600">{error}</p>}
    </div>;
}
