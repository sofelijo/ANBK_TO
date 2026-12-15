import FormattedText from '@/Components/FormattedText';
import FreeformStimulusDocument from '@/Components/FreeformStimulusDocument';
import StimulusDocument from '@/Components/StimulusDocument';
import StimulusVisual from '@/Components/StimulusVisual';
import PositionedImage from '@/Components/PositionedImage';
import type { ExamQuestion } from '@/Pages/Attempts/Show';

export type QuestionReview = ExamQuestion & {
    is_correct: boolean;
    correct_option_ids: number[];
    accepted_answers: string[];
    correct_matches: Record<string, string>;
    correct_matrix_answers: Record<string, string>;
    explanation?: string;
    explanation_image_url?: string;
    explanation_image_alt?: string;
};
const green = 'border-emerald-300 bg-emerald-50 text-emerald-900';
const red = 'border-rose-300 bg-rose-50 text-rose-900';

export default function QuestionReviewCard({ question: q, showAnswers = true, showStimulus = true, heading }: { question: QuestionReview; showAnswers?: boolean; showStimulus?: boolean; heading?: string }) {
    const selected = q.response?.option_ids ?? [];
    const visuals = q.stimulus_visuals?.length ? q.stimulus_visuals : q.stimulus_visual ? [q.stimulus_visual] : [];
    const hasStimulus = showStimulus && Boolean(q.stimulus || q.illustration_url || q.secondary_illustration_url || q.additional_illustration_urls?.length || visuals.length);
    const comparison = (label: string, given?: string, correct?: string, givenCorrect = given === correct) => <div key={label} className="rounded-xl border border-slate-200 p-3 text-sm">
        <p className="mb-2 font-medium text-slate-900"><FormattedText text={label} /></p>
        <div className={`rounded-lg border p-3 ${givenCorrect && given ? green : red}`}><span className="block text-xs font-bold">Jawabanmu</span><FormattedText text={given || 'Tidak dijawab'} className="mt-1 block" /></div>
        {(!givenCorrect || !given) && <div className={`mt-2 rounded-lg border p-3 ${green}`}><span className="block text-xs font-bold">Jawaban benar</span><FormattedText text={correct || 'Kunci jawaban belum tersedia'} className="mt-1 block" /></div>}
    </div>;
    return <article className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h3 className="text-sm font-bold text-slate-900">{heading || `Soal ${q.position}`}</h3>
            {showAnswers && <span className={`rounded-full px-3 py-1 text-xs font-bold ${q.is_correct ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'}`}>{q.is_correct ? 'Benar' : 'Perlu dipelajari'}</span>}
        </div>
        <div className={`mt-4 grid min-w-0 gap-5 ${hasStimulus ? 'lg:grid-cols-2' : ''}`}>
            {hasStimulus && <section className="min-w-0 rounded-xl border border-slate-200 bg-slate-50 p-4">
                <h4 className="text-xs font-bold uppercase tracking-wide text-indigo-600">Stimulus</h4>
                {visuals.map((visual, i) => <StimulusVisual key={i} visual={visual} className="mt-3" />)}
                {q.illustration_display?.source === 'template-svg' ? <StimulusDocument text={q.stimulus} style={q.stimulus_text_style} imagePosition={q.illustration_display?.text_position} image={<>
                    {q.illustration_url && <PositionedImage src={q.illustration_url} alt={`Stimulus soal ${q.position}`} width={q.illustration_display?.width || 800} height={q.illustration_display?.height || 450} className="my-3" />}
                    {q.secondary_illustration_url && <img loading="lazy" src={q.secondary_illustration_url} alt={q.secondary_illustration_display?.alt || 'Gambar stimulus kedua'} className="my-3 max-w-full rounded-lg" />}
                    {q.additional_illustration_urls?.map((url,i) => <img key={url} loading="lazy" src={url} alt={q.additional_illustration_displays?.[i]?.alt || 'Gambar stimulus tambahan'} className="my-3 max-w-full rounded-lg" />)}
                </>} className="mt-3" /> : <FreeformStimulusDocument readingLayout text={q.stimulus} style={q.stimulus_text_style}
                    imageUrl={q.illustration_url} imageAlt={`Stimulus soal ${q.position}`}
                    imageLayout={{x:q.illustration_display?.document_x,y:q.illustration_display?.document_y,width:q.illustration_display?.width}}
                    secondaryImageUrl={q.secondary_illustration_url} secondaryImageAlt={q.secondary_illustration_display?.alt}
                    secondaryImageLayout={{x:q.secondary_illustration_display?.document_x,y:q.secondary_illustration_display?.document_y,width:q.secondary_illustration_display?.width}}
                    additionalImages={(q.additional_illustration_urls || []).map((url,i)=>({url,alt:q.additional_illustration_displays?.[i]?.alt,layout:{x:q.additional_illustration_displays?.[i]?.document_x,y:q.additional_illustration_displays?.[i]?.document_y,width:q.additional_illustration_displays?.[i]?.width}}))}
                    className="mt-3" />}
            </section>}
            <section className="min-w-0">
                <h4 className="font-semibold leading-7 text-slate-900"><FormattedText text={q.prompt} /></h4>
                {['single_choice', 'multiple_choice'].includes(q.type) && <div className="mt-4 space-y-3">
                    {showAnswers && !selected.length && <p className="text-sm text-rose-700">Soal ini tidak dijawab.</p>}
                    {(q.options ?? []).map(option => {
                        const chosen = showAnswers && selected.includes(option.id);
                        const correct = showAnswers && (q.correct_option_ids ?? []).includes(option.id);
                        return <div key={option.id} className={`rounded-xl border p-3 ${correct ? green : chosen ? red : 'border-slate-200 text-slate-700'}`}>
                            <div className="flex items-start gap-3"><span className="font-bold">{option.label}.</span><div className="min-w-0 flex-1"><FormattedText text={option.content} />{option.image_url && <img loading="lazy" src={option.image_url} alt={option.image_alt || `Gambar pilihan ${option.label}`} className="mt-2 max-h-52 rounded-lg bg-white object-contain" />}</div></div>
                            {(chosen || correct) && <p className="mt-2 text-xs font-bold">{chosen && correct ? 'Jawabanmu benar' : chosen ? 'Jawabanmu — salah' : 'Jawaban benar'}</p>}
                        </div>;
                    })}
                </div>}
                {q.type === 'short_answer' && <div className="mt-4">{showAnswers ? comparison('Isian singkat', q.response?.text, (q.accepted_answers ?? []).join(' / '), q.is_correct) : <p className="rounded-xl border border-slate-200 p-3 text-sm text-slate-600">Jenis jawaban: isian singkat.</p>}</div>}
                {!showAnswers && q.type === 'matching' && q.matching && <div className="mt-4 grid gap-4 sm:grid-cols-2">
                    <div><h5 className="mb-2 text-sm font-semibold text-slate-900">Pernyataan</h5>{q.matching.left_items.map(item=><div key={item.id} className="mb-2 rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><FormattedText text={item.content} /></div>)}</div>
                    <div><h5 className="mb-2 text-sm font-semibold text-slate-900">Pilihan pasangan</h5>{q.matching.right_items.map(item=><div key={item.id} className="mb-2 rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><FormattedText text={item.content} /></div>)}</div>
                </div>}
                {!showAnswers && q.type === 'category_matrix' && q.matrix && <div className="mt-4 space-y-3">
                    <p className="text-sm text-slate-600">Pilihan kategori: {q.matrix.columns.map(c=>c.label).join(', ')}</p>
                    {q.matrix.rows.map(row=><div key={row.id} className="rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><FormattedText text={row.statement} />{row.image_url && <img src={row.image_url} alt={row.image_alt || 'Gambar pernyataan'} className="mt-2 max-h-52 rounded-lg bg-white object-contain" />}</div>)}
                </div>}
                {showAnswers && q.type === 'matching' && q.matching && <div className="mt-4 space-y-3">{q.matching.left_items.map(item => {
                    const givenId = q.response?.matches?.[item.id];
                    const correctId = q.correct_matches[item.id];
                    return comparison(item.content, q.matching?.right_items.find(r=>r.id===givenId)?.content, q.matching?.right_items.find(r=>r.id===correctId)?.content, Boolean(givenId) && givenId===correctId);
                })}</div>}
                {showAnswers && q.type === 'category_matrix' && q.matrix && <div className="mt-4 space-y-3">{q.matrix.rows.map(row => <div key={row.id}>
                    {row.image_url && <img loading="lazy" src={row.image_url} alt={row.image_alt || 'Gambar pernyataan'} className="mb-2 max-h-52 rounded-lg bg-white object-contain" />}
                    {comparison(row.statement, q.matrix?.columns.find(c=>c.id===q.response?.matrix_answers?.[row.id])?.label, q.matrix?.columns.find(c=>c.id===q.correct_matrix_answers[row.id])?.label)}
                </div>)}</div>}
            </section>
        </div>
        {showAnswers && <section className="mt-5 border-t border-slate-200 pt-4">
            <h4 className="text-sm font-bold text-slate-900">Pembahasan</h4>
            {q.explanation ? <FormattedText text={q.explanation} className="mt-2 block whitespace-pre-wrap text-sm leading-7 text-slate-700" /> : !q.explanation_image_url && <p className="mt-2 text-sm text-slate-500">Belum ada pembahasan tertulis untuk soal ini.</p>}
            {q.explanation_image_url && <img loading="lazy" src={q.explanation_image_url} alt={q.explanation_image_alt || 'Gambar pembahasan soal'} className="mt-3 max-h-[32rem] w-full rounded-xl border border-slate-200 bg-white object-contain" />}
        </section>}
    </article>;
}
