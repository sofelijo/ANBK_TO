import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';

type Student = { id: number; name: string; student_identifier?: string; grade_level: number; school?: { name: string; npsn: string }; room_id?: number; last_message?: { content?: string; sender_type: string; created_at: string; needs_attention: boolean } };

export default function TeacherIndex({ students }: { students: Student[] }) {
    const [search, setSearch] = useState('');
    const [attentionOnly, setAttentionOnly] = useState(false);
    const [limit, setLimit] = useState(20);
    const filtered = useMemo(() => {
        const query = search.trim().toLocaleLowerCase('id-ID');
        return students.filter(student => (!attentionOnly || student.last_message?.needs_attention)
            && (!query || `${student.name} ${student.student_identifier || ''} ${student.school?.name || ''}`.toLocaleLowerCase('id-ID').includes(query)));
    }, [students, search, attentionOnly]);

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pengawasan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Chat Siswa dengan AI</h1></div>}>
            <Head title="Chat Siswa" />
            <div className="mx-auto max-w-6xl px-4 py-8 sm:px-6">
                <div className="mb-3 rounded-xl sm:mb-5 border border-indigo-200 bg-indigo-50 p-4 text-sm leading-6 text-indigo-900">Guru memiliki akses baca untuk pengawasan. Siswa hanya berbicara dengan AI dan tidak dapat melihat room siswa lain.</div>
                <div className="toa-filter-grid mb-3 grid grid-cols-2 gap-2 rounded-xl border border-slate-200 bg-white p-3 sm:flex sm:items-center">
                    <input type="search" aria-label="Cari percakapan siswa" placeholder="Cari nama, NISN, atau sekolah" value={search} onChange={event => { setSearch(event.target.value); setLimit(20); }} className="min-w-0 flex-1 rounded-lg border-slate-300 text-sm" />
                    <select aria-label="Filter perhatian percakapan" value={attentionOnly ? 'attention' : 'all'} onChange={event => { setAttentionOnly(event.target.value === 'attention'); setLimit(20); }} className="rounded-lg border-slate-300 text-sm"><option value="all">Semua</option><option value="attention">Perlu perhatian</option></select>
                    <p role="status" className="flex items-center text-xs text-slate-500">{Math.min(limit, filtered.length)} dari {filtered.length} siswa</p>
                </div>
                <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    {filtered.length === 0 ? <p className="p-6 text-center sm:p-10 text-sm text-slate-500">{students.length ? 'Tidak ada siswa yang sesuai filter.' : 'Belum ada siswa.'}</p> : <div className="divide-y divide-slate-100">{filtered.slice(0, limit).map((student) => (
                        <Link key={student.id} href={route('teacher-chat.show', student.id)} className="flex items-center justify-between gap-3 p-3 hover:bg-slate-50 sm:gap-4 sm:p-5">
                            <div className="min-w-0"><div className="flex flex-wrap items-center gap-2"><p className="text-sm font-semibold text-slate-900 sm:text-base">{student.name}</p>{student.last_message?.needs_attention && <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Perlu perhatian</span>}</div><p className="mt-1 text-xs text-slate-500">{student.student_identifier || 'Tanpa NIS'} · Kelas {student.grade_level}{student.school ? ` · ${student.school.name} (${student.school.npsn})` : ''}</p><p className="mt-1 truncate text-sm sm:mt-2 text-slate-500">{student.last_message?.content || 'Belum ada percakapan.'}</p></div>
                            <span className="shrink-0 text-sm font-semibold text-emerald-700">Buka →</span>
                        </Link>
                    ))}</div>}
                </div>
                {filtered.length > limit && <button type="button" onClick={() => setLimit(value => value + 20)} className="mt-3 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Tampilkan 20 siswa lagi</button>}
            </div>
        </AuthenticatedLayout>
    );
}
