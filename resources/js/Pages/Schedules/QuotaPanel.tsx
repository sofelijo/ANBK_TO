import InputError from '@/Components/InputError';
import { Link, useForm } from '@inertiajs/react';
import { FormEvent, useEffect } from 'react';

export type SchoolQuota = { assessment_id: number; school_npsn: string; active_students: number; additional: number; limit: number; reserved: number; remaining: number };
export type QuotaRequest = {
    id: number; assessment: { id: number; title: string; grade_level: number }; school: { name: string; npsn: string };
    requester: { name: string } | null; reviewer: { name: string } | null; requested_count: number; approved_count: number;
    status: 'pending' | 'approved' | 'rejected'; reason: string; review_note: string | null;
    created_at: string; reviewed_at: string | null; evidence_url: string | null; quota: SchoolQuota;
};

function ReviewForm({ submission }: { submission: QuotaRequest }) {
    const form = useForm({ status: 'approved', approved_count: submission.requested_count, review_note: '' });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(route('schedules.quota.review', submission.id), { preserveScroll: true });
    };
    return <form onSubmit={submit} className="mt-4 space-y-3 border-t border-slate-200 pt-4">
        <div className="grid gap-3 sm:grid-cols-2">
            <label className="text-sm font-medium text-slate-700">Keputusan
                <select value={form.data.status} onChange={e => form.setData('status', e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300"><option value="approved">Setujui</option><option value="rejected">Tolak</option></select>
                <InputError message={form.errors.status} />
            </label>
            {form.data.status === 'approved' && <label className="text-sm font-medium text-slate-700">Tambahan peserta yang disetujui
                <input type="number" min={1} max={100000} required value={form.data.approved_count} onChange={e => form.setData('approved_count', Number(e.target.value))} className="mt-1 block w-full rounded-lg border-slate-300" />
                <InputError message={form.errors.approved_count} />
            </label>}
        </div>
        <p className="text-xs text-slate-500">Jumlah persetujuan boleh lebih kecil, sama, atau lebih besar dari pengajuan sekolah. Tambahan berlaku untuk paket ini saja.</p>
        <label className="block text-sm font-medium text-slate-700">Catatan admin {form.data.status === 'rejected' ? '(wajib)' : '(opsional)'}
            <textarea required={form.data.status === 'rejected'} maxLength={5000} value={form.data.review_note} onChange={e => form.setData('review_note', e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
            <InputError message={form.errors.review_note} />
        </label>
        <button disabled={form.processing} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{form.processing ? 'Menyimpan...' : 'Simpan keputusan'}</button>
    </form>;
}

export default function QuotaPanel({ assessments, quotas, requests, isAdmin, selectedAssessmentId }: { selectedAssessmentId: number; assessments: { id: number; title: string; grade_level: number }[]; quotas: SchoolQuota[]; requests: QuotaRequest[]; isAdmin: boolean }) {
    const form = useForm<{ assessment_id: number; requested_count: number; reason: string; evidence: File | null }>({ assessment_id: assessments[0]?.id ?? 0, requested_count: 1, reason: '', evidence: null });
    useEffect(() => {
        if (selectedAssessmentId) form.setData('assessment_id', selectedAssessmentId);
    }, [selectedAssessmentId]);
    const quota = quotas.find(q => q.assessment_id === form.data.assessment_id);
    const pending = requests.some(r => r.assessment.id === form.data.assessment_id && r.status === 'pending');
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('schedules.quota.store'), { preserveScroll: true, forceFormData: true, onSuccess: () => form.reset('reason', 'evidence', 'requested_count') });
    };
    return <section id="quota-sesi" className="scroll-mt-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h2 className="font-semibold text-slate-900">{isAdmin ? 'Persetujuan tambahan kuota sekolah' : 'Kuota sekolah per paket'}</h2>
        <p className="mt-1 text-sm text-slate-500">Total kuota seluruh sesi per paket dibatasi jumlah murid aktif pada kelas yang sesuai, ditambah kuota yang disetujui admin. Sesi yang sudah selesai tetap dihitung.</p>
        {!isAdmin && <form onSubmit={submit} className="mt-4 space-y-4">
            <label className="block text-sm font-medium text-slate-700">Paket soal
                <select value={form.data.assessment_id} onChange={e => { form.setData('assessment_id', Number(e.target.value)); form.clearErrors(); }} className="mt-1 block w-full rounded-lg border-slate-300" disabled={!assessments.length}>
                    {!assessments.length && <option value={0}>Belum ada paket tersedia</option>}
                    {assessments.map(a => <option key={a.id} value={a.id}>{a.title} · Kelas {a.grade_level}</option>)}
                </select><InputError message={form.errors.assessment_id} />
            </label>
            {quota && <>
                <div className="grid grid-cols-2 gap-3 rounded-xl bg-indigo-50 p-4 text-sm sm:grid-cols-4">
                    <p>Murid aktif<strong className="block text-lg">{quota.active_students}</strong></p>
                    <p>Tambahan disetujui<strong className="block text-lg">{quota.additional}</strong></p>
                    <p>Sudah diambil<strong className="block text-lg">{quota.reserved} / {quota.limit}</strong></p>
                    <p>Sisa kuota<strong className="block text-lg">{quota.remaining}</strong></p>
                </div>
                {quota.active_students === 0 && <div className="rounded-lg bg-amber-50 p-4 text-sm text-amber-900"><p>Belum ada murid aktif sesuai kelas paket ini. Tambahkan atau aktifkan murid agar kuota tersedia.</p><Link href={route('school.students.index')} className="mt-3 inline-block rounded-lg bg-indigo-600 px-4 py-2 font-semibold text-white">Tambah murid</Link></div>}
            </>}
            {pending ? <p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Pengajuan paket ini sedang menunggu keputusan admin. Lihat rinciannya di bawah.</p> : assessments.length > 0 && <>
                <h3 className="font-medium text-slate-900">Ajukan tambahan kuota peserta</h3>
                <label className="block text-sm font-medium text-slate-700">Tambahan peserta yang dibutuhkan
                    <input type="number" required min={1} max={100000} value={form.data.requested_count} onChange={e => form.setData('requested_count', Number(e.target.value))} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={form.errors.requested_count} />
                </label>
                <label className="block text-sm font-medium text-slate-700">Alasan (wajib)
                    <textarea required maxLength={5000} value={form.data.reason} onChange={e => form.setData('reason', e.target.value)} placeholder="Contoh: mati lampu saat sesi berlangsung sehingga 20 peserta perlu sesi tambahan." className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={form.errors.reason} />
                </label>
                <label className="block text-sm font-medium text-slate-700">Bukti dukung (opsional)
                    <input key={form.data.evidence ? 'attached' : 'empty'} type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" onChange={e => form.setData('evidence', e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" /><span className="mt-1 block text-xs text-slate-500">JPG, PNG, WebP, atau PDF. Maksimal 10 MB.</span><InputError message={form.errors.evidence} />
                </label>
                {form.progress && <p className="text-xs text-slate-500">Mengunggah {form.progress.percentage}%</p>}
                <button disabled={form.processing} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{form.processing ? 'Mengirim...' : 'Kirim pengajuan ke admin'}</button>
            </>}
        </form>}
        <div className="mt-6 space-y-4">
            <h3 className="font-medium text-slate-900">Riwayat pengajuan {isAdmin && `(${requests.filter(r => r.status === 'pending').length} menunggu)`}</h3>
            {requests.length === 0 && <p className="text-sm text-slate-500">Belum ada pengajuan tambahan kuota.</p>}
            {requests.map(submission => <article key={submission.id} className="rounded-xl border border-slate-200 p-4">
                <div className="flex flex-wrap items-start justify-between gap-2"><div><h4 className="font-semibold text-slate-900">{submission.assessment.title}</h4><p className="text-sm text-slate-500">{submission.school.name} · {submission.school.npsn} · Kelas {submission.assessment.grade_level}</p></div><span className={`rounded-full px-3 py-1 text-xs font-semibold ${submission.status === 'pending' ? 'bg-amber-50 text-amber-800' : submission.status === 'approved' ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'}`}>{submission.status === 'pending' ? 'Menunggu admin' : submission.status === 'approved' ? 'Disetujui' : 'Ditolak'}</span></div>
                <p className="mt-3 text-sm">Pengajuan: <strong>+{submission.requested_count} peserta</strong>{submission.status === 'approved' && <> · Disetujui: <strong>+{submission.approved_count} peserta</strong></>}</p>
                <p className="mt-2 whitespace-pre-wrap break-words text-sm text-slate-700">{submission.reason}</p>
                <p className="mt-2 text-xs text-slate-500">Diajukan oleh {submission.requester?.name ?? 'Akun dihapus'} · {new Date(submission.created_at).toLocaleString('id-ID')}</p>
                {submission.evidence_url && <a href={submission.evidence_url} className="mt-2 inline-block text-sm font-semibold text-indigo-700">Unduh bukti dukung</a>}
                {submission.review_note && <p className="mt-2 whitespace-pre-wrap break-words text-sm text-slate-700">Catatan admin: {submission.review_note}</p>}
                {submission.reviewer && <p className="mt-2 text-xs text-slate-500">Diputuskan oleh {submission.reviewer.name} · {submission.reviewed_at && new Date(submission.reviewed_at).toLocaleString('id-ID')}</p>}
                {isAdmin && submission.status === 'pending' && <><p className="mt-3 text-sm text-slate-600">Murid aktif: {submission.quota.active_students} · Batas saat ini: {submission.quota.limit} · Sudah diambil: {submission.quota.reserved} · Sisa: {submission.quota.remaining}</p><ReviewForm submission={submission} /></>}
            </article>)}
        </div>
    </section>;
}
