import MobileDisclosure from '@/Components/MobileDisclosure';
import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { PageProps } from '@/types';
import { DialogTitle } from '@headlessui/react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type User = {
    id: number;
    name: string;
    email: string;
    parent_email?: string | null;
    school_id?: number | null;
    role: 'admin' | 'sub_admin' | 'operator' | 'teacher' | 'student';
    student_identifier?: string;
    grade_level?: number;
    is_active: boolean;
    approved_at?: string;
    last_login_at?: string;
    school?: {
        name: string;
        npsn: string;
    };
};

type Props = {
    users: {
        data: User[];
        links: { url?: string; label: string; active: boolean }[];
    };
    filters: { search?: string; role?: string; status?: string };
    schools: { id: number; name: string; npsn: string }[];
    pendingCount: number;
};

export default function Index({ users, filters, schools, pendingCount }: Props) {
    const roleLabels = { admin: 'Admin', sub_admin: 'Sub Admin', operator: 'Operator', teacher: 'Guru', student: 'Murid' };
    const [search, setSearch] = useState(filters.search || '');
    const [roleFilter, setRoleFilter] = useState(filters.role || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || '');
    const { auth } = usePage<PageProps>().props;
    const canManage = auth.user.role === 'admin';
    const [editUser, setEditUser] = useState<User | null>(null);
    const editForm = useForm({
        name: '', email: '', parent_email: '', school_id: '', role: 'student', student_identifier: '', grade_level: '6',
    });
    const openEdit = (user: User) => {
        editForm.clearErrors();
        editForm.setData({
            name: user.name, email: user.email, parent_email: user.parent_email || '',
            school_id: user.school_id ? String(user.school_id) : '', role: user.role,
            student_identifier: user.student_identifier || '', grade_level: String(user.grade_level || 6),
        });
        setEditUser(user);
    };
    const closeEdit = () => {
        if (editForm.processing) return;
        setEditUser(null);
        editForm.reset();
        editForm.clearErrors();
    };
    const submitEdit = (event: FormEvent) => {
        event.preventDefault();
        if (!editUser) return;
        editForm.patch(route('admin.users.update', editUser.id), {
            preserveScroll: true,
            onSuccess: () => { setEditUser(null); editForm.reset(); editForm.clearErrors(); },
        });
    };
    const [removal, setRemoval] = useState<{ user: User; action: 'reject' | 'destroy' } | null>(null);
    const removalForm = useForm({});
    const closeRemoval = () => {
        if (removalForm.processing) return;
        setRemoval(null);
        removalForm.clearErrors();
    };
    const submitRemoval = (event: FormEvent) => {
        event.preventDefault();
        if (!removal) return;
        const options = { preserveScroll: true, onSuccess: () => setRemoval(null) };
        const url = route(`admin.users.${removal.action}`, removal.user.id);
        if (removal.action === 'reject') removalForm.patch(url, options);
        else removalForm.delete(url, options);
    };
    const [resetUser, setResetUser] = useState<User | null>(null);
    const passwordForm = useForm({
        password_mode: 'default',
        password: '',
        password_confirmation: '',
    });

    const closePasswordReset = () => {
        if (passwordForm.processing) return;
        setResetUser(null);
        passwordForm.reset();
        passwordForm.clearErrors();
    };

    const submitPasswordReset = (event: FormEvent) => {
        event.preventDefault();
        if (!resetUser) return;
        passwordForm.patch(route('admin.users.reset-password', resetUser.id), {
            preserveScroll: true,
            onSuccess: () => {
                setResetUser(null);
                passwordForm.reset();
                passwordForm.clearErrors();
            },
        });
    };
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        email: '',
        password: '',
        school_id: schools[0]?.id ? String(schools[0].id) : '',
        role: 'student',
        student_identifier: '',
        grade_level: 6,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(route('admin.users.store'), {
            preserveScroll: true,
            onSuccess: () => reset(),
        });
    };

    const applyFilter = (event: FormEvent) => {
        event.preventDefault();
        router.get(route('admin.users.index'), { search, role: roleFilter, status: statusFilter }, { preserveState: true });
    };

    return (
                <AuthenticatedLayout header={<div><div className="flex flex-wrap items-center gap-3"><div><p className="text-sm font-medium text-emerald-600">Administrasi Global</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Semua Pengguna</h1><p className="mt-1 text-sm text-slate-500">{canManage ? 'Admin dapat mengelola pengguna dari seluruh sekolah.' : 'Data pengguna dari seluruh sekolah.'}</p></div>{pendingCount > 0 && <span className="rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-800">{pendingCount} guru/operator menunggu persetujuan</span>}</div></div>}>
            <Head title="Pengguna" />
            <div className={`mx-auto grid max-w-7xl gap-3 px-4 py-4 sm:gap-6 sm:py-8 sm:px-6 ${canManage ? 'lg:grid-cols-[320px_minmax(0,1fr)]' : ''} lg:px-8`}>
                {canManage && <MobileDisclosure title="Tambah pengguna" desktop="lg" hasErrors={Object.keys(errors).length > 0}><form onSubmit={submit} className="toa-panel h-fit rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="hidden font-semibold text-slate-900 lg:block">Tambah pengguna</h2>
                    <div className="mt-4 space-y-4">
                        <label className="block text-sm font-medium text-slate-700">Nama<input value={data.name} onChange={(event) => setData('name', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={errors.name} /></label>
                        <label className="block text-sm font-medium text-slate-700">Email<input type="email" value={data.email} onChange={(event) => setData('email', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={errors.email} /></label>
                        <label className="block text-sm font-medium text-slate-700">Kata sandi awal<input type="password" value={data.password} onChange={(event) => setData('password', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={errors.password} /></label>
                        <label className="block text-sm font-medium text-slate-700">Sekolah<select value={data.school_id} onChange={(event) => setData('school_id', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300"><option value="">Tanpa sekolah (Sub Admin)</option>{schools.map((school) => <option key={school.id} value={school.id}>{school.name} ({school.npsn})</option>)}</select><InputError message={errors.school_id} /></label>
                        <label className="block text-sm font-medium text-slate-700">Peran<select value={data.role} onChange={(event) => setData('role', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300"><option value="student">Murid</option><option value="teacher">Guru</option><option value="operator">Operator Sekolah</option><option value="sub_admin">Sub Admin</option></select><InputError message={errors.role} /></label>
                        {data.role === 'student' && <><label className="block text-sm font-medium text-slate-700">Nomor peserta / NIS<input value={data.student_identifier} onChange={(event) => setData('student_identifier', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={errors.student_identifier} /></label><label className="block text-sm font-medium text-slate-700">Kelas<select value={data.grade_level} onChange={(event) => setData('grade_level', Number(event.target.value))} className="mt-1 block w-full rounded-lg border-slate-300"><option value={6}>Kelas 6</option><option value={9}>Kelas 9</option><option value={12}>Kelas 12</option></select></label></>}
                    </div>
                    <button disabled={processing} className="mt-5 w-full rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Tambah pengguna</button>
                </form></MobileDisclosure>}

                <div>
                    <form onSubmit={applyFilter} className="toa-filter-grid mb-4 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:flex-row sm:flex-wrap">
                        <input type="search" aria-label="Cari pengguna" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Cari nama, email, atau NIS" className="min-w-0 flex-1 rounded-lg border-slate-300 text-sm" />
                        <select value={roleFilter} onChange={(event) => setRoleFilter(event.target.value)} className="rounded-lg border-slate-300 text-sm"><option value="">Semua peran</option><option value="admin">Admin</option><option value="sub_admin">Sub Admin</option><option value="operator">Operator</option><option value="teacher">Guru</option><option value="student">Murid</option></select>
                        <select value={statusFilter} onChange={(event) => setStatusFilter(event.target.value)} className="rounded-lg border-slate-300 text-sm"><option value="">Semua status</option><option value="pending">Menunggu persetujuan</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select>
                        <button className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Cari</button>
                    </form>
                    <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                        <div className="divide-y divide-slate-100">
                            {users.data.map((user) => {
                                const pending = (user.role === 'teacher' || user.role === 'operator') && !user.is_active && !user.approved_at;

                                return (
                                    <div key={user.id} className={`flex flex-col justify-between gap-3 p-3 sm:p-5 xl:flex-row xl:items-center ${pending ? 'bg-amber-50/60' : ''}`}>
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="font-semibold text-slate-900">{user.name}</p>
                                                <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${pending ? 'bg-amber-100 text-amber-800' : user.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>{pending ? 'menunggu persetujuan' : user.is_active ? 'aktif' : 'nonaktif'}</span>
                                            </div>
                                            <p className="mt-1 break-words text-sm text-slate-500">{user.email} · {roleLabels[user.role]}{user.grade_level ? ` · kelas ${user.grade_level}` : ''}{user.school ? ` · ${user.school.name} (${user.school.npsn})` : ''}</p>
                                        </div>
                                        {canManage && <div className="toa-actions flex shrink-0 flex-wrap items-center gap-2 xl:max-w-xs xl:justify-end">
                                            <button type="button" onClick={() => openEdit(user)} className="min-h-11 rounded-lg border border-blue-300 px-3 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-50">Edit</button>
                                            {user.id !== auth.user.id && <button type="button" onClick={() => { passwordForm.reset(); passwordForm.clearErrors(); setResetUser(user); }} className="min-h-11 rounded-lg border border-amber-300 px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-50">Reset Password</button>}
                                            {pending
                                                ? <button onClick={() => router.patch(route('admin.users.approve', user.id), {}, { preserveScroll: true })} className="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-500">Setujui {roleLabels[user.role]}</button>
                                                : <button onClick={() => router.patch(route('admin.users.toggle-active', user.id), {}, { preserveScroll: true })} className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700">{user.is_active ? 'Nonaktifkan' : 'Aktifkan'}</button>}
                                            {user.id !== auth.user.id && user.role !== 'admin' && <>
                                                {pending && <button type="button" onClick={() => { removalForm.clearErrors(); setRemoval({ user, action: 'reject' }); }} className="rounded-lg border border-rose-300 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50">Tolak</button>}
                                                <button type="button" onClick={() => { removalForm.clearErrors(); setRemoval({ user, action: 'destroy' }); }} className="rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white hover:bg-rose-500">Hapus</button>
                                            </>}
                                        </div>}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                    <div className="mt-4 flex flex-wrap gap-2">{users.links.map((link, index) => <button key={index} disabled={!link.url} onClick={() => link.url && router.get(link.url)} className={`rounded-lg border px-3 py-2 text-sm ${link.active ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-600'} disabled:opacity-40`} dangerouslySetInnerHTML={{ __html: link.label }} />)}</div>
                </div>
            </div>
            <Modal show={editUser !== null} maxWidth="lg" onClose={closeEdit} closeable={!editForm.processing}>
                <form onSubmit={submitEdit} className="p-6">
                    <DialogTitle className="text-lg font-semibold text-slate-900">Edit pengguna</DialogTitle>
                    <p className="mt-2 text-sm text-slate-600">Perbarui data {editUser?.name}.</p>
                    <fieldset disabled={editForm.processing} className="mt-5 space-y-4">
                        <label className="block text-sm font-medium text-slate-700">Nama
                            <input required maxLength={255} value={editForm.data.name} onChange={(event) => editForm.setData('name', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                            <InputError message={editForm.errors.name} />
                        </label>
                        <label className="block text-sm font-medium text-slate-700">Email
                            <input type="email" required maxLength={255} value={editForm.data.email} onChange={(event) => editForm.setData('email', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                            <InputError message={editForm.errors.email} />
                        </label>
                        <label className="block text-sm font-medium text-slate-700">Sekolah
                            <select required={!['admin', 'sub_admin'].includes(editForm.data.role)} value={editForm.data.school_id} onChange={(event) => editForm.setData('school_id', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300">
                                <option value="">{['admin', 'sub_admin'].includes(editForm.data.role) ? 'Tanpa sekolah' : 'Pilih sekolah'}</option>
                                {schools.map((school) => <option key={school.id} value={school.id}>{school.name} ({school.npsn})</option>)}
                            </select>
                            <InputError message={editForm.errors.school_id} />
                        </label>
                        <label className="block text-sm font-medium text-slate-700">Peran
                            <select disabled={editUser?.role === 'admin'} value={editForm.data.role} onChange={(event) => editForm.setData('role', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 disabled:bg-slate-100">
                                {editUser?.role === 'admin' ? <option value="admin">Admin</option> : <><option value="student">Murid</option><option value="teacher">Guru</option><option value="operator">Operator Sekolah</option><option value="sub_admin">Sub Admin</option><option value="admin">Admin</option></>}
                            </select>
                            <InputError message={editForm.errors.role} />
                        </label>
                        {editForm.data.role === 'student' && <>
                            <label className="block text-sm font-medium text-slate-700">Nomor peserta / NIS
                                <input required maxLength={100} value={editForm.data.student_identifier} onChange={(event) => editForm.setData('student_identifier', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                                <InputError message={editForm.errors.student_identifier} />
                            </label>
                            <label className="block text-sm font-medium text-slate-700">Kelas
                                <select value={editForm.data.grade_level} onChange={(event) => editForm.setData('grade_level', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300"><option value="6">Kelas 6</option><option value="9">Kelas 9</option><option value="12">Kelas 12</option></select>
                                <InputError message={editForm.errors.grade_level} />
                            </label>
                            <label className="block text-sm font-medium text-slate-700">Email orang tua
                                <input type="email" maxLength={255} value={editForm.data.parent_email} onChange={(event) => editForm.setData('parent_email', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                                <InputError message={editForm.errors.parent_email} />
                            </label>
                        </>}
                    </fieldset>
                    {editUser?.role === 'operator' && <p className="mt-4 text-sm text-slate-500">Nama dan email operator dapat diperbarui kembali saat login melalui Admin Sudin. Perubahan peran atau sekolah akan memutus kaitan SSO lama.</p>}
                    <p className="mt-4 text-sm text-slate-500">Password dan status persetujuan tetap. {editUser?.id === auth.user.id ? 'Ganti kata sandi akun sendiri melalui Profil.' : 'Gunakan Reset Password untuk mengganti kata sandi.'}</p>
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={editForm.processing} onClick={closeEdit} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 disabled:opacity-50">Batal</button>
                        <button type="submit" disabled={editForm.processing} className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-500 disabled:opacity-50">{editForm.processing ? 'Menyimpan...' : 'Simpan perubahan'}</button>
                    </div>
                </form>
            </Modal>
            <Modal show={removal !== null} maxWidth="md" onClose={closeRemoval} closeable={!removalForm.processing}>
                <form onSubmit={submitRemoval} className="p-6">
                    <DialogTitle className="text-lg font-semibold text-slate-900">{removal?.action === 'reject' ? 'Tolak pendaftaran?' : 'Hapus akun pengguna?'}</DialogTitle>
                    <p className="mt-3 text-sm text-slate-600"><strong>{removal?.user.name}</strong> ({removal?.user.email}) akan dihapus dari daftar pengguna dan tidak dapat login. Email dan NIS dapat digunakan untuk mendaftar kembali dengan peran yang sesuai. Riwayat aktivitas tetap tersimpan.</p>
                    <p className="mt-3 text-sm text-slate-600">Akun ini tidak dapat dipulihkan melalui menu pengguna.</p>
                    {Object.values(removalForm.errors).map((message, index) => <InputError key={index} message={String(message)} className="mt-3" />)}
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={removalForm.processing} onClick={closeRemoval} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 disabled:opacity-50">Batal</button>
                        <button type="submit" disabled={removalForm.processing} className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{removalForm.processing ? 'Memproses...' : removal?.action === 'reject' ? 'Ya, tolak pendaftaran' : 'Ya, hapus akun'}</button>
                    </div>
                </form>
            </Modal>
            <Modal show={resetUser !== null} maxWidth="md" onClose={closePasswordReset} closeable={!passwordForm.processing}>
                <form onSubmit={submitPasswordReset} className="p-6">
                    <DialogTitle className="text-lg font-semibold text-slate-900">Reset Password</DialogTitle>
                    <p className="mt-2 text-sm text-slate-600">Reset password untuk <strong>{resetUser?.name}</strong> ({resetUser?.email}).</p>
                    <fieldset disabled={passwordForm.processing} className="mt-5 space-y-3">
                        <legend className="text-sm font-medium text-slate-700">Pilihan password</legend>
                        <label className="flex items-center gap-2 text-sm text-slate-700">
                            <input type="radio" name="password_mode" value="default" checked={passwordForm.data.password_mode === 'default'} onChange={() => { passwordForm.setData({ password_mode: 'default', password: '', password_confirmation: '' }); passwordForm.clearErrors(); }} className="text-emerald-600 focus:ring-emerald-500" />
                            Default: 12345678
                        </label>
                        <label className="flex items-center gap-2 text-sm text-slate-700">
                            <input type="radio" name="password_mode" value="custom" checked={passwordForm.data.password_mode === 'custom'} onChange={() => { passwordForm.setData('password_mode', 'custom'); passwordForm.clearErrors(); }} className="text-emerald-600 focus:ring-emerald-500" />
                            Password custom
                        </label>
                        <InputError message={passwordForm.errors.password_mode} />
                        {passwordForm.data.password_mode === 'custom' && <>
                            <label className="block text-sm font-medium text-slate-700">Password baru
                                <input type="password" autoComplete="new-password" required minLength={8} value={passwordForm.data.password} onChange={(event) => passwordForm.setData('password', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                            </label>
                            <p className="text-xs text-slate-500">Minimal 8 karakter.</p>
                            <label className="block text-sm font-medium text-slate-700">Konfirmasi password baru
                                <input type="password" autoComplete="new-password" required minLength={8} value={passwordForm.data.password_confirmation} onChange={(event) => passwordForm.setData('password_confirmation', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" />
                            </label>
                        </>}
                        <InputError message={passwordForm.errors.password} />
                    </fieldset>
                    <p className="mt-4 text-sm text-slate-500">Sampaikan password kepada pengguna. Setelah login, pengguna dapat menggantinya melalui menu Profil.</p>
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={passwordForm.processing} onClick={closePasswordReset} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 disabled:opacity-50">Batal</button>
                        <button type="submit" disabled={passwordForm.processing} className="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-500 disabled:opacity-50">{passwordForm.processing ? 'Mereset...' : 'Reset Password'}</button>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
