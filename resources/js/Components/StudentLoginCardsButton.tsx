import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import StudentLoginCardsPreview, { StudentLoginCard } from '@/Components/StudentLoginCardsPreview';
import { DialogTitle } from '@headlessui/react';
import axios from 'axios';
import { FormEvent, useEffect, useRef, useState } from 'react';

type Student = { id: number; name: string; nisn?: string };

export default function StudentLoginCardsButton({ students, label = 'Cetak kartu login', disabled = false }: { students: Student[]; label?: string; disabled?: boolean }) {
    const [open, setOpen] = useState(false);
    const [entries, setEntries] = useState<(Student & { password: string })[]>([]);
    const [commonPassword, setCommonPassword] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [preview, setPreview] = useState<{ cards: StudentLoginCard[]; loginUrl: string } | null>(null);
    const pending = useRef<AbortController | null>(null);
    useEffect(() => () => pending.current?.abort(), []);

    const clear = () => { setEntries([]); setCommonPassword(''); setErrors({}); };
    const close = () => { if (!processing) { setOpen(false); clear(); } };
    const prepare = async (event: FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        setErrors({});
        pending.current = new AbortController();
        let offset = 0;
        try {
            const cards: StudentLoginCard[] = [];
            let loginUrl = '';
            for (; offset < entries.length; offset += 100) {
                const response = await axios.post<{ cards: StudentLoginCard[]; loginUrl: string }>(route('school.students.login-cards'), {
                    students: entries.slice(offset, offset + 100).map(({ id, password }) => ({ id, password })),
                }, { signal: pending.current.signal, headers: { Accept: 'application/json' } });
                cards.push(...response.data.cards);
                loginUrl = response.data.loginUrl;
            }
            setPreview({ cards, loginUrl });
            setOpen(false);
            clear();
        } catch (error) {
            if (axios.isCancel(error)) return;
            if (axios.isAxiosError(error) && error.response?.status === 422) {
                const validation = error.response.data.errors as Record<string, string[]>;
                setErrors(Object.fromEntries(Object.entries(validation).map(([key, messages]) => [
                    key.replace(/^students\.(\d+)\./, (_, index) => `students.${Number(index) + offset}.`), messages[0],
                ])));
            } else {
                setErrors({ form: 'Belum dapat menyiapkan kartu. Periksa koneksi dan pastikan sesi login operator masih aktif, lalu coba lagi.' });
            }
        } finally {
            setProcessing(false);
            pending.current = null;
        }
    };

    return <>
        <button type="button" disabled={disabled || !students.length} onClick={() => {
            setEntries(students.map(student => ({ ...student, password: '' })));
            setCommonPassword(''); setErrors({}); setOpen(true);
        }} className="rounded-lg border border-emerald-300 px-3 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-50 disabled:opacity-40">{label}</button>
        {!preview && <Modal show={open} maxWidth="2xl" closeable={!processing} onClose={close}>
            <form onSubmit={prepare} className="space-y-5 p-6">
                <div><DialogTitle className="text-lg font-bold text-slate-900">Cetak kartu login siswa</DialogTitle><p className="mt-2 text-sm leading-6 text-slate-600">Isi password lama yang dibagikan kepada siswa. Sistem memeriksa kecocokannya sebelum menampilkan kartu. Password akun tidak diubah.</p></div>
                <fieldset disabled={processing} className="rounded-lg bg-emerald-50 p-4">
                    <label htmlFor="card-common-password" className="text-sm font-semibold text-slate-800">Password yang sama untuk semua siswa (opsional)</label>
                    <div className="mt-2 flex flex-wrap gap-2"><input id="card-common-password" type="password" autoComplete="off" maxLength={72} value={commonPassword} onChange={event => setCommonPassword(event.target.value)} className="min-w-0 flex-1 rounded-lg border-slate-300" /><button type="button" disabled={!commonPassword} onClick={() => {
                        setEntries(items => items.map(item => ({ ...item, password: commonPassword }))); setErrors({});
                    }} className="rounded-lg border border-emerald-300 bg-white px-3 py-2 text-sm font-semibold text-emerald-800 disabled:opacity-40">Isi ke semua siswa</button></div>
                </fieldset>
                <div className="max-h-80 space-y-3 overflow-y-auto pr-1">{entries.map((student, index) => <div key={student.id} className="rounded-lg border border-slate-200 p-3">
                    <label className="block text-sm font-semibold text-slate-900">{student.name}<span className="ml-2 font-mono text-xs font-normal text-slate-500">NISN {student.nisn || '-'}</span><input required type="password" autoComplete="off" aria-label={`Password ${student.name}`} disabled={processing} maxLength={72} value={student.password} onChange={event => {
                        setEntries(items => items.map(item => item.id === student.id ? { ...item, password: event.target.value } : item));
                    }} className="mt-2 block w-full rounded-lg border-slate-300 text-sm font-normal" placeholder="Password siswa saat ini" /></label>
                    <InputError message={errors[`students.${index}.password`] || errors[`students.${index}.id`]} />
                </div>)}</div>
                <p className="text-xs leading-5 text-slate-500">{entries.length} kartu, sekitar 9 × 5 cm. Sekitar 10 kartu per lembar A4. Jika lupa password, gunakan Kelola akun untuk meresetnya terlebih dahulu.</p>
                <InputError message={errors.form || errors.students} />
                <div className="flex justify-end gap-3"><button type="button" disabled={processing} onClick={close} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Batal</button><button disabled={processing || !entries.length} className="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{processing ? 'Memeriksa password…' : 'Pratinjau kartu'}</button></div>
            </form>
        </Modal>}
        {preview && <StudentLoginCardsPreview cards={preview.cards} loginUrl={preview.loginUrl} onClose={() => setPreview(null)} />}
    </>;
}
