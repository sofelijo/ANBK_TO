import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type Competency = {
    id: number;
    code: string;
    domain: string;
    name: string;
    description?: string;
    grade_level: number;
    subject?: { id: number; code: string; name: string };
    parent?: { id: number; code: string; name: string };
    question_blueprints: { id: number; code: string; name: string; position: number }[];
    questions_count: number;
    children_count: number;
    can_manage: boolean;
};

export default function Index({
    competencies,
    subjects,
    filters,
}: {
    competencies: Competency[];
    subjects: { id: number; code: string; name: string }[];
    filters: { search?: string; grade_level?: string; subject_id?: string };
}) {
    const [search, setSearch] = useState(filters.search || '');
    const [gradeLevel, setGradeLevel] = useState(filters.grade_level || '');
    const [subjectId, setSubjectId] = useState(filters.subject_id || '');

    const filter = (event: FormEvent) => {
        event.preventDefault();
        router.get(
            route('competencies.index'),
            { search, grade_level: gradeLevel, subject_id: subjectId },
            { preserveState: true, replace: true },
        );
    };

    const clearFilters = () => {
        setSearch('');
        setGradeLevel('');
        setSubjectId('');
        router.get(route('competencies.index'), {}, { replace: true });
    };

    const remove = (competency: Competency) => {
        if (
            window.confirm(
                `Hapus ${competency.parent ? 'subkompetensi' : 'kompetensi'} ${competency.code} · ${competency.name}?`,
            )
        ) {
            router.delete(route('competencies.destroy', competency.id), {
                preserveScroll: true,
            });
        }
    };

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <p className="text-sm font-medium text-emerald-600">
                            Klasifikasi Bank Soal
                        </p>
                        <h1 className="mt-1 text-2xl font-bold text-slate-900">
                            Kompetensi, Subkompetensi & Tipe Soal
                        </h1>
                    </div>
                    <div className="flex flex-wrap gap-2"><Link href={route('question-types.index')} className="inline-flex justify-center rounded-xl border border-indigo-200 bg-white px-5 py-3 text-sm font-bold text-indigo-700">Tipe Soal B. Indonesia</Link><Link href={route('competencies.create')} className="inline-flex justify-center rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white hover:bg-emerald-500">Tambah kompetensi</Link></div>
                </div>
            }
        >
            <Head title="Kompetensi" />

            <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
                <form
                    onSubmit={filter}
                    className="toa-filter-grid grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_200px_160px_auto]"
                >
                    <input
                        type="search" aria-label="Cari kompetensi"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Cari kode, nama, atau domain…"
                        className="rounded-xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500"
                    />
                    <select value={subjectId} onChange={(event) => setSubjectId(event.target.value)} className="rounded-xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                        <option value="">Semua mata pelajaran</option>
                        {subjects.map((subject) => <option key={subject.id} value={subject.id}>{subject.code} · {subject.name}</option>)}
                    </select>
                    <select
                        value={gradeLevel}
                        onChange={(event) => setGradeLevel(event.target.value)}
                        className="rounded-xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500"
                    >
                        <option value="">Semua kelas</option>
                        <option value="6">Kelas 6</option>
                        <option value="9">Kelas 9</option>
                        <option value="12">Kelas 12</option>
                    </select>
                    <div className="toa-filter-actions flex gap-2">
                        <button
                            type="submit"
                            className="flex-1 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white"
                        >
                            Terapkan
                        </button>
                        {(filters.search || filters.grade_level || filters.subject_id) && (
                            <button
                                type="button"
                                onClick={clearFilters}
                                className="rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-600"
                            >
                                Reset
                            </button>
                        )}
                    </div>
                </form>

                <div className="mt-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    {competencies.length === 0 ? (
                        <div className="p-6 text-center sm:p-12">
                            <p className="font-semibold text-slate-800">
                                Belum ada kompetensi
                            </p>
                            <p className="mt-1 text-sm text-slate-500">
                                Tambahkan kompetensi pertama untuk digunakan pada
                                bank soal.
                            </p>
                        </div>
                    ) : (
                        <div className="toa-record-region overflow-x-auto">
                            <table role="table" className="toa-record-table min-w-full divide-y divide-slate-200">
                                <thead role="rowgroup" className="bg-slate-50">
                                    <tr role="row" className="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <th role="columnheader" className="px-5 py-4">Kompetensi</th>
                                        <th role="columnheader" className="px-5 py-4">Mata Pelajaran</th>
                                        <th role="columnheader" className="px-5 py-4">Domain</th>
                                        <th role="columnheader" className="px-5 py-4">Jenjang</th>
                                        <th role="columnheader" className="px-5 py-4">Penggunaan</th>
                                        <th role="columnheader" className="px-5 py-4 text-right">
                                            Aksi
                                        </th>
                                    </tr>
                                </thead>
                                <tbody role="rowgroup" className="divide-y divide-slate-100">
                                    {competencies.map((competency) => {
                                        const isSub = !!competency.parent;
                                        return (
                                            <tr role="row"
                                                key={competency.id}
                                                className={`align-top transition-colors ${
                                                    isSub
                                                        ? 'bg-slate-50/40 hover:bg-slate-100/60'
                                                        : 'bg-white hover:bg-slate-50 font-medium'
                                                }`}
                                            >
                                                <td role="cell" data-label="Kompetensi" data-record-title="true" className={`py-4 pr-5 ${isSub ? 'pl-10 sm:pl-12' : 'px-5'}`}>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span
                                                            className={`rounded-md px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wider ${
                                                                isSub
                                                                    ? 'bg-indigo-100 text-indigo-800 border border-indigo-200'
                                                                    : 'bg-emerald-100 text-emerald-800 border border-emerald-200'
                                                            }`}
                                                        >
                                                            {isSub ? 'Subkompetensi' : 'Kompetensi Utama'}
                                                        </span>
                                                        <span className="rounded-lg bg-slate-100 px-2 py-0.5 font-mono text-xs font-bold text-slate-700">
                                                            {competency.code}
                                                        </span>
                                                        {!competency.can_manage && (
                                                            <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-slate-500">
                                                                Global
                                                            </span>
                                                        )}
                                                    </div>

                                                    <div className={isSub ? 'mt-2 border-l-2 border-indigo-400 pl-3' : 'mt-2'}>
                                                        <p className={`text-slate-900 ${isSub ? 'font-bold text-sm text-indigo-950' : 'font-extrabold text-base'}`}>
                                                            {isSub ? `↳ ${competency.name}` : competency.name}
                                                        </p>
                                                        {competency.parent && (
                                                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs text-slate-600 bg-indigo-50/70 border border-indigo-100 px-2.5 py-1 rounded-lg w-fit">
                                                                <span className="font-semibold text-indigo-600">Kompetensi Induk:</span>
                                                                <span className="font-bold text-slate-900">{competency.parent.name}</span>
                                                            </div>
                                                        )}
                                                        {competency.subject?.code === 'BIND' && competency.question_blueprints.length > 0 && <div className="mt-3 grid gap-1.5">
                                                            {competency.question_blueprints.map((blueprint, index) => <div key={blueprint.id} className="flex items-center gap-2 text-xs">
                                                                <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-indigo-100 font-bold text-indigo-700">{index + 1}</span>
                                                                <span className="rounded-md bg-indigo-50 px-2 py-1 font-medium text-indigo-800" title={blueprint.code}>{blueprint.name}</span>
                                                            </div>)}
                                                        </div>}
                                                    </div>
                                                </td>
                                            <td role="cell" data-label="Mata Pelajaran" className="px-5 py-4 text-sm text-slate-600">
                                                {competency.subject ? `${competency.subject.code} · ${competency.subject.name}` : '-'}
                                            </td>
                                            <td role="cell" data-label="Domain" className="px-5 py-4 text-sm text-slate-600">
                                                {competency.domain}
                                            </td>
                                            <td role="cell" data-label="Jenjang" className="px-5 py-4 text-sm text-slate-600">
                                                Kelas {competency.grade_level}
                                            </td>
                                            <td role="cell" data-label="Penggunaan" data-record-wide="true" className="px-5 py-4 text-sm text-slate-600">
                                                <p>
                                                    {competency.questions_count}{' '}
                                                    soal
                                                </p>
                                                {competency.children_count > 0 && (
                                                    <p className="mt-1 text-xs text-slate-400">
                                                        {
                                                            competency.children_count
                                                        }{' '}
                                                        subkompetensi
                                                    </p>
                                                )}
                                                {competency.subject?.code === 'BIND' && competency.question_blueprints.length > 0 && <p className="mt-1 text-xs text-indigo-500">{competency.question_blueprints.length} tipe soal</p>}
                                            </td>
                                            <td role="cell" data-label="Aksi" data-record-wide="true" className="px-5 py-4">
                                                {competency.can_manage ? (
                                                    <div className="flex justify-end gap-2">
                                                        {!competency.parent && competency.subject?.code !== 'BIND' && (
                                                            <Link
                                                                href={route('competencies.create', { parent_id: competency.id })}
                                                                className="rounded-lg border border-emerald-200 px-3 py-2 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                                                            >
                                                                + Subkompetensi
                                                            </Link>
                                                        )}
                                                        <Link
                                                            href={route(
                                                                'competencies.edit',
                                                                competency.id,
                                                            )}
                                                            className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                                        >
                                                            Edit
                                                        </Link>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                remove(competency)
                                                            }
                                                            className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-600 hover:bg-rose-50"
                                                        >
                                                            Hapus
                                                        </button>
                                                    </div>
                                                ) : (
                                                    <p className="text-right text-xs text-slate-400">
                                                        Hanya baca
                                                    </p>
                                                )}
                                            </td>
                                        </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
