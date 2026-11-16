const labels: Record<string, string> = {
    draft: 'Draft',
    review: 'Menunggu verifikasi',
    published: 'Terverifikasi / Terbit',
    archived: 'Diarsipkan',
};

export default function QuestionReviewStatus({ status, count, required }: { status: string; count?: number; required?: number }) {
    return (
        <span className="inline-flex flex-wrap items-center gap-2 text-xs">
            <span className={`rounded-full px-2 py-0.5 font-semibold ${status === 'published' ? 'bg-emerald-100 text-emerald-800' : status === 'review' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-900'}`}>{labels[status] || status}</span>
            {count !== undefined && required !== undefined && <span className="text-slate-500">Verifikasi {count}/{required}</span>}
        </span>
    );
}
