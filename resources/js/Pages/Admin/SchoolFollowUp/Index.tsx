import Modal from '@/Components/Modal';
import { DialogDescription, DialogTitle } from '@headlessui/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';

type Assessment = { id: number; title: string };
type Filters = { per_page: number; school_type: 'all' | 'negeri' | 'swasta'; search: string; subdistrict: string; status: string; assessment_ids: number[] };
type School = {
    npsn: string; name: string; subdistrict: string; ownership: string | null; school_id: number | null;
    operators_count: number; students_count: number; primary_quota: number; session_count: number;
    reserved: number; missing: number; status: string; status_label: string; action: string;
    quotas: { assessment_id: number; title: string; primary: number; reserved: number; missing: number; additional: number; sessions: number }[];
};
type Props = {
    schools: { current_page: number; last_page: number; data: School[]; from: number | null; to: number | null; total: number; links: { url: string | null; label: string; active: boolean }[] };
    stats: Record<string, number>;
    statuses: Record<string, string>;
    assessments: Assessment[]; selectedAssessments: Assessment[]; subdistricts: string[];
    filters: Filters;
    directory: { available: boolean; synced_at: string | null; stale: boolean; school_count: number; education_level_corrections: { npsn: string; name: string; level: string; source: string }[] };
    canSync: boolean;
    askaPortalUrl: string;
};
const number = (value: number) => value.toLocaleString('id-ID');
const identityColumns = [
    { label: 'No.', width: 56 },
    { label: 'NPSN', width: 112 },
    { label: 'Sekolah', width: 248 },
    { label: 'Kecamatan', width: 144 },
    { label: 'Progres', width: 176 },
    { label: 'Siswa', width: 88 },
    { label: 'Jumlah sesi', width: 96 },
];
const quotaColumnWidth = 176;
const missingColumnWidth = 136;
const actionColumnWidth = 232;
const tones: Record<string, string> = {
    not_registered: 'border-rose-200 bg-rose-50 text-rose-800',
    no_students: 'border-orange-200 bg-orange-50 text-orange-800',
    no_sessions: 'border-amber-200 bg-amber-50 text-amber-800',
    partial: 'border-yellow-200 bg-yellow-50 text-yellow-900',
    complete: 'border-emerald-200 bg-emerald-50 text-emerald-800',
};

