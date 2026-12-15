import { createRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import { jsPDF } from 'jspdf';
import html2canvas from 'html2canvas';
import QuestionReviewCard, { type QuestionReview } from '@/Components/QuestionReviewCard';
import type { ExamQuestion } from '@/Pages/Attempts/Show';
import { groupQuestionPdfStimuli, questionPdfHasContent, questionPdfPageEnd } from './question-pdf-pages.mjs';

export type QuestionPdfDocument = {
    title: string;
    questions: (ExamQuestion | QuestionReview)[];
    showAnswers?: boolean;
};

async function imageData(url: string): Promise<string> {
    const response = await fetch(url, { signal: AbortSignal.timeout(20000) });
    if (!response.ok) throw new Error('Gambar soal belum dapat dimuat. Coba unduh kembali.');
    const blob = await response.blob();
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(new Error('Gambar soal tidak dapat dibaca.'));
        reader.readAsDataURL(blob);
    });
}

export async function createQuestionPdf(input: QuestionPdfDocument, progress: (current: number, total: number) => void): Promise<jsPDF> {
    if (!input.questions.length) throw new Error('Belum ada soal yang dapat diunduh.');
    const host = document.createElement('div');
    // Capture a desktop-sized, light document without changing the visible page.
    host.style.cssText = 'position:fixed;left:0;top:0;width:794px;z-index:-2147483647;pointer-events:none;background:white;color:#0f172a;';
    host.className = 'toa-question-pdf';
    host.setAttribute('aria-hidden', 'true');
    document.body.append(host);
    const root = createRoot(host);
    const images = new Map<string, string>();
    const pdf = new jsPDF({ unit: 'mm', format: 'a4', compress: true });
    const label = input.showAnswers ? 'Pembahasan' : 'Soal paket';
    pdf.setProperties({ title: `${label} - ${input.title}`, author: 'TOA - Try Out Adaptif' });
    const margin = 12;
    const width = 186;
    const top = 36;
    const height = 247;
    try {
        let index = 0;
        for (const group of groupQuestionPdfStimuli(input.questions)) {
            const endIndex = index + group.length;
            progress(endIndex, input.questions.length);
            flushSync(() => root.render(<div className="space-y-4">{group.map((question, offset) => <QuestionReviewCard key={question.id} question={question as QuestionReview} showAnswers={Boolean(input.showAnswers)} showStimulus={offset === 0} />)}</div>));
            for (const img of Array.from(host.querySelectorAll('img'))) {
                img.loading = 'eager';
                const url = img.src;
                if (!images.has(url)) images.set(url, await imageData(url));
                img.src = images.get(url)!;
                await img.decode();
            }
            await document.fonts.ready;
            await new Promise<void>(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));
            const canvas = await html2canvas(host, {
                scale: 2, useCORS: true, backgroundColor: '#ffffff', logging: false,
                windowWidth: 1024, windowHeight: 1400,
                onclone: cloned => { cloned.documentElement.classList.remove('dark'); cloned.documentElement.style.colorScheme = 'light'; },
            });
            const context = canvas.getContext('2d');
            if (!context) throw new Error('Browser tidak dapat membuat PDF.');
            const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
            const pageHeight = Math.floor(canvas.width * height / width);
            let start = 0;
            while (start < canvas.height) {
                if (start > 0 && !questionPdfHasContent(pixels, start)) break;
                if (index > 0 || start > 0) pdf.addPage();
                pdf.setTextColor(15, 23, 42);
                pdf.setFont('helvetica', 'bold');
                pdf.setFontSize(11);
                pdf.text('TOA - Try Out Adaptif', margin, 13);
                pdf.setFont('helvetica', 'normal');
                pdf.setFontSize(9);
                const title: string[] = pdf.splitTextToSize(`${label}: ${input.title}`.replace(/[\u2010-\u2015]/g, '-'), width);
                pdf.text(title.slice(0, 2), margin, 19);
                pdf.text(`Soal ${index + 1}${group.length > 1 ? `-${endIndex}` : ''} dari ${input.questions.length}${start ? ' (lanjutan)' : ''}`, margin, 30);
                const end = questionPdfPageEnd(pixels, start, pageHeight);
                const slice = document.createElement('canvas');
                slice.width = canvas.width;
                slice.height = end - start;
                const sliceContext = slice.getContext('2d');
                if (!sliceContext) throw new Error('Browser tidak dapat membuat halaman PDF.');
                sliceContext.drawImage(canvas, 0, start, canvas.width, end - start, 0, 0, slice.width, slice.height);
                pdf.addImage(slice.toDataURL('image/jpeg', 0.94), 'JPEG', margin, top, width, slice.height * width / slice.width, undefined, 'FAST');
                slice.width = slice.height = 0;
                start = end;
            }
            canvas.width = canvas.height = 0;
            index = endIndex;
        }
        for (let page = 1; page <= pdf.getNumberOfPages(); page++) {
            pdf.setPage(page);
            pdf.setFontSize(8);
            pdf.setTextColor(100, 116, 139);
            pdf.text(`${page} / ${pdf.getNumberOfPages()}`, 198, 290, { align: 'right' });
        }
        return pdf;
    } finally {
        root.unmount();
        host.remove();
        images.clear();
    }
}

export async function downloadQuestionPdf(input: QuestionPdfDocument, progress: (current: number, total: number) => void): Promise<void> {
    const pdf = await createQuestionPdf(input, progress);
    const filename = `${input.showAnswers ? 'pembahasan' : 'soal-paket'}-${input.title}`.replace(/[^a-zA-Z0-9_-]+/g, '-').replace(/-+/g, '-');
    pdf.save(`toa-${filename}.pdf`);
}
