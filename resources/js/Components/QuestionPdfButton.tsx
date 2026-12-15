import { useState } from 'react';
import type { QuestionPdfDocument } from '@/Lib/question-pdf';

export default function QuestionPdfButton({ label, load }: { label: string; load: () => Promise<QuestionPdfDocument> }) {
    const [busy, setBusy] = useState(false);
    const [progress, setProgress] = useState('');
    const [error, setError] = useState('');
    const download = async () => {
        if (busy) return;
        setBusy(true);
        setError('');
        setProgress('Memuat soal…');
        try {
            const input = await load();
            const { downloadQuestionPdf } = await import('@/Lib/question-pdf');
            await downloadQuestionPdf(input, (current, total) => setProgress(`Membuat PDF ${current}/${total}…`));
        } catch {
            setError('PDF belum dapat dibuat. Pastikan koneksi aktif dan gambar soal sudah dapat dibuka, lalu coba lagi.');
        } finally {
            setBusy(false);
        }
    };
    return <div className="max-w-sm">
        <button type="button" onClick={download} disabled={busy} aria-busy={busy} className="inline-flex min-h-10 items-center justify-center rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-100 disabled:opacity-50">
            {busy ? progress : label}
        </button>
        {error && <p role="alert" className="mt-2 text-xs text-rose-700">{error}</p>}
    </div>;
}
