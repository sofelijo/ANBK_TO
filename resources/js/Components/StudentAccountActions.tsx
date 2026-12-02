import Modal from '@/Components/Modal';
import { DialogTitle } from '@headlessui/react';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
type Student = { id: number; name: string; nisn?: string; parent_email?: string; attempts_count: number };
export default function StudentAccountActions({ students, bulk = false }: { students: Student[]; bulk?: boolean }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ student_ids: [] as number[], action: 'logout', confirmation: '', name: '', nisn: '', parent_email: '', password: '', password_confirmation: '' });
    const labels: Record<string,string> = { edit: 'Edit data', password: 'Reset password', logout: 'Paksa logout semua perangkat', activate: 'Aktifkan / setujui akun', deactivate: 'Nonaktifkan akun', delete: 'Hapus akun' };
    const descriptions: Record<string,string> = {
        edit: 'Perubahan identitas akan mengakhiri login lama. Kelas mengikuti jenjang sekolah.',
        password: 'Password baru wajib digunakan saat login. Semua sesi login lama diakhiri.',
        logout: 'Semua perangkat keluar pada permintaan berikutnya. Siswa dapat login kembali jika akun aktif. Jawaban tersimpan dan timer ujian tetap berjalan.',
        activate: 'Akun disetujui dan siswa boleh login kembali. Jadwal serta kuota ujian tetap berlaku.',
        deactivate: 'Semua perangkat keluar pada permintaan berikutnya. Siswa tidak bisa login sampai akun diaktifkan kembali. Jawaban, nilai, dan timer ujian tetap tersimpan.',
        delete: 'Akun dihapus permanen. Hanya akun tanpa riwayat pengerjaan yang dapat dihapus. Untuk siswa yang sudah pernah mengerjakan, gunakan Nonaktifkan akun.',
    };
    return <>
        <button type="button" disabled={!students.length || students.length > 100} title={students.length > 100 ? 'Kelola akun maksimal 100 siswa per tindakan. Kurangi pilihan untuk mengelola akun.' : undefined} onClick={() => {
            form.reset(); form.clearErrors();
            form.setData({ student_ids: students.map(s => s.id), action: 'logout', confirmation: '', name: students[0]?.name ?? '', nisn: students[0]?.nisn ?? '', parent_email: students[0]?.parent_email ?? '', password: '', password_confirmation: '' });
            setOpen(true);
        }} className="rounded-lg border border-indigo-300 px-3 py-2 text-xs font-semibold text-indigo-700 disabled:opacity-40">{bulk ? `Kelola terpilih (${students.length})` : 'Kelola akun'}</button>
        <Modal show={open} closeable={!form.processing} onClose={() => { if (!form.processing) { setOpen(false); form.reset(); } }} maxWidth="lg">
            <form className="space-y-4 p-6" onSubmit={event => { event.preventDefault(); form.post(route('school.students.actions'), { preserveScroll: true, onSuccess: () => { setOpen(false); form.reset(); } }); }}>
                <DialogTitle className="text-lg font-bold text-slate-900">Kelola akun siswa</DialogTitle>
                <ul className="max-h-32 overflow-auto rounded-lg bg-slate-50 p-3 text-sm text-slate-700">{students.map(s => <li key={s.id}>{s.name} · {s.nisn} · {s.attempts_count} pengerjaan</li>)}</ul>
                <label className="block text-sm font-semibold text-slate-700">Tindakan<select className="mt-1 block w-full rounded-lg border-slate-300" value={form.data.action} disabled={form.processing} onChange={e => { form.setData('action',e.target.value); form.setData('confirmation',''); form.clearErrors(); }}>{Object.entries(labels).filter(([key]) => students.length === 1 || !['edit','password'].includes(key)).map(([key,label]) => <option key={key} value={key}>{label}</option>)}</select></label>
                <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{descriptions[form.data.action]}</p>
                {form.data.action === 'edit' && <>
                    <label className="block text-sm text-slate-700">Nama<input required maxLength={255} value={form.data.name} onChange={e => form.setData('name',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                    <label className="block text-sm text-slate-700">NISN<input required inputMode="numeric" pattern="[0-9]{10}" maxLength={10} value={form.data.nisn} onChange={e => form.setData('nisn',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                    <label className="block text-sm text-slate-700">Email orang tua (opsional)<input type="email" maxLength={255} value={form.data.parent_email} onChange={e => form.setData('parent_email',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                </>}
                {form.data.action === 'password' && <>
                    <label className="block text-sm text-slate-700">Password baru<input required type="password" autoComplete="new-password" minLength={6} maxLength={72} value={form.data.password} onChange={e => form.setData('password',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                    <label className="block text-sm text-slate-700">Ulangi password<input required type="password" autoComplete="new-password" value={form.data.password_confirmation} onChange={e => form.setData('password_confirmation',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                </>}
                <label className="block text-sm font-semibold text-slate-700">Ketik KONFIRMASI untuk melanjutkan<input autoComplete="off" value={form.data.confirmation} onChange={e => form.setData('confirmation',e.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /></label>
                {Object.values(form.errors).map((error,i) => <p key={i} role="alert" className="text-sm text-rose-700">{error}</p>)}
                <div className="flex justify-end gap-3"><button type="button" disabled={form.processing} onClick={() => { setOpen(false); form.reset(); }} className="rounded-lg border px-4 py-2 text-sm text-slate-700">Batal</button><button disabled={form.processing || form.data.confirmation !== 'KONFIRMASI'} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{form.processing ? 'Memproses…' : labels[form.data.action]}</button></div>
            </form>
        </Modal>
    </>;
}
