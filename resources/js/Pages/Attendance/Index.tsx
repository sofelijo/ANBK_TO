import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import type { AttendanceGroup, AttendanceSchool } from '@/Lib/attendance-pdf';
import { Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';

type Props = { school: AttendanceSchool; groups: AttendanceGroup[]; unscheduledCompletedCount: number };

export default function Index({ school, groups, unscheduledCompletedCount }: Props) {
    const [date, setDate] = useState('');
    const [session, setSession] = useState('');
    const [subject, setSubject] = useState('');
    const [generating, setGenerating] = useState(false);
    const [error, setError] = useState('');
    const dates = [...new Set(groups.map((group) => group.date))].sort().reverse();
    const sessions = [...new Set(groups.map((group) => group.sessionNumber))].sort((a, b) => a - b);
    const subjects = [...new Set(groups.map((group) => group.subject))].sort((a, b) => a.localeCompare(b, 'id-ID'));
    const filtered = useMemo(() => groups.filter((group) => (!date || group.date === date)
        && (!session || group.sessionNumber === Number(session)) && (!subject || group.subject === subject)), [groups, date, session, subject]);

    const exportPdf = async (selected: AttendanceGroup[], open: boolean) => {
        const preview = open ? window.open('', '_blank') : null;
        if (preview) preview.opener = null;
        setGenerating(true); setError('');
        try {
            const { createAttendancePdf } = await import('@/Lib/attendance-pdf');
            const doc = createAttendancePdf(school, selected);
            if (preview) {
                const url = URL.createObjectURL(doc.output('blob'));
                preview.location.href = url;
                window.setTimeout(() => URL.revokeObjectURL(url), 300000);
            } else {
                doc.save(`toa-daftar-hadir-${school.npsn || 'sekolah'}${date ? `-${date}` : ''}.pdf`);
            }
        } catch {
            preview?.close();
            setError('PDF belum berhasil dibuat. Silakan coba lagi.');
        } finally {
            setGenerating(false);
        }
    };

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-semibold text-emerald-600">Pelaksanaan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Daftar Hadir</h1><p className="mt-1 text-sm text-slate-500">Peserta yang sudah selesai mengerjakan. Halaman dipisahkan per sesi dan mata pelajaran.</p></div>}>
            <Head title="Daftar Hadir" />
            <div className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 className="font-bold text-slate-900">{school.name}</h2>
                    <p className="mt-1 text-sm text-slate-500">NPSN {school.npsn || '—'} · A4 portrait · Tanda tangan dan keterangan diisi manual.</p>
                    <div className="mt-4 grid gap-3 sm:grid-cols-3">
                        <label className="text-sm font-semibold text-slate-700">Tanggal sesi<select value={date} onChange={(event) => setDate(event.target.value)} className="mt-1 block min-h-11 w-full rounded-xl border-slate-300 text-sm"><option value="">Semua tanggal</option>{dates.map((value) => <option key={value} value={value}>{groups.find((group) => group.date === value)?.dateLabel}</option>)}</select></label>
                        <label className="text-sm font-semibold text-slate-700">Sesi<select value={session} onChange={(event) => setSession(event.target.value)} className="mt-1 block min-h-11 w-full rounded-xl border-slate-300 text-sm"><option value="">Semua sesi</option>{sessions.map((value) => <option key={value} value={value}>Sesi {value}</option>)}</select></label>
                        <label className="text-sm font-semibold text-slate-700">Mata pelajaran<select value={subject} onChange={(event) => setSubject(event.target.value)} className="mt-1 block min-h-11 w-full rounded-xl border-slate-300 text-sm"><option value="">Semua mata pelajaran</option>{subjects.map((value) => <option key={value} value={value}>{value}</option>)}</select></label>
                    </div>
                    <div className="mt-5 flex flex-wrap items-center gap-3">
                        <button type="button" disabled={generating || !filtered.length} onClick={() => exportPdf(filtered, true)} className="min-h-11 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{generating ? 'Menyiapkan PDF…' : 'Buka PDF / Cetak'}</button>
                        <button type="button" disabled={generating || !filtered.length} onClick={() => exportPdf(filtered, false)} className="min-h-11 rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 disabled:opacity-50">Unduh PDF</button>
                        <p role="status" className="text-sm text-slate-500">{filtered.length} daftar · {filtered.reduce((count, group) => count + group.students.length, 0)} kehadiran</p>
                    </div>
                    <p className="mt-3 text-xs text-slate-500">Pada PDF yang terbuka, gunakan tombol cetak. Jika tab baru diblokir, PDF akan diunduh.</p>
                    {error && <p role="alert" className="mt-3 text-sm text-rose-700">{error}</p>}
                </section>
                {unscheduledCompletedCount > 0 && <p className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{unscheduledCompletedCount} pengerjaan selesai tanpa sesi sekolah belum dimasukkan ke daftar hadir.</p>}
                {filtered.length === 0 && <p className="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-500">Belum ada peserta selesai yang sesuai dengan pilihan tanggal, sesi, dan mata pelajaran.</p>}
                {filtered.map((group) => <section key={group.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 p-5">
                        <div><h2 className="font-bold text-slate-900">{group.subject} · Sesi {group.sessionNumber}</h2><p className="mt-1 text-sm text-slate-600">{group.dateLabel} · {group.timeLabel}</p><p className="mt-1 text-xs text-slate-500">{group.packages.join(', ')} · {group.students.length} peserta selesai</p></div>
                        <button type="button" disabled={generating} onClick={() => exportPdf([group], true)} className="min-h-11 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm font-semibold text-emerald-700 disabled:opacity-50">Cetak daftar ini</button>
                    </div>
                    <div className="overflow-x-auto"><table className="min-w-full text-left text-sm"><thead className="bg-slate-50 text-slate-600"><tr><th className="px-5 py-3">No.</th><th className="px-5 py-3">Nama lengkap</th><th className="px-5 py-3">NISN</th></tr></thead><tbody className="divide-y divide-slate-100">{group.students.map((student, index) => <tr key={`${student.nisn}-${index}`}><td className="px-5 py-3 tabular-nums">{index + 1}</td><td className="px-5 py-3 font-medium text-slate-900">{student.name}</td><td className="px-5 py-3 font-mono">{student.nisn || '—'}</td></tr>)}</tbody></table></div>
                </section>)}
            </div>
        </AuthenticatedLayout>
    );
}
