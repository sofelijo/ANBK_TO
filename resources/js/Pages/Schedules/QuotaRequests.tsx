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
    return <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pelaksanaan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Pengajuan Kuota</h1></div>}>
        <Head title="Pengajuan Kuota" />
        <div className="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <Link href={route('schedules.index')} className="inline-block text-sm font-semibold text-indigo-700 hover:text-indigo-500">← Kembali ke jadwal sekolah</Link>
            <QuotaPanel assessments={assessments} quotas={schoolQuotas} requests={quotaRequests} isAdmin={isAdmin} selectedAssessmentId={assessments.some(assessment => assessment.id === selectedAssessmentId) ? selectedAssessmentId : 0} />
        </div>
    </AuthenticatedLayout>;
}
