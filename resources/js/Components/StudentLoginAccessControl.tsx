import InputError from '@/Components/InputError';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';

type Student = {
    id: number;
    name: string;
    student_login_restricted: boolean;
    student_login_schedule_id: number | null;
    login_schedule_label: string | null;
};

export default function StudentLoginAccessControl({ student, schedules, canManage }: {
    student: Student;
    schedules: { id: number; label: string }[];
    canManage: boolean;
}) {
    const form = useForm({ restricted: student.student_login_restricted, schedule_id: student.student_login_schedule_id });
    useEffect(() => {
        form.setData({ restricted: student.student_login_restricted, schedule_id: student.student_login_schedule_id });
    }, [student.student_login_restricted, student.student_login_schedule_id]);
    const changed = form.data.restricted !== student.student_login_restricted || form.data.schedule_id !== student.student_login_schedule_id;
    const missingSchedule = student.student_login_restricted && !schedules.some(schedule => schedule.id === student.student_login_schedule_id);

    if (!canManage) return <p className="text-xs text-slate-600">{student.student_login_restricted ? student.login_schedule_label || 'Dibatasi · sesi tidak tersedia' : 'Bebas login'}</p>;

    return <form className="w-full min-w-0 max-w-xs space-y-2 md:min-w-64" onSubmit={event => {
        event.preventDefault();
        form.patch(route('school.students.login-access.update', student.id), { preserveScroll: true });
    }}>
        <select aria-label={`Akses login ${student.name}`} disabled={form.processing}
            value={form.data.restricted ? String(form.data.schedule_id ?? 'missing') : 'free'}
            onChange={event => { form.clearErrors(); form.setData({ restricted: event.target.value !== 'free', schedule_id: event.target.value === 'free' ? null : Number(event.target.value) }); }}
            className="block w-full rounded-lg border-slate-300 text-xs">
            <option value="free">Bebas login</option>
            {missingSchedule && <option disabled value={String(student.student_login_schedule_id ?? 'missing')}>{student.login_schedule_label || 'Sesi tidak tersedia — pilih ulang'}</option>}
            {schedules.map(schedule => <option key={schedule.id} value={schedule.id}>Hanya {schedule.label}</option>)}
        </select>
        {schedules.length === 0 && <p className="text-xs text-slate-500">Belum ada sesi sekolah yang tersedia untuk kelas siswa ini.</p>}
        <InputError message={form.errors.schedule_id || form.errors.restricted} />
        {changed && <button disabled={form.processing} className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50">{form.processing ? 'Menyimpan…' : 'Simpan akses login'}</button>}
    </form>;
}