export default function Index({ schools, stats, statuses, assessments, selectedAssessments, subdistricts, filters, directory, canSync, askaPortalUrl }: Props) {
    const [form, setForm] = useState(filters);
    const selectedKey = filters.assessment_ids.join(',');
    useEffect(() => { setForm(filters); }, [filters.search, filters.subdistrict, filters.status, filters.school_type, filters.per_page, selectedKey]);
    const sync = useForm({});
    const [pdfOpen, setPdfOpen] = useState(false);
    const [pdfStatuses, setPdfStatuses] = useState<string[]>([]);
    const [downloading, setDownloading] = useState(false);
    const [pdfError, setPdfError] = useState('');
    const pdfRows = schools.data.map((school, index) => ({ ...school, row_number: (schools.from ?? 1) + index }))
        .filter(school => pdfStatuses.includes(school.status));
    const openPdf = () => {
        setPdfStatuses(Object.keys(statuses).filter(status => status !== 'complete'));
        setPdfError('');
        setPdfOpen(true);
    };
    const downloadPdf = async () => {
        if (!pdfRows.length || downloading) return;
        setDownloading(true); setPdfError('');
        try {
            const { createSchoolFollowUpPdf } = await import('@/Lib/school-follow-up-pdf');
            const doc = createSchoolFollowUpPdf({ rows: pdfRows, assessments: selectedAssessments, filters,
                statuses, includedStatuses: pdfStatuses, pagination: schools, directorySyncedAt: directory.synced_at, portalUrl: askaPortalUrl });
            const date = new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Jakarta' });
            doc.save(`TOA-Analisis-SD-${date}-halaman-${schools.current_page}.pdf`);
            setPdfOpen(false);
        } catch {
            setPdfError('PDF belum dapat dibuat. Silakan coba lagi.');
        } finally { setDownloading(false); }
    };
    const tableMinWidth = identityColumns.reduce((sum, column) => sum + column.width, 0)
        + selectedAssessments.length * quotaColumnWidth + missingColumnWidth + actionColumnWidth;
    const apply = (changes: Partial<Filters> = {}) => {
        const next = { ...form, ...changes };
        setForm(next);
        router.get(route('admin.school-follow-up.index'), next, { preserveScroll: true, preserveState: true, replace: true });
    };
    const submit = (event: FormEvent) => { event.preventDefault(); apply(); };
    const sourceDate = directory.synced_at ? new Date(directory.synced_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'long', timeStyle: 'short' }) : null;

    return <AuthenticatedLayout header={<div className="flex flex-wrap items-start justify-between gap-4">
        <div><p className="text-sm font-medium text-emerald-600">Administrasi · SD</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Analisis Sekolah SD</h1><p className="mt-2 text-sm text-slate-600">Prioritas tindak lanjut pendaftaran, input siswa, dan pemenuhan kuota utama sesi.</p></div>
        <div className="flex flex-wrap gap-2"><button onClick={openPdf} disabled={!directory.available || schools.data.length === 0} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Download PDF</button>{canSync && <button disabled={sync.processing} onClick={() => sync.post(route('admin.school-follow-up.sync'), { preserveScroll: true })} className="rounded-lg border border-indigo-200 bg-white px-4 py-2 text-sm font-semibold text-indigo-700 disabled:opacity-50">{sync.processing ? 'Mengambil daftar SD…' : 'Perbarui daftar SD dari ASKA'}</button>}</div>
    </div>}>
        <Head title="Analisis Sekolah SD" />
        <div className="mx-auto max-w-[1600px] space-y-4 px-4 py-4 sm:space-y-6 sm:py-8 sm:px-6 lg:px-8">
            <section className="rounded-xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-600">
                <p><strong className="text-slate-900">{directory.available ? `${number(directory.school_count)} SD aktif dari portal ASKA` : 'Daftar SD dari ASKA belum tersedia'}</strong> · Pencocokan NPSN persis · Sekolah demo dikeluarkan.</p>
                {directory.education_level_corrections.length > 0 && <details className="mt-2 text-xs text-slate-600"><summary className="cursor-pointer font-medium">Koreksi cakupan: {directory.education_level_corrections.length} sekolah PAUD dikecualikan dari analisis SD</summary><ul className="mt-2 space-y-1">{directory.education_level_corrections.map(school => <li key={school.npsn}>{school.name} ({school.npsn}) - {school.level}/PAUD. <a href={school.source} target="_blank" rel="noopener noreferrer" className="text-indigo-700 underline">Referensi resmi</a></li>)}</ul></details>}
                {sourceDate && <p className="mt-1 text-xs">Direktori terakhir diperbarui {sourceDate} WIB. Perhitungan siswa dan sesi mengikuti data TOA saat halaman dimuat.</p>}
                {directory.stale && <p role="status" className="mt-2 text-amber-800">Direktori lebih dari 24 jam. Perbarui dari ASKA untuk memastikan daftar sekolah terbaru.</p>}
                {!directory.available && <p role="alert" className="mt-2 text-amber-800">Status belum dapat dihitung tanpa daftar sekolah sumber. {canSync ? 'Klik Perbarui daftar SD dari ASKA untuk memulai.' : 'Minta Admin memperbarui daftar SD dari ASKA.'}</p>}
            </section>

            {directory.available && <>
                <section className="rounded-xl bg-slate-900 px-5 py-5 text-white sm:flex sm:items-center sm:justify-between">
                    <div><p className="text-sm text-slate-300">Sesuai filter sekolah, pencarian, dan kecamatan</p><p className="mt-1 text-2xl font-bold">{number(stats.follow_up)} SD perlu tindak lanjut</p><p className="mt-1 text-sm text-slate-300">{number(stats.complete)} SD lengkap dari {number(stats.total)} SD.</p></div>
                    <div className="mt-4 sm:mt-0 sm:text-right"><p className="text-sm text-slate-300">Kuota utama yang belum diambil</p><p className="mt-1 text-2xl font-bold">{number(stats.missing)} <span className="text-sm font-normal">tempat peserta</span></p><p className="mt-1 text-xs text-slate-300">Akumulasi kekurangan per sekolah dan paket.</p></div>
                </section>
                <section aria-label="Filter progres sekolah" className="toa-summary-grid grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    {Object.entries(statuses).map(([key, label]) => <button key={key} disabled={form.assessment_ids.length === 0} onClick={() => apply({ status: form.status === key ? '' : key })} aria-pressed={form.status === key} className={`rounded-xl border p-4 text-left transition ${tones[key]} ${form.status === key ? 'ring-2 ring-slate-500 ring-offset-2' : 'hover:shadow-sm'} disabled:opacity-50`}><p className="text-sm font-semibold">{label}</p><p className="mt-2 text-2xl font-bold">{number(stats[key])}</p></button>)}
                </section>
            </>}

            <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <form onSubmit={submit} className="toa-panel space-y-4 border-b border-slate-200 p-5">
                    <fieldset><legend className="text-sm font-semibold text-slate-800">Paket Try Out Bersama yang dipantau</legend><div className="mt-2 flex flex-wrap gap-4">{assessments.map(assessment => <label key={assessment.id} className="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" className="rounded border-slate-300 text-indigo-600" checked={form.assessment_ids.includes(assessment.id)} onChange={event => setForm(current => ({ ...current, assessment_ids: event.target.checked ? [...current.assessment_ids, assessment.id] : current.assessment_ids.filter(id => id !== assessment.id) }))} />{assessment.title}</label>)}</div>{assessments.length === 0 ? <p className="mt-2 text-sm text-amber-800">Belum ada paket Try Out Bersama SD terbit untuk dibandingkan.</p> : form.assessment_ids.length === 0 && <p className="mt-2 text-sm text-rose-700">Pilih minimal satu paket.</p>}</fieldset>
                    <div className="toa-filter-grid toa-filter-inline flex flex-wrap gap-3">
                        <input aria-label="Cari nama sekolah atau NPSN" placeholder="Cari sekolah atau NPSN" value={form.search} maxLength={100} onChange={event => setForm({ ...form, search: event.target.value })} className="w-full min-w-0 flex-1 sm:min-w-60 rounded-lg border-slate-300 text-sm" />
                        <select aria-label="Jenis sekolah" value={form.school_type} onChange={event => setForm({ ...form, school_type: event.target.value as Filters['school_type'] })} className="rounded-lg border-slate-300 text-sm"><option value="all">Semua sekolah (Negeri/Swasta)</option><option value="negeri">Negeri</option><option value="swasta">Swasta</option></select>
                        <select aria-label="Kecamatan" value={form.subdistrict} onChange={event => setForm({ ...form, subdistrict: event.target.value })} className="rounded-lg border-slate-300 text-sm"><option value="">Semua kecamatan</option>{subdistricts.map(name => <option key={name} value={name}>{name}</option>)}</select>
                        <select aria-label="Progres sekolah" value={form.status} onChange={event => setForm({ ...form, status: event.target.value })} className="rounded-lg border-slate-300 text-sm"><option value="">Semua progres</option>{Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select>
                        <button disabled={assessments.length > 0 && form.assessment_ids.length === 0} className="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white disabled:opacity-50">Terapkan</button>
                    </div>
                </form>
                <p className="hidden border-b border-slate-200 px-5 py-3 text-xs md:block text-slate-500">Geser tabel ke samping untuk melihat seluruh kolom kuota dan tindak lanjut.</p>
                <div className="toa-record-region max-w-full overflow-x-auto" role="region" aria-label="Tabel analisis sekolah SD, dapat digeser ke samping" tabIndex={0}>
                    <table role="table" className="toa-record-table toa-ranked-table w-full table-fixed text-sm [overflow-wrap:normal]" style={{ minWidth: tableMinWidth }}>
                    <colgroup>
                        {identityColumns.map(column => <col key={column.label} style={{ width: column.width }} />)}
                        {selectedAssessments.map(assessment => <col key={assessment.id} style={{ width: quotaColumnWidth }} />)}
                        <col style={{ width: missingColumnWidth }} />
                        <col style={{ width: actionColumnWidth }} />
                    </colgroup><caption className="sr-only">Prioritas tindak lanjut SD, urut dari belum mulai hingga lengkap</caption><thead role="rowgroup" className="border-b border-slate-200 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500"><tr role="row">
                    {identityColumns.map(column => <th role="columnheader" key={column.label} className={"px-4 py-4 " + (column.label === 'Jumlah sesi' ? '' : 'whitespace-nowrap')}>{column.label}</th>)}
                    {selectedAssessments.map(assessment => <th role="columnheader" key={assessment.id} className="px-4 py-4 text-right">Kuota {assessment.title}</th>)}
                    <th role="columnheader" className="px-4 py-4 text-right">Kuota utama kurang</th><th role="columnheader" className="px-4 py-4">Tindak lanjut</th>
                </tr></thead><tbody role="rowgroup" className="divide-y divide-slate-100">
                    {schools.data.map((school, index) => <tr role="row" key={school.npsn} className="align-top hover:bg-slate-50/60">
                        <td role="cell" data-label="Peringkat" className="px-4 py-4 text-slate-500">{(schools.from ?? 1) + index}</td><td role="cell" data-label="NPSN" className="whitespace-nowrap px-4 py-4 font-mono text-xs text-slate-600">{school.npsn}</td>
                        <td role="cell" data-label="Sekolah" data-record-title="true" className="px-4 py-4"><p className="font-semibold text-slate-900">{school.name}</p><p className="mt-1 text-xs text-slate-500">{school.ownership === 'negeri' ? 'Negeri' : school.ownership === 'swasta' ? 'Swasta' : 'Status belum tersedia'} · {school.operators_count} operator TOA</p></td>
                        <td role="cell" data-label="Kecamatan" className="whitespace-nowrap px-4 py-4 text-slate-600">{school.subdistrict || '—'}</td>
                        <td role="cell" data-label="Progres" data-record-wide="true" className="px-4 py-4"><span className={`inline-block whitespace-nowrap rounded-full border px-2.5 py-1 text-xs font-semibold ${tones[school.status] ?? 'border-slate-200 bg-slate-50 text-slate-600'}`}>{school.status_label}</span></td>
                        <td role="cell" data-label="Kuota utama" className="px-4 py-4 text-right"><span className="font-semibold text-slate-900">{number(school.primary_quota)}</span><p className="mt-1 whitespace-nowrap text-xs text-slate-500">{number(school.students_count)} diinput</p></td>
                        <td role="cell" data-label="Jumlah sesi" className="px-4 py-4 text-right text-slate-700">{number(school.session_count)}</td>
                        {selectedAssessments.map(assessment => { const quota = school.quotas.find(item => item.assessment_id === assessment.id)!; return <td role="cell" data-label={`Kuota ${assessment.title}`} key={assessment.id} className="px-4 py-4 text-right"><p className="font-semibold text-slate-900">{number(quota.reserved)} <span className="font-normal text-slate-400">/ {number(quota.primary)}</span></p><p className={`mt-1 text-xs ${quota.missing > 0 ? 'font-medium text-amber-700' : 'text-slate-500'}`}>{quota.primary === 0 ? 'Belum ada siswa aktif' : quota.missing > 0 ? `Kurang ${number(quota.missing)}` : 'Kuota utama terpenuhi'}</p>{quota.additional > 0 && <p className="mt-1 text-xs text-indigo-600">Tambahan disetujui: {number(quota.additional)}</p>}</td>; })}
                        <td role="cell" data-label="Kuota utama kurang" className="px-4 py-4 text-right"><span className={`inline-block rounded-lg px-2 py-1 font-bold ${school.missing > 0 ? 'bg-amber-50 text-amber-800' : 'text-slate-500'}`}>{number(school.missing)}</span></td>
                        <td role="cell" data-label="Tindak lanjut" data-record-wide="true" className="px-4 py-4"><p className={school.status === 'complete' ? 'text-emerald-700' : 'text-slate-700'}>{school.status === 'not_registered' ? <>Masuk TOA melalui akun operator pada <a href={askaPortalUrl} target="_blank" rel="noopener noreferrer" className="font-medium text-indigo-700 underline">ASKA Portal</a></> : school.action}</p>{school.school_id && <Link href={route('school.students.index', { school_id: school.school_id })} className="mt-2 inline-block text-xs font-semibold text-indigo-700 hover:underline">Lihat data siswa</Link>}</td>
                    </tr>)}
                    {schools.data.length === 0 && <tr role="row"><td role="cell" colSpan={9 + selectedAssessments.length} className="px-5 py-12 text-center text-slate-500">{directory.available ? 'Tidak ada sekolah yang sesuai filter.' : 'Perbarui daftar SD dari ASKA untuk menampilkan analisis.'}</td></tr>}
                </tbody></table></div>
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 p-4"><div className="flex flex-wrap items-center gap-3"><p className="text-sm text-slate-500">Menampilkan {schools.from ?? 0}–{schools.to ?? 0} dari {number(schools.total)} SD.</p><label className="flex items-center gap-2 text-sm text-slate-600">Tampilkan<select aria-label="Jumlah data per halaman" value={filters.per_page} onChange={event => apply({ per_page: Number(event.target.value) })} className="rounded-lg border-slate-300 text-sm">{[25, 50, 100].map(size => <option key={size} value={size}>{size} data</option>)}</select></label></div><nav aria-label="Halaman sekolah" className="flex flex-wrap gap-2">{schools.links.map((link, index) => <button key={index} disabled={!link.url} onClick={() => link.url && router.get(link.url, {}, { preserveState: true, preserveScroll: true })} className={`rounded-lg border px-3 py-2 text-sm ${link.active ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 text-slate-600'} disabled:opacity-40`} dangerouslySetInnerHTML={{ __html: link.label }} />)}</nav></div>
            </section>
            <section className="toa-panel rounded-xl border border-slate-200 bg-white p-5 text-sm leading-6 text-slate-600"><h2 className="font-semibold text-slate-900">Cara membaca analisis</h2><p className="mt-2">Terdaftar berarti memiliki minimal satu akun operator TOA yang belum dihapus. Siswa diinput mencakup akun aktif dan nonaktif yang belum dihapus; kolom Siswa menampilkan siswa aktif kelas 6 sebagai kuota utama setiap paket.</p><p className="mt-2">Kekurangan dihitung per paket: maksimum 0 atau kuota utama dikurangi kuota terpesan, lalu dijumlahkan. Kelebihan kuota satu paket tidak menutup kekurangan paket lain. Kuota tambahan tidak menambah target kuota utama. Seluruh pemesanan yang masih tersimpan, termasuk sesi lampau, tetap dihitung.</p><p className="mt-2">Urutan prioritas mengikuti laporan Follow Up SD: belum daftar, belum input siswa, belum ambil sesi, kuota belum penuh, lalu lengkap. Pada kuota belum penuh, sekolah dengan pemenuhan terendah ditampilkan lebih dahulu.</p></section>
        </div>
        <Modal show={pdfOpen} maxWidth="lg" onClose={() => !downloading && setPdfOpen(false)}>
            <div className="p-6">
                <DialogTitle className="text-lg font-semibold text-slate-900">Download PDF analisis sekolah</DialogTitle>
                <DialogDescription className="mt-2 text-sm leading-6 text-slate-600">PDF mengikuti filter yang sudah diterapkan dan halaman tabel {schools.current_page} dari {schools.last_page}. Pilih progres yang ingin disertakan; Lengkap tidak dipilih secara default.</DialogDescription>
                <fieldset className="mt-5 space-y-3"><legend className="mb-3 text-sm font-semibold text-slate-800">Progres yang disertakan</legend>
                    {Object.entries(statuses).map(([key, label]) => <label key={key} className="flex items-center justify-between gap-3 rounded-lg border border-slate-200 px-3 py-3 text-sm text-slate-700"><span className="flex items-center gap-3"><input type="checkbox" checked={pdfStatuses.includes(key)} disabled={downloading} onChange={event => setPdfStatuses(current => event.target.checked ? [...current, key] : current.filter(status => status !== key))} className="rounded border-slate-300 text-indigo-600" />{label}</span><span className="text-xs text-slate-500">{schools.data.filter(school => school.status === key).length} SD di halaman ini</span></label>)}
                </fieldset>
                <p role="status" className="mt-4 rounded-lg bg-indigo-50 px-3 py-3 text-sm text-indigo-900">{pdfRows.length} dari {schools.data.length} SD pada halaman ini akan masuk PDF.</p>
                {pdfRows.length === 0 && <p className="mt-2 text-sm text-amber-800">Tidak ada baris yang sesuai checklist. Pilih progres yang ada di halaman ini, termasuk Lengkap bila diperlukan.</p>}
                {pdfError && <p role="alert" className="mt-3 text-sm text-rose-700">{pdfError}</p>}
                <div className="mt-6 flex justify-end gap-3"><button disabled={downloading} onClick={() => setPdfOpen(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Batal</button><button disabled={downloading || pdfRows.length === 0} onClick={downloadPdf} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{downloading ? 'Membuat PDF…' : 'Download PDF'}</button></div>
            </div>
        </Modal>
    </AuthenticatedLayout>;
}
