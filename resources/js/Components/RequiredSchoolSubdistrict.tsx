import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import { PageProps } from '@/types';
import { DialogTitle } from '@headlessui/react';
import { Link, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

export default function RequiredSchoolSubdistrict({ requirement }: { requirement: NonNullable<PageProps['schoolSubdistrictRequirement']> }) {
    const form = useForm({ subdistrict: '' });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(route('school.subdistrict.update'), { preserveScroll: true, errorBag: 'schoolSubdistrict' });
    };

    return <Modal show closeable={false} maxWidth="lg" onClose={() => {}}>
        <form onSubmit={submit} className="p-6">
            <DialogTitle className="text-lg font-bold text-slate-900">Lengkapi kecamatan sekolah</DialogTitle>
            <p className="mt-2 text-sm text-slate-600">Kecamatan sekolah belum tersedia. Pilih kecamatan yang sesuai untuk melanjutkan penggunaan TOA dan memastikan analisis wilayah akurat.</p>
            <div className="mt-4 rounded-xl bg-amber-50 p-4"><p className="font-semibold text-slate-900">{requirement.name}</p><p className="mt-1 text-sm text-slate-600">NPSN {requirement.npsn ?? 'Belum terisi'}</p></div>
            <label htmlFor="required-school-subdistrict" className="mt-5 block text-sm font-medium text-slate-700">Kecamatan <span className="text-rose-600">(wajib)</span></label>
            <select id="required-school-subdistrict" autoFocus required disabled={form.processing} value={form.data.subdistrict} onChange={event => { form.setData('subdistrict', event.target.value); form.clearErrors(); }} className="mt-2 block w-full rounded-lg border-slate-300 text-sm">
                <option value="">Pilih kecamatan</option>
                {requirement.subdistricts.map(name => <option key={name} value={name}>{name}</option>)}
            </select>
            <InputError message={form.errors.subdistrict} className="mt-1" />
            <div className="mt-6 flex flex-wrap items-center justify-between gap-3">
                <Link href={route('logout')} method="post" as="button" disabled={form.processing} className="text-sm font-semibold text-slate-600 hover:text-slate-900 disabled:opacity-50">Keluar</Link>
                <button disabled={!form.data.subdistrict || form.processing} className="rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-50">{form.processing ? 'Menyimpan...' : 'Simpan dan lanjutkan'}</button>
            </div>
        </form>
    </Modal>;
}
