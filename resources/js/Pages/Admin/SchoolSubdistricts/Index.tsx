import InputError from '@/Components/InputError';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

type School = { id: number; name: string; npsn: string | null; subdistrict: string | null };
type Props = {
    schools: { data: School[]; total: number; links: { url: string | null; label: string; active: boolean }[] };
    subdistricts: string[];
};

function SchoolRow({ school, subdistricts }: { school: School; subdistricts: string[] }) {
    const form = useForm({ subdistrict: school.subdistrict ?? '' });
    const sync = useForm({});
    const placeholderName = school.name === `Sekolah NPSN ${school.npsn}`;
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(route('admin.school-subdistricts.update', school.id), { preserveScroll: true, errorBag: `schoolSubdistrict${school.id}` });
    };
    return <article className="toa-panel rounded-xl border border-slate-200 p-4 sm:p-5">
        <div className="flex flex-col gap-2 sm:flex-row sm:gap-4 sm:items-start sm:justify-between">
            <div><h2 className="font-semibold text-slate-900">{placeholderName ? 'Nama sekolah belum tersinkron' : school.name}</h2><p className="mt-1 text-sm text-slate-500">NPSN {school.npsn ?? 'Belum terisi'}</p><div className="mt-3 flex flex-wrap gap-3"><button type="button" disabled={sync.processing || form.processing} onClick={() => sync.post(route('admin.school-subdistricts.sync', school.id), { preserveScroll: true })} className="text-sm font-semibold text-indigo-700 hover:text-indigo-500 disabled:opacity-50">{sync.processing ? 'Menyinkronkan...' : 'Sinkronkan dari Admin Sudin'}</button><Link href={route('school.edit', { school_id: school.id })} className="text-sm font-semibold text-slate-600 hover:text-slate-900">Data sekolah</Link></div></div>
            <form onSubmit={submit} className="w-full sm:max-w-sm">
                <label htmlFor={`subdistrict-${school.id}`} className="block text-sm font-medium text-slate-700">Kecamatan</label>
                <div className="mt-1 flex flex-col gap-2 sm:flex-row">
                    <select id={`subdistrict-${school.id}`} required value={form.data.subdistrict} disabled={form.processing} onChange={event => { form.setData('subdistrict', event.target.value); form.clearErrors(); }} className="min-w-0 flex-1 rounded-lg border-slate-300 text-sm">
                        <option value="">Pilih kecamatan</option>
                        {subdistricts.map(name => <option key={name} value={name}>{name}</option>)}
                    </select>
                    <button disabled={!form.data.subdistrict || form.processing} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-50">{form.processing ? 'Menyimpan...' : 'Simpan'}</button>
                </div>
                <InputError message={form.errors.subdistrict} className="mt-1" />
            </form>
        </div>
    </article>;
}

export default function Index({ schools, subdistricts }: Props) {
    return <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Administrasi</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Lengkapi Kecamatan Sekolah</h1></div>}>
        <Head title="Kecamatan Sekolah" />
        <div className="mx-auto max-w-7xl space-y-4 px-4 py-4 sm:space-y-6 sm:py-8 sm:px-6 lg:px-8">
            <Link href={route('dashboard')} className="inline-block text-sm font-semibold text-indigo-700 hover:text-indigo-500">← Kembali ke dashboard</Link>
            <section className="toa-panel rounded-2xl border border-amber-200 bg-amber-50 p-5 text-amber-900">
                <p className="font-semibold">{schools.total.toLocaleString('id-ID')} sekolah belum memiliki kecamatan.</p>
                <details className="mt-1 text-sm"><summary className="min-h-11 cursor-pointer py-3 font-semibold">Tentang sinkronisasi sekolah</summary><p>Nama dan kecamatan dilengkapi otomatis dari Admin Sudin berdasarkan NPSN, saat pendaftaran dan setiap jam. Gunakan tombol sinkronisasi untuk memeriksa ulang, atau lengkapi kecamatan bila data sumber belum tersedia. Sekolah yang sudah dilengkapi akan keluar dari daftar dan masuk dalam analisis wilayah pada dashboard.</p></details>
            </section>
            <section className="toa-panel space-y-3 rounded-2xl border border-slate-200 bg-white p-4 sm:p-6" aria-label="Sekolah yang belum memiliki kecamatan">
                {schools.data.length === 0 ? <p role="status" className="py-6 text-center text-sm text-slate-600">{schools.total === 0 ? 'Semua sekolah sudah memiliki kecamatan.' : 'Tidak ada sekolah pada halaman ini. Pilih halaman sebelumnya.'}</p> : schools.data.map(school => <SchoolRow key={school.id} school={school} subdistricts={subdistricts} />)}
            </section>
            {schools.total > 0 && <nav aria-label="Halaman daftar sekolah" className="flex flex-wrap gap-2">{schools.links.map((link, index) => link.url ? <Link key={index} href={link.url} className={`rounded-lg border px-3 py-2 text-sm ${link.active ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-600'}`} dangerouslySetInnerHTML={{ __html: link.label }} /> : <span key={index} className="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-400" dangerouslySetInnerHTML={{ __html: link.label }} />)}</nav>}
        </div>
    </AuthenticatedLayout>;
}
