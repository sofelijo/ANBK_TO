import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import QuotaPanel, { QuotaRequest, SchoolQuota } from './QuotaPanel';

type Props = {
    assessments: { id: number; title: string; grade_level: number }[];
    schoolQuotas: SchoolQuota[];
    quotaRequests: QuotaRequest[];
    isAdmin: boolean;
    selectedAssessmentId: number;
};

export default function QuotaRequests({ assessments, schoolQuotas, quotaRequests, isAdmin, selectedAssessmentId }: Props) {
    return <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pelaksanaan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Pengajuan Kuota</h1><p className="mt-1 text-sm text-slate-500">{isAdmin ? "Tinjau kebutuhan tambahan peserta sekolah dan pantau keputusannya." : "Kelola tambahan kuota peserta dan pantau pengajuan sekolah."}</p></div>}>
        <Head title="Pengajuan Kuota" />
        <div className="mx-auto max-w-7xl space-y-3 px-4 py-4 sm:space-y-6 sm:py-8 sm:px-6 lg:px-8">
            <Link href={route('schedules.index')} className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50">← <span className="sm:hidden">Jadwal sekolah</span><span className="hidden sm:inline">Kembali ke jadwal sekolah</span></Link>
            <QuotaPanel assessments={assessments} quotas={schoolQuotas} requests={quotaRequests} isAdmin={isAdmin} selectedAssessmentId={assessments.some(assessment => assessment.id === selectedAssessmentId) ? selectedAssessmentId : 0} />
        </div>
    </AuthenticatedLayout>;
}
