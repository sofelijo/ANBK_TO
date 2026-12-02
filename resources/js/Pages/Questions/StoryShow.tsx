import QuestionStimulus, { QuestionStimulusData } from '@/Components/QuestionStimulus';
import InlineQuestionEditor, { InlineEditableQuestion } from '@/Components/InlineQuestionEditor';
import FormattedText from '@/Components/FormattedText';
import Modal from '@/Components/Modal';
import { StimulusEditorImage, stimulusPlainText } from '@/Components/StimulusEditor';
import SharedQuestionEditor, { ExistingQuestion, QuestionForm, StimulusSvgTemplateOption } from '@/Pages/Questions/Create';
import { StimulusTextStyle } from '@/Components/StimulusText';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import { FormEvent, useEffect, useMemo, useState } from 'react';

type Generation = {
    id: number;
    status: 'pending' | 'processing' | 'completed' | 'failed';
    request_payload: { source?: 'ai' | 'manual'; subject_id?: number; theme: string; format?: 'direct' | 'story'; question_style?: 'direct' | 'reasoning'; use_illustration?: boolean; has_stimulus_image?: boolean; illustration_mode?: 'lite' | 'pro'; paragraph_count?: number; question_count?: number };
    result_payload?: { title: string; format?: 'direct' | 'story'; story?: string; visual_description?: string; visual_spec?: Record<string, unknown> | null; paragraph_count?: number; question_count: number };
    error?: string;
};

type Question = InlineEditableQuestion & QuestionStimulusData & {
    id: number;
    title?: string;
    prompt: string;
    stimulus?: string;
    status: string;
    can_delete?: boolean;
    can_edit?: boolean;
    difficulty: number;
    grade_level: number;
    explanation?: string;
    illustration_url?: string;
    option_image_urls?: (string | null)[];
    matrix_row_image_urls?: Record<string, string>;
    explanation_image_url?: string;
    metadata?: {
        accepted_answers?: string[];
        illustration?: { alt?: string };
        matching_pairs?: { left_id: string; left: string; right_id: string; right: string }[];
        matching_distractors?: { id: string; content: string }[];
        matrix_columns?: { id: string; label: string }[];
        matrix_rows?: { id: string; statement: string; correct_column_id: string; illustration?: { alt?: string } }[];
        option_illustrations?: ({ alt?: string } | null)[];
    };
    competency: { code: string; name: string; grade_level: number; subject?: { code: string } };
    question_blueprint?: { id: number; code: string; name: string };
    author: { name: string };
    approver?: { name: string };
    approved_at?: string;
    options: { id: number; label: string; content: string; is_correct: boolean }[];
    verification: {
        required: number;
        count: number;
        remaining: number;
        currentUserVerified: boolean;
        verifiers: { id: number | null; name: string; verifiedAt: string }[];
    };
};

type Illustration = {
    id: number;
    status: 'pending' | 'processing' | 'completed' | 'failed';
    result_payload?: { batch_state?: string; fallback_used?: boolean };
    error?: string;
};

type DuplicateCandidate = {
    id: number;
    title?: string;
    prompt: string;
    status: string;
    competency: string;
    similarity: number;
    blocking: boolean;
};

type AvailableCompetency = {
    id: number;
    code: string;
    name: string;
    grade_level: number;
};

type AvailableBlueprint = {
    id: number;
    code: string;
    name: string;
    description?: string;
};

type PackageOption = { id: number; title: string; status: string; bundleQuestionsCount?: number };

type QuestionTypeOption = {
    value: string;
    label: string;
    description?: string;
    active?: boolean;
};

const QUESTION_TYPE_DISPLAY_LABELS: Record<string, string> = {
    single_choice: 'Pilihan Ganda Biasa',
    multiple_choice: 'Pilihan Ganda Kompleks',
    category_matrix: 'Tabel Pernyataan Benar/Salah',
    matching: 'Menjodohkan',
    short_answer: 'Isian Singkat',
};

export default function StoryShow({
    generation,
    subjectCode,
    questions,
    illustration,
    canVerify,
    verificationLocked = false,
    canSubmitForReview = false,
    canRevertToDraft = false,
    isAuthor = false,
    draftEditUrl = null,
    canDeleteBundle = false,
    canEditStimulus = false,
    stimulusSvgTemplates = [],
    availableCompetencies = [],
    availableBlueprints = [],
    questionTypes = [],
    canAddToPackage = false,
    packageUsage = [],
    availablePackages = [],
}: {
    generation: Generation;
    subjectCode?: string | null;
    questions: Question[];
    illustration?: Illustration;
    canVerify: boolean;
    verificationLocked?: boolean;
    canSubmitForReview?: boolean;
    canRevertToDraft?: boolean;
    isAuthor?: boolean;
    draftEditUrl?: string | null;
    canDeleteBundle?: boolean;
    canEditStimulus?: boolean;
    stimulusSvgTemplates?: StimulusSvgTemplateOption[];
    availableCompetencies?: AvailableCompetency[];
    availableBlueprints?: AvailableBlueprint[];
    questionTypes?: QuestionTypeOption[];
    canAddToPackage?: boolean;
    packageUsage?: PackageOption[];
    availablePackages?: PackageOption[];
}) {
    const [selectedPackageId, setSelectedPackageId] = useState<number | ''>('');
    const [addingToPackage, setAddingToPackage] = useState(false);
    const [packageError, setPackageError] = useState('');
    const addBundleToPackage = () => {
        if (!selectedPackageId || addingToPackage) return;
        setAddingToPackage(true);
        setPackageError('');
        router.post(route('assessments.questions.attach', selectedPackageId), { story_generation_id: generation.id }, {
            preserveScroll: true,
            onSuccess: () => setSelectedPackageId(''),
            onError: (errors) => setPackageError(Object.values(errors).join(' ')),
            onFinish: () => setAddingToPackage(false),
        });
    };
    const activeQuestionTypes = useMemo(() => {
        if (questionTypes && questionTypes.length > 0) {
            return questionTypes.filter((t) => t.active !== false);
        }
        return [
            { value: 'single_choice', label: 'Pilihan Ganda Biasa', active: true },
            { value: 'multiple_choice', label: 'Pilihan Ganda Kompleks', active: true },
            { value: 'category_matrix', label: 'Tabel Pernyataan Benar/Salah', active: true },
            { value: 'matching', label: 'Menjodohkan', active: true },
            { value: 'short_answer', label: 'Isian Singkat', active: true },
        ];
    }, [questionTypes]);

    const activeManualTypes = useMemo(() => {
        return activeQuestionTypes.filter((t) => ['single_choice', 'multiple_choice'].includes(t.value));
    }, [activeQuestionTypes]);

    const waiting = generation.status === 'pending' || generation.status === 'processing';
    const storyMode = generation.request_payload.format !== 'direct';
    const manualBundle = generation.request_payload.source === 'manual';
    const hasRecoverableVisualSpec = Boolean(generation.result_payload?.visual_spec);
    const illustrationRequested = (!manualBundle && storyMode) || generation.request_payload.use_illustration === true || hasRecoverableVisualSpec;
    const routePrefix = storyMode ? 'story-questions' : 'ai-questions';
    const illustrationWaiting = illustration?.status === 'pending' || illustration?.status === 'processing';
    const [publishing, setPublishing] = useState(false);
    const [submittingForReview, setSubmittingForReview] = useState(false);
    const [revertingToDraft, setRevertingToDraft] = useState(false);
    const [togglingQuestionId, setTogglingQuestionId] = useState<number | null>(null);
    const [requestingIllustration, setRequestingIllustration] = useState(false);
    const [editingQuestionId, setEditingQuestionId] = useState<number | null>(null);
    const [verifyingQuestionId, setVerifyingQuestionId] = useState<number | null>(null);
    const [checkingQuestionId, setCheckingQuestionId] = useState<number | null>(null);
    const [duplicateResult, setDuplicateResult] = useState<{ questionId: number; blocking: boolean; candidates: DuplicateCandidate[] } | null>(null);
    const [questionActionMenuId, setQuestionActionMenuId] = useState<number | null>(null);
    // Mode Edit Stimulus
    const [editingStimulus, setEditingStimulus] = useState(false);
    const [stimulusTitle, setStimulusTitle] = useState(generation.result_payload?.title || '');
    const [stimulusStory, setStimulusStory] = useState(generation.result_payload?.story || '');
    const [savingStimulus, setSavingStimulus] = useState(false);
    const [mathStimulus, setMathStimulus] = useState<QuestionForm | null>(null);
    const [stimulusImages, setStimulusImages] = useState<StimulusEditorImage[]>([]);
    const [stimulusStyle, setStimulusStyle] = useState<StimulusTextStyle>({});
    const [stimulusError, setStimulusError] = useState('');
    const startStimulusEdit = () => {
        const question = questions[0];
        const metadata = question?.metadata;
        const candidates = [
            { url: question?.illustration_url, layout: metadata?.illustration },
            { url: question?.secondary_illustration_url, layout: metadata?.secondary_illustration },
            ...(question?.additional_illustration_urls || []).map((url, index) => ({ url, layout: metadata?.additional_illustrations?.[index] })),
        ].filter((image) => image.url);
        setStimulusImages(candidates.map((image, index) => ({
            id: `saved-${index}`, retained_index: index, file: null, url: image.url!,
            alt: image.layout?.alt || '', x: image.layout?.document_x ?? 8,
            y: image.layout?.document_y ?? 18, width: image.layout?.display_width ?? 320,
        })));
        setStimulusStyle(metadata?.stimulus_text_style || {});
        setStimulusTitle(generation.result_payload?.title || '');
        setStimulusStory(generation.result_payload?.story || '');
        setStimulusError('');
        setEditingStimulus(true);
    };


    // Hapus Bundle, Tambah Soal, Generate Ulang Soal
    const [deletionError, setDeletionError] = useState('');
    const [verificationError, setVerificationError] = useState('');
    const [deletingBundle, setDeletingBundle] = useState(false);
    const [showAddQuestionModal, setShowAddQuestionModal] = useState<'ai' | 'manual' | null>(null);
    const [generatingAiQuestion, setGeneratingAiQuestion] = useState(false);
    const [addingManualQuestion, setAddingManualQuestion] = useState(false);
    const [showRegenerateModal, setShowRegenerateModal] = useState<number | null>(null);
    const [regeneratingQuestionId, setRegeneratingQuestionId] = useState<number | null>(null);
    const [regenerateInstruction, setRegenerateInstruction] = useState('');

    // Form Tambah Soal via AI
    const [aiForm, setAiForm] = useState({
        competency_id: availableCompetencies[0]?.id ? String(availableCompetencies[0].id) : '',
        question_blueprint_id: '',
        answer_format: activeQuestionTypes[0]?.value || 'single_choice',
        difficulty: 2,
        cognitive_level: 'Pemahaman Inferensial (Level 2)',
        instruction: '',
    });

    // Form Tambah Soal Manual
    const [manualForm, setManualForm] = useState({
        competency_id: availableCompetencies[0]?.id ? String(availableCompetencies[0].id) : '',
        question_blueprint_id: '',
        type: (activeManualTypes[0]?.value || 'single_choice') as 'single_choice' | 'multiple_choice',
        prompt: '',
        explanation: '',
        difficulty: 2,
        cognitive_level: 'Pemahaman Inferensial (Level 2)',
        options: [
            { label: 'A', content: '', is_correct: true },
            { label: 'B', content: '', is_correct: false },
            { label: 'C', content: '', is_correct: false },
            { label: 'D', content: '', is_correct: false },
        ],
    });
    const manualOptionLabel = (index: number) => subjectCode === 'BIND' && manualForm.type === 'multiple_choice' ? String(index + 1) : manualForm.options[index].label;

    useEffect(() => {
        if (activeQuestionTypes.length > 0 && !activeQuestionTypes.some((t) => t.value === aiForm.answer_format)) {
            setAiForm((prev) => ({ ...prev, answer_format: activeQuestionTypes[0].value }));
        }
    }, [activeQuestionTypes]);

    useEffect(() => {
        if (activeManualTypes.length > 0 && !activeManualTypes.some((t) => t.value === manualForm.type)) {
            setManualForm((prev) => ({ ...prev, type: activeManualTypes[0].value as 'single_choice' | 'multiple_choice' }));
        }
    }, [activeManualTypes]);

    useEffect(() => {
        if (availableCompetencies.length > 0 && !aiForm.competency_id) {
            setAiForm((prev) => ({ ...prev, competency_id: String(availableCompetencies[0].id) }));
            setManualForm((prev) => ({ ...prev, competency_id: String(availableCompetencies[0].id) }));
        }
    }, [availableCompetencies]);

    useEffect(() => {
        setStimulusTitle(generation.result_payload?.title || '');
        setStimulusStory(generation.result_payload?.story || '');
    }, [generation.result_payload?.title, generation.result_payload?.story]);

    const publishedCount = questions.filter((question) => question.status === 'published').length;
    const unpublishedCount = questions.length - publishedCount;
    const allArchived = questions.length > 0 && questions.every((question) => question.status === 'archived');
    const allPublished = questions.length > 0 && unpublishedCount === 0;
    const allVerifiedByCurrentUser = questions.length > 0 && questions.every((question) => question.verification.currentUserVerified);
    const saveStimulus = (e: FormEvent) => {
        e.preventDefault();
        if (savingStimulus) return;

        router.post(
            route(`${routePrefix}.update-stimulus`, generation.id),
            { _method: 'put', title: stimulusTitle, story: stimulusStory, math_stimulus: Boolean(mathStimulus),
                ...Object.fromEntries(Object.entries(mathStimulus || {}).filter(([key]) => key === 'stimulus' || key.startsWith('stimulus_') || key.startsWith('remove_stimulus_'))),
                stimulus_text_style: stimulusStyle,
                stimulus_images_updated: true,
                stimulus_images: stimulusImages.map(({ file, retained_index, alt, x, y, width }) => ({ file, retained_index, alt, x, y, width })),
            },
            {
                preserveScroll: true,
                forceFormData: true,
                onError: (errors) => setStimulusError(Object.values(errors).join(' ')),
                onStart: () => setSavingStimulus(true),
                onFinish: () => setSavingStimulus(false),
                onSuccess: () => setEditingStimulus(false),
            }
        );
    };

    const verifyBundle = () => {
        if (allVerifiedByCurrentUser || publishing) return;
        if (!window.confirm(`Catat verifikasi Anda untuk seluruh soal dalam bundel ini? Pastikan ${storyMode ? 'cerita, ' : ''}kunci jawaban, dan pembahasannya sudah diperiksa.`)) return;

        setVerificationError('');
        router.post(route(`${routePrefix}.publish`, generation.id), {}, {
            preserveScroll: true,
            onError: errors => setVerificationError(Object.values(errors).join(' ')),
            onStart: () => setPublishing(true),
            onFinish: () => setPublishing(false),
        });
    };

    const submitForReview = () => {
        if (submittingForReview) return;
        if (!window.confirm('Ajukan semua soal dalam bundle ini ke status menunggu verifikasi agar dapat diverifikasi rekan guru?')) return;

        router.post(route(`${routePrefix}.submit-review`, generation.id), {}, {
            preserveScroll: true,
            onStart: () => setSubmittingForReview(true),
            onFinish: () => setSubmittingForReview(false),
        });
    };

    const revertToDraft = () => {
        if (revertingToDraft) return;
        if (!window.confirm('Kembalikan bundle ini ke status draft pribadi? Verifikasi yang belum terbit akan direset dan guru lain tidak dapat melihat bundle ini.')) return;

        router.post(route(`${routePrefix}.revert-draft`, generation.id), {}, {
            preserveScroll: true,
            onStart: () => setRevertingToDraft(true),
            onFinish: () => setRevertingToDraft(false),
        });
    };

    const deleteBundle = () => {
        if (deletingBundle) return;
        if (!window.confirm('Hapus seluruh bundle ini beserta seluruh butir soal di dalamnya? Tindakan ini permanen dan tidak dapat dibatalkan.')) return;

        router.delete(route(`${routePrefix}.destroy`, generation.id), {
            onError: (errors) => setDeletionError(Object.values(errors).join(' ')),
            onStart: () => setDeletingBundle(true),
            onFinish: () => setDeletingBundle(false),
        });
    };

    const handleRegenerateQuestion = (questionId: number) => {
        if (regeneratingQuestionId !== null) return;

        router.post(
            route(`${routePrefix}.questions.regenerate`, [generation.id, questionId]),
            { instruction: regenerateInstruction },
            {
                preserveScroll: true,
                onStart: () => setRegeneratingQuestionId(questionId),
                onFinish: () => {
                    setRegeneratingQuestionId(null);
                    setShowRegenerateModal(null);
                    setRegenerateInstruction('');
                },
            }
        );
    };

    const submitAiQuestion = (e: FormEvent) => {
        e.preventDefault();
        if (generatingAiQuestion) return;

        router.post(
            route(`${routePrefix}.questions.generate-ai`, generation.id),
            aiForm,
            {
                preserveScroll: true,
                onStart: () => setGeneratingAiQuestion(true),
                onFinish: () => {
                    setGeneratingAiQuestion(false);
                    setShowAddQuestionModal(null);
                },
            }
        );
    };

    const submitManualQuestion = (e: FormEvent) => {
        e.preventDefault();
        if (addingManualQuestion) return;

        if (manualForm.prompt.trim() === '') {
            window.alert('Pertanyaan tidak boleh kosong.');
            return;
        }

        const validOptions = manualForm.options.filter((o) => o.content.trim() !== '');
        if (validOptions.length < 2) {
            window.alert('Harap isi minimal 2 pilihan jawaban.');
            return;
        }

        const correctCount = validOptions.filter((option) => option.is_correct).length;
        if (manualForm.type === 'multiple_choice' ? correctCount < 2 : correctCount !== 1) {
            window.alert(manualForm.type === 'multiple_choice' ? 'MCMA membutuhkan minimal 2 jawaban benar.' : 'Pilihan tunggal membutuhkan tepat 1 jawaban benar.');
            return;
        }

        router.post(
            route(`${routePrefix}.questions.store`, generation.id),
            { ...manualForm, options: validOptions },
            {
                preserveScroll: true,
                onStart: () => setAddingManualQuestion(true),
                onFinish: () => {
                    setAddingManualQuestion(false);
                    setShowAddQuestionModal(null);
                    setManualForm((prev) => ({
                        ...prev,
                        prompt: '',
                        explanation: '',
                        options: [
                            { label: 'A', content: '', is_correct: true },
                            { label: 'B', content: '', is_correct: false },
                            { label: 'C', content: '', is_correct: false },
                            { label: 'D', content: '', is_correct: false },
                        ],
                    }));
                },
            }
        );
    };

    const toggleQuestionStatus = (questionId: number, targetStatus: 'draft' | 'review') => {
        if (togglingQuestionId !== null) return;
        const confirmMsg = targetStatus === 'review'
            ? 'Ajukan soal ini ke status menunggu verifikasi agar dapat diverifikasi guru lain?'
            : 'Kembalikan soal ini ke status draft pribadi?';
        if (!window.confirm(confirmMsg)) return;

        router.post(route('questions.update-status', questionId), { status: targetStatus }, {
            preserveScroll: true,
            onStart: () => setTogglingQuestionId(questionId),
            onFinish: () => setTogglingQuestionId(null),
        });
    };

    const requestIllustration = () => {
        if (requestingIllustration || illustrationWaiting) return;

        router.post(route(`${routePrefix}.illustration.store`, generation.id), {}, {
            preserveScroll: true,
            onStart: () => setRequestingIllustration(true),
            onFinish: () => setRequestingIllustration(false),
        });
    };

    const checkDuplicates = async (questionId: number) => {
        if (checkingQuestionId !== null) return;
        setCheckingQuestionId(questionId);
        setDuplicateResult(null);

        try {
            const response = await axios.post(route('questions.duplicate-check', questionId));
            setDuplicateResult({ questionId, ...response.data });
        } catch {
            window.alert('Pemeriksaan duplikasi belum berhasil. Silakan coba lagi.');
        } finally {
            setCheckingQuestionId(null);
        }
    };

    const verifyQuestion = (questionId: number) => {
        if (verifyingQuestionId !== null) return;
        if (duplicateResult?.questionId !== questionId || duplicateResult.blocking) return;
        if (!window.confirm('Pemeriksaan duplikasi selesai. Catat verifikasi Anda untuk soal ini? Soal terbit setelah mencapai batas minimal verifikasi dari akun berbeda.')) return;

        setVerificationError('');
        router.post(route('questions.approve', questionId), {}, {
            preserveScroll: true,
            onError: errors => setVerificationError(Object.values(errors).join(' ')),
            onStart: () => setVerifyingQuestionId(questionId),
            onFinish: () => setVerifyingQuestionId(null),
        });
    };

    // Verifikasi soal cerita satu per satu (tanpa cek duplikasi, sudah dicek saat verif bundle)
    const verifyQuestionDirectly = (questionId: number) => {
        if (verifyingQuestionId !== null) return;
        if (!window.confirm('Catat verifikasi Anda untuk soal ini saja? Soal terbit setelah dicapai jumlah minimal verifikasi.')) return;

        setVerificationError('');
        router.post(route('questions.approve', questionId), {}, {
            preserveScroll: true,
            onError: errors => setVerificationError(Object.values(errors).join(' ')),
            onStart: () => setVerifyingQuestionId(questionId),
            onFinish: () => setVerifyingQuestionId(null),
        });
    };

    const addPublishedVerification = (questionId: number) => {
        if (verifyingQuestionId !== null) return;
        if (!window.confirm('Tambahkan verifikasi Anda pada soal yang sudah terbit ini?')) return;

        setVerificationError('');
        router.post(route('questions.approve', questionId), {}, {
            preserveScroll: true,
            onError: errors => setVerificationError(Object.values(errors).join(' ')),
            onStart: () => setVerifyingQuestionId(questionId),
            onFinish: () => setVerifyingQuestionId(null),
        });
    };

    const deleteQuestion = (questionId: number) => {
        if (!window.confirm('Hapus soal ini? Tindakan ini tidak dapat dibatalkan.')) return;

        router.delete(route('generated-questions.destroy', { generation: generation.id, question: questionId }), {
            preserveScroll: true,
            onError: (errors) => setDeletionError(Object.values(errors).join(' ')),
            onSuccess: () => {
                setEditingQuestionId(null);
                setDuplicateResult(null);
            },
        });
    };

    useEffect(() => {
        if (!waiting && !illustrationWaiting) return;

        const timer = window.setInterval(() => {
            router.reload({ only: ['generation', 'questions', 'illustration'] });
        }, waiting ? 2000 : 15000);

        return () => window.clearInterval(timer);
    }, [waiting, illustrationWaiting]);

    useEffect(() => {
        if (generation.status !== 'completed' || storyMode || !illustrationRequested || illustration || requestingIllustration) return;
        requestIllustration();
    }, [generation.status, storyMode, illustrationRequested, illustration?.id, requestingIllustration]);


    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <p className="text-sm font-medium text-indigo-600">{manualBundle ? 'Paket Soal Cerita Manual' : storyMode ? 'Paket Soal Cerita AI' : 'Paket Soal AI'}</p>
                        <h1 className="mt-1 text-2xl font-bold text-slate-900">{generation.result_payload?.title || generation.request_payload.theme}</h1>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {generation.status === 'completed' && questions.length > 0 && (
                            <>
                                <a
                                    href={`${typeof window !== 'undefined' ? window.location.pathname : ''}?preview=full`}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-2 rounded-lg bg-sky-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-sky-500"
                                    title="Buka preview siswa di tab baru"
                                >
                                    <svg viewBox="0 0 24 24" aria-hidden="true" className="h-4 w-4 fill-none stroke-current stroke-2"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6" /><polyline points="15 3 21 3 21 9" /><line x1="10" y1="14" x2="21" y2="3" /></svg>
                                    Preview Siswa
                                </a>
                            </>
                        )}
                        <Link href={route(manualBundle ? 'manual-story-bundles.create' : `${routePrefix}.create`, { subject_id: generation.request_payload.subject_id })} className="rounded-lg border border-indigo-300 bg-white px-4 py-2 text-sm font-semibold text-indigo-700">Buat Paket Baru</Link>
                        <Link href={route('questions.index')} className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Bank Soal</Link>
                    </div>
                </div>
            }
        >
            <Head title={manualBundle ? 'Bundle Soal Manual' : storyMode ? 'Hasil Soal Cerita AI' : 'Hasil Soal AI'} />
            <div className="mx-auto max-w-6xl space-y-5 px-4 py-6 sm:px-6">
                {verificationError && <p role="alert" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{verificationError}</p>}
                {deletionError && <p role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-700">{deletionError}</p>}
                {storyMode && questions.length > 0 && (
                    <section className="rounded-2xl border border-indigo-200 bg-white p-5 shadow-sm">
                        <h2 className="font-bold text-slate-900">Paket ujian</h2>
                        <p className="mt-1 text-sm text-slate-500">Seluruh soal dalam bundle ditambahkan bersama agar bacaan dan urutan soal tetap utuh.</p>
                        {packageUsage.length > 0 ? (
                            <ul className="mt-3 space-y-2">
                                {packageUsage.map((item) => <li key={item.id} className="rounded-lg border border-slate-200 p-3 text-sm">
                                    <Link href={route('assessments.show', item.id)} className="font-semibold text-indigo-700 hover:underline">{item.title}</Link>
                                    <span className="ml-2 text-slate-500">{item.status === 'published' ? 'Terbit' : 'Draft'} · {item.bundleQuestionsCount}/{questions.length} soal bundle</span>
                                </li>)}
                            </ul>
                        ) : <p className="mt-3 text-sm text-slate-500">Bundle ini belum masuk paket ujian.</p>}
                        {canAddToPackage ? availablePackages.length > 0 ? (
                            <div className="mt-4">
                                <label htmlFor="bundle-target-package" className="block text-sm font-semibold text-slate-700">Pilih paket tujuan</label>
                                <div className="mt-2 flex flex-col gap-3 sm:flex-row">
                                    <select id="bundle-target-package" value={selectedPackageId} onChange={(event) => setSelectedPackageId(event.target.value ? Number(event.target.value) : '')} className="min-w-0 flex-1 rounded-lg border-slate-300 focus:border-indigo-500 focus:ring-indigo-500">
                                        <option value="">Pilih paket tujuan</option>
                                        {availablePackages.map((item) => <option key={item.id} value={item.id}>{item.title} · {item.status === 'published' ? 'Terbit' : 'Draft'}</option>)}
                                    </select>
                                    <button type="button" onClick={addBundleToPackage} disabled={!selectedPackageId || addingToPackage} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                                        {addingToPackage ? 'Menambahkan…' : 'Tambahkan bundle ke paket'}
                                    </button>
                                </div>
                                {packageError && <p className="mt-2 text-sm text-rose-600" role="alert">{packageError}</p>}
                            </div>
                        ) : <p className="mt-4 text-sm text-slate-600">Belum ada paket tujuan yang sesuai atau seluruh soal bundle sudah masuk ke paket yang tersedia. <Link href={route('assessments.create')} className="font-semibold text-indigo-700 underline">Buat paket baru</Link>.</p>
                        : <p className="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Bundle dapat dimasukkan ke paket setelah seluruh soal terbit dan tidak memiliki versi pengganti.</p>}
                    </section>
                )}
                {waiting && (
                    <div className="rounded-2xl border border-amber-200 bg-amber-50 p-8 text-center">
                        <div className="mx-auto h-8 w-8 animate-spin rounded-full border-4 border-amber-200 border-t-amber-600" />
                        <h2 className="mt-4 font-semibold text-amber-950">AI sedang membuat {storyMode ? 'cerita dan soal' : 'soal'}</h2>
                        <p className="mt-1 text-sm text-amber-800">Halaman diperbarui otomatis. Biasanya selesai dalam beberapa detik.</p>
                    </div>
                )}

                {generation.status === 'failed' && (
                    <div className="rounded-2xl border border-rose-200 bg-rose-50 p-6">
                        <h2 className="font-semibold text-rose-900">Pembuatan gagal</h2>
                        <p className="mt-2 text-sm text-rose-700">{generation.error || 'AI tidak dapat menghasilkan paket soal yang valid.'}</p>
                        <button onClick={() => router.post(route(`${routePrefix}.retry`, generation.id))} className="mt-4 rounded-lg bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-600">
                            Coba Proses Lagi
                        </button>
                    </div>
                )}

                {generation.status === 'completed' && generation.result_payload && (
                    <>
                        <article className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <p className="text-xs font-semibold uppercase tracking-wide text-indigo-600">{storyMode ? 'Tema' : 'Topik'}: {generation.request_payload.theme || 'Dipilih oleh AI'}</p>
                                    <h2 className="mt-1 text-xl font-bold text-slate-900">{generation.result_payload.title}</h2>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    {draftEditUrl ? (
                                        <Link href={draftEditUrl} className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 transition">
                                            Edit Stimulus
                                        </Link>
                                    ) : canEditStimulus && storyMode && !editingStimulus && (
                                        <button
                                            type="button"
                                            onClick={startStimulusEdit}
                                            className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 transition"
                                        >
                                            <svg viewBox="0 0 24 24" aria-hidden="true" className="h-3.5 w-3.5 fill-none stroke-current stroke-2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                                            Edit Stimulus
                                        </button>
                                    )}
                                    {canDeleteBundle && (
                                        <button
                                            type="button"
                                            onClick={deleteBundle}
                                            disabled={deletingBundle}
                                            className="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50 transition"
                                            title="Hapus seluruh bundle ini beserta seluruh butir soalnya"
                                        >
                                            <svg className="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                            <span>{deletingBundle ? 'Menghapus...' : 'Hapus Bundle'}</span>
                                        </button>
                                    )}
                                    {storyMode && <span className="rounded-full bg-indigo-50 px-3 py-1 text-sm font-semibold text-indigo-700">{generation.result_payload.paragraph_count || generation.request_payload.paragraph_count || '-'} paragraf</span>}
                                    {!storyMode && <span className="rounded-full bg-violet-50 px-3 py-1 text-sm font-semibold text-violet-700">{generation.request_payload.question_style === 'reasoning' ? 'Penalaran' : 'Langsung'}</span>}
                                    <span className={`rounded-full px-3 py-1 text-sm font-semibold ${verificationLocked ? 'bg-amber-100 text-amber-900 border border-amber-300' : allPublished ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700 border border-blue-200'}`}>
                                        {allArchived ? 'Diarsipkan' : verificationLocked ? '🔒 Draft Pribadi' : allPublished ? '✓ Terbit' : '⏳ Menunggu Verifikasi'}
                                    </span>
                                    <span className={`rounded-full px-3 py-1 text-sm font-semibold ${allPublished ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>
                                        {allArchived ? `${questions.length} soal diarsipkan` : allPublished ? `${publishedCount} soal terbit` : `${unpublishedCount} belum terbit · ${publishedCount} terbit`}
                                    </span>
                                </div>
                            </div>

                            {editingStimulus ? (
                                <form onSubmit={saveStimulus} className="mt-5 space-y-4 rounded-xl border border-indigo-200 bg-indigo-50/60 p-5">
                                    <div className="flex items-center justify-between">
                                        <h4 className="font-semibold text-indigo-950">Edit Teks & Judul Stimulus</h4>
                                        <span className="text-xs text-indigo-700">Perubahan otomatis diterapkan ke seluruh soal dalam bundel.</span>
                                    </div>
                                    <div>
                                        <label htmlFor="stimulus-title-input" className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Judul Stimulus
                                        </label>
                                        <input
                                            id="stimulus-title-input"
                                            type="text"
                                            value={stimulusTitle}
                                            onChange={(e) => setStimulusTitle(e.target.value)}
                                            required
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm font-semibold shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            placeholder="Judul stimulus..."
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="stimulus-story-input" className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Teks Cerita / Stimulus
                                        </label>
                                        <SharedQuestionEditor stimulusOnly subjects={[]} competencies={[]} questionBlueprints={[]} assessments={[]}
                                            question={questions[0] as unknown as ExistingQuestion} stimulusSvgTemplates={stimulusSvgTemplates}
                                            onStimulusChange={(form) => { setMathStimulus(form); setStimulusStory(form.stimulus); }} />
                                        {stimulusError && <p role="alert" className="mt-2 text-sm text-rose-700">{stimulusError}</p>}
                                    </div>
                                    <div className="flex items-center gap-2 pt-1">
                                        <button
                                            type="submit"
                                            disabled={savingStimulus || !stimulusTitle.trim() || !stimulusPlainText(stimulusStory).trim()}
                                            className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50 transition"
                                        >
                                            {savingStimulus ? 'Menyimpan...' : 'Simpan Perubahan Stimulus'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={savingStimulus}
                                            onClick={() => {
                                                setStimulusTitle(generation.result_payload?.title || '');
                                                setStimulusStory(generation.result_payload?.story || '');
                                                setEditingStimulus(false);
                                            }}
                                            className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition"
                                        >
                                            Batal
                                        </button>
                                    </div>
                                </form>
                            ) : (
                                <>
                                    {storyMode && <QuestionStimulus question={{ ...questions[0], stimulus: questions[0]?.stimulus || generation.result_payload.story }} className="mt-5 rounded-xl bg-slate-50 p-5" />}
                                </>
                            )}
                        </article>

                        <div className={`flex flex-col justify-between gap-4 rounded-xl border p-4 sm:flex-row sm:items-center ${
                            verificationLocked ? 'border-amber-200 bg-amber-50/70' : allPublished ? 'border-emerald-200 bg-emerald-50/70' : 'border-blue-200 bg-blue-50/70'
                        }`}>
                            <div className="space-y-1">
                                {allArchived ? (
                                    <p className="text-sm text-slate-700">Bundel ini telah diarsipkan dan disembunyikan dari daftar aktif bank soal.</p>
                                ) : verificationLocked ? (
                                    <>
                                        <div className="flex items-center gap-2">
                                            <span className="inline-flex items-center rounded-full bg-amber-200 px-2.5 py-0.5 text-xs font-bold text-amber-900">
                                                🔒 Draft Pribadi
                                            </span>
                                            <p className="text-sm font-bold text-amber-950">Status: Belum Diajukan</p>
                                        </div>
                                        <p className="text-xs text-amber-900 max-w-2xl">
                                            Bundle ini masih berstatus draft pribadi (hanya Anda dan Admin yang dapat melihat). Rekan guru belum bisa melihat maupun memverifikasi.
                                        </p>
                                    </>
                                ) : allPublished ? (
                                    <>
                                        <div className="flex items-center gap-2">
                                            <span className="inline-flex items-center rounded-full bg-emerald-200 px-2.5 py-0.5 text-xs font-bold text-emerald-900">
                                                ✓ Seluruh Soal Terbit
                                            </span>
                                            <p className="text-sm font-bold text-emerald-950">Status: Terbit</p>
                                        </div>
                                        <p className="text-xs text-emerald-900 max-w-2xl">
                                            Seluruh butir soal dalam bundel ini telah memenuhi syarat minimal verifikasi dan siap digunakan dalam simulasi ujian.
                                        </p>
                                    </>
                                ) : (
                                    <>
                                        <div className="flex items-center gap-2">
                                            <span className="inline-flex items-center rounded-full bg-blue-200 px-2.5 py-0.5 text-xs font-bold text-blue-900">
                                                ⏳ Menunggu Verifikasi
                                            </span>
                                            <p className="text-sm font-bold text-blue-950">Status: Terbuka untuk Peninjauan Guru</p>
                                        </div>
                                        <p className="text-xs text-blue-900 max-w-2xl">
                                            Bundle ini dapat ditinjau dan diverifikasi oleh guru atau admin. Soal otomatis terbit setelah mencapai batas minimal verifikasi yang ditentukan.
                                        </p>
                                    </>
                                )}
                            </div>

                            <div className="flex shrink-0 flex-wrap items-center gap-2">
                                {canSubmitForReview && (
                                    <button
                                        type="button"
                                        onClick={submitForReview}
                                        disabled={submittingForReview}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-amber-500 disabled:opacity-50 transition"
                                    >
                                        <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <span>{submittingForReview ? 'Mengajukan...' : 'Ajukan Verifikasi'}</span>
                                    </button>
                                )}

                                {canRevertToDraft && (
                                    <button
                                        type="button"
                                        onClick={revertToDraft}
                                        disabled={revertingToDraft}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-50 transition"
                                        title="Kembalikan bundle ke status draft pribadi agar tidak dapat dilihat guru lain"
                                    >
                                        <svg className="h-3.5 w-3.5 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                                        </svg>
                                        <span>{revertingToDraft ? 'Mengembalikan...' : 'Kembalikan ke Draft'}</span>
                                    </button>
                                )}

                                {draftEditUrl && (
                                    <Link
                                        href={draftEditUrl}
                                        className="rounded-lg border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-800 hover:bg-amber-50 text-center transition"
                                    >
                                        Edit Draft
                                    </Link>
                                )}

                                {!verificationLocked && storyMode && canVerify && (
                                    <button
                                        type="button"
                                        onClick={verifyBundle}
                                        disabled={allVerifiedByCurrentUser || publishing || questions.length === 0}
                                        className={`inline-flex items-center gap-1.5 rounded-lg px-4 py-2 text-sm font-semibold text-white shadow-sm transition ${
                                            allVerifiedByCurrentUser
                                                ? 'cursor-default bg-emerald-600'
                                                : 'bg-indigo-600 hover:bg-indigo-500'
                                        }`}
                                    >
                                        <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 13l4 4L19 7" />
                                        </svg>
                                        <span>
                                            {publishing
                                                ? 'Menyimpan...'
                                                : allVerifiedByCurrentUser
                                                  ? '✓ Anda Sudah Verifikasi Bundle'
                                                  : allPublished
                                                    ? 'Tambah Verifikasi Bundle'
                                                    : 'Verifikasi 1 Bundle (Semua Soal)'}
                                        </span>
                                    </button>
                                )}
                            </div>
                        </div>

                        {illustrationRequested && <section className="flex flex-col justify-between gap-4 rounded-xl border border-sky-200 bg-sky-50 p-5 sm:flex-row sm:items-center">
                            <div className="space-y-2 flex-1">
                                <h2 className="font-semibold text-sky-950 flex items-center gap-2">
                                    <span>🎨 Ilustrasi & Diagram Visual Soal AI</span>
                                </h2>
                                {generation.result_payload?.visual_description && (
                                    <div className="rounded-lg border border-sky-200 bg-white p-3 text-xs text-slate-800 leading-relaxed">
                                        <span className="font-bold text-sky-900 block mb-1">Acuan Visual AI:</span>
                                        {generation.result_payload.visual_description}
                                    </div>
                                )}
                                <p className="text-xs text-sky-800">
                                    Sistem membuat ilustrasi / diagram yang presisi sesuai dengan materi dan kebutuhan soal.
                                </p>
                                {illustration && (
                                    <p className="text-xs text-sky-700 font-medium">
                                        Status: {illustration.status === 'completed' ? '✓ Ilustrasi/Diagram Selesai' : illustration.status === 'failed' ? 'Gagal' : 'Sedang diproses…'}
                                    </p>
                                )}
                                {illustration?.error && <p className="text-xs text-rose-700">{illustration.error}</p>}
                            </div>
                            <button
                                type="button"
                                onClick={requestIllustration}
                                disabled={requestingIllustration || illustrationWaiting || illustration?.status === 'completed'}
                                className="shrink-0 rounded-lg bg-sky-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-sky-600 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {requestingIllustration
                                    ? 'Mengirim...'
                                    : illustrationWaiting
                                      ? 'Sedang diproses...'
                                      : illustration?.status === 'completed'
                                        ? 'Ilustrasi selesai'
                                        : illustration?.status === 'failed'
                                          ? 'Coba buat lagi'
                                          : 'Buat ilustrasi'}
                            </button>
                        </section>}

                        <div className="flex flex-col gap-3 pt-1 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 className="text-lg font-bold text-slate-900">Daftar Butir Soal ({questions.length})</h3>
                                <p className="text-xs text-slate-500">{storyMode ? 'Semua butir mengacu pada stimulus di atas.' : 'Tinjau isi, kunci jawaban, dan status verifikasi setiap soal.'}</p>
                            </div>
                            {isAuthor && (
                                <button
                                    type="button"
                                    onClick={() => setShowAddQuestionModal('ai')}
                                    className="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 transition self-start sm:self-auto"
                                >
                                    <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4" />
                                    </svg>
                                    <span>Tambah Soal</span>
                                </button>
                            )}
                        </div>

                        <section className="space-y-3">
                            {questions.map((question, index) => (
                                <article key={question.id} className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                                    <div className="flex flex-col justify-between gap-3 lg:flex-row lg:items-start">
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5 text-xs font-semibold">
                                                <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-900 font-bold text-white">{index + 1}</span>
                                                <span className="rounded-full bg-indigo-50 px-2.5 py-1 text-indigo-700">{question.competency.code}</span>
                                                {question.question_blueprint && (
                                                    <span className="inline-flex items-center gap-1.5 rounded-full bg-violet-50 px-2.5 py-1 text-violet-700">
                                                        <span>Tipe: {question.question_blueprint.name}</span>
                                                        <Link
                                                            href={route('question-types.edit', question.question_blueprint.id)}
                                                            target="_blank"
                                                            className="inline-flex items-center rounded p-0.5 text-violet-600 hover:bg-violet-100 hover:text-violet-900"
                                                            title={`Customize tipe soal ${question.question_blueprint.name} (buka di tab baru)`}
                                                        >
                                                            <svg className="h-3 w-3" viewBox="0 0 20 20" fill="currentColor">
                                                                <path d="m13.586 3.586a2 2 0 112.828 2.828l-.793.793-2.828-2.828.793-.793zM11.379 5.793L3 14.172V17h2.828l8.38-8.379-2.83-2.828z" />
                                                            </svg>
                                                        </Link>
                                                    </span>
                                                )}
                                                <span className={`rounded-full px-2.5 py-1 ${question.status === 'published' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>
                                                    {question.status === 'published' ? 'Terbit' : question.status === 'review' ? 'Menunggu verifikasi' : 'Draft'}
                                                </span>
                                            </div>
                                            {question.can_edit && <Link href={route('questions.edit', question.id)} className="mt-2 inline-block rounded-lg border border-indigo-300 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-50">Edit soal & stimulus</Link>}
                                            <p className="mt-2 text-xs text-slate-500">Kelas {question.grade_level} · Kesulitan {question.difficulty} · {question.verification.count}/{question.verification.required} verifikasi</p>
                                            {!storyMode && <QuestionStimulus question={question} className="mt-2 rounded-lg bg-slate-50 px-3 py-2" />}
                                            <h3 className="mt-2 text-base font-semibold leading-7 text-slate-900"><FormattedText text={question.prompt} /></h3>
                                        </div>
                                        {question.status === 'published' ? (
                                            <div className="flex shrink-0 flex-wrap items-center gap-2">
                                                <span className="rounded-lg bg-emerald-50 px-2.5 py-1.5 text-center text-xs font-semibold text-emerald-700">✓ Terbit</span>
                                                {question.can_delete && <button type="button" onClick={() => deleteQuestion(question.id)} className="rounded-lg border border-rose-300 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50">Hapus soal</button>}
                                                {canVerify && !question.verification.currentUserVerified && (
                                                    <button type="button" disabled={verifyingQuestionId !== null} onClick={() => storyMode ? verifyQuestionDirectly(question.id) : addPublishedVerification(question.id)} className="rounded-lg border border-blue-300 bg-white px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50 disabled:opacity-50 transition">
                                                        {verifyingQuestionId === question.id ? 'Menyimpan...' : 'Tambah Verifikasi'}
                                                    </button>
                                                )}
                                            </div>
                                        ) : (
                                            <div className="relative flex shrink-0 flex-wrap items-center gap-1.5">
                                                {question.verification.currentUserVerified && (
                                                    <span className="rounded-lg bg-blue-50 px-3 py-1.5 text-center text-xs font-semibold text-blue-700">✓ Anda sudah verifikasi</span>
                                                )}
                                                {isAuthor && question.status === 'draft' && (
                                                    <button
                                                        type="button"
                                                        disabled={togglingQuestionId === question.id}
                                                        onClick={() => toggleQuestionStatus(question.id, 'review')}
                                                        className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-center text-xs font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50 transition"
                                                        title="Ajukan soal ini ke status menunggu verifikasi"
                                                    >
                                                        {togglingQuestionId === question.id ? 'Menyimpan...' : 'Ajukan Verifikasi'}
                                                    </button>
                                                )}
                                                {isAuthor && question.status === 'review' && (
                                                    <button
                                                        type="button"
                                                        disabled={togglingQuestionId === question.id}
                                                        onClick={() => toggleQuestionStatus(question.id, 'draft')}
                                                        className="rounded-lg border border-slate-300 bg-slate-50 px-3 py-1.5 text-center text-xs font-semibold text-slate-700 hover:bg-slate-100 disabled:opacity-50 transition"
                                                        title="Kembalikan soal ini ke status draft"
                                                    >
                                                        {togglingQuestionId === question.id ? 'Menyimpan...' : 'Jadikan Draft'}
                                                    </button>
                                                )}
                                                {storyMode && canVerify && !question.verification.currentUserVerified && (
                                                    <button type="button" disabled={verifyingQuestionId !== null} onClick={() => verifyQuestionDirectly(question.id)} className="rounded-lg bg-emerald-600 px-3 py-1.5 text-center text-xs font-semibold text-white hover:bg-emerald-500 disabled:opacity-50 transition">
                                                        {verifyingQuestionId === question.id ? 'Menyimpan...' : 'Verifikasi Soal'}
                                                    </button>
                                                )}
                                                {!storyMode && !question.verification.currentUserVerified && (
                                                    <button type="button" disabled={checkingQuestionId !== null || verifyingQuestionId !== null} onClick={() => checkDuplicates(question.id)} className="rounded-lg bg-emerald-600 px-3 py-1.5 text-center text-xs font-semibold text-white hover:bg-emerald-500 disabled:opacity-50 transition">
                                                        {checkingQuestionId === question.id ? 'Memeriksa...' : 'Cek Duplikasi'}
                                                    </button>
                                                )}
                                                <>
                                                        <button
                                                            type="button"
                                                            onClick={() => setQuestionActionMenuId(questionActionMenuId === question.id ? null : question.id)}
                                                            className="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                                            aria-expanded={questionActionMenuId === question.id}
                                                        >
                                                            Lainnya <span className="text-[10px]">▾</span>
                                                        </button>
                                                        {questionActionMenuId === question.id && (
                                                            <div className="absolute right-0 top-9 z-20 w-48 overflow-hidden rounded-xl border border-slate-200 bg-white py-1 shadow-xl">
                                                                {isAuthor && <button
                                                                    type="button"
                                                                    disabled={regeneratingQuestionId === question.id}
                                                                    onClick={() => {
                                                                        setQuestionActionMenuId(null);
                                                                        setShowRegenerateModal(question.id);
                                                                        setRegenerateInstruction('');
                                                                    }}
                                                                    className="block w-full px-3 py-2 text-left text-xs font-semibold text-purple-700 hover:bg-purple-50 disabled:opacity-50"
                                                                >
                                                                    ✨ Generate ulang
                                                                </button>}
                                                                {question.can_edit && <button
                                                                    type="button"
                                                                    onClick={() => {
                                                                        setQuestionActionMenuId(null);
                                                                        setEditingQuestionId(editingQuestionId === question.id ? null : question.id);
                                                                    }}
                                                                    className="block w-full px-3 py-2 text-left text-xs font-semibold text-indigo-700 hover:bg-indigo-50"
                                                                >
                                                                    {editingQuestionId === question.id ? 'Tutup editor' : 'Edit langsung'}
                                                                </button>}
                                                                {question.can_delete && <button
                                                                    type="button"
                                                                    onClick={() => {
                                                                        setQuestionActionMenuId(null);
                                                                        deleteQuestion(question.id);
                                                                    }}
                                                                    className="block w-full border-t border-slate-100 px-3 py-2 text-left text-xs font-semibold text-rose-700 hover:bg-rose-50"
                                                                >
                                                                    Hapus soal
                                                                </button>}
                                                            </div>
                                                        )}
                                                </>
                                            </div>
                                        )}
                                    </div>

                                    {editingQuestionId === question.id && (
                                        <InlineQuestionEditor
                                            generationId={generation.id}
                                            question={question}
                                            isIndonesian={question.competency.subject?.code === 'BIND'}
                                            showStimulus={!storyMode}
                                            onCancel={() => setEditingQuestionId(null)}
                                        />
                                    )}

                                    {!storyMode && duplicateResult?.questionId === question.id && (
                                        <div className={`mt-3 rounded-xl border p-3 ${duplicateResult.blocking ? 'border-rose-200 bg-rose-50' : 'border-emerald-200 bg-emerald-50'}`}>
                                            <div className="flex items-center justify-between gap-3">
                                                <div>
                                                    <h4 className={`text-sm font-bold ${duplicateResult.blocking ? 'text-rose-900' : 'text-emerald-900'}`}>
                                                        {duplicateResult.blocking ? 'Duplikasi kuat ditemukan' : 'Tidak ada duplikasi kuat'}
                                                    </h4>
                                                    <p className={`mt-0.5 text-xs ${duplicateResult.blocking ? 'text-rose-700' : 'text-emerald-700'}`}>
                                                        {duplicateResult.candidates.length} soal dengan pola serupa ditemukan.
                                                    </p>
                                                </div>
                                                <button type="button" onClick={() => setDuplicateResult(null)} aria-label="Tutup hasil duplikasi" className="flex h-7 w-7 items-center justify-center rounded-lg bg-white text-lg text-slate-400 hover:text-slate-700">×</button>
                                            </div>
                                            {duplicateResult.candidates.length === 0 ? (
                                                <p className="mt-2 text-sm text-emerald-700">Soal dapat dilanjutkan ke verifikasi.</p>
                                            ) : (
                                                <div className="mt-3 grid gap-2 md:grid-cols-2">
                                                    {duplicateResult.candidates.map((candidate) => (
                                                        <Link key={candidate.id} href={route('questions.show', candidate.id)} target="_blank" className={`block rounded-lg border bg-white px-3 py-2 text-xs transition hover:shadow-sm ${candidate.blocking ? 'border-rose-200' : 'border-amber-200'}`}>
                                                            <span className="flex items-center justify-between gap-2">
                                                                <strong className="truncate text-slate-800">{candidate.competency}</strong>
                                                                <span className={`shrink-0 rounded-full px-2 py-0.5 font-bold ${candidate.blocking ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700'}`}>{candidate.similarity}%</span>
                                                            </span>
                                                            <span className="mt-1 line-clamp-1 block text-slate-600">{candidate.prompt}</span>
                                                        </Link>
                                                    ))}
                                                </div>
                                            )}
                                            {!duplicateResult.blocking && <div className="mt-3 flex justify-end">
                                                <button type="button" disabled={verifyingQuestionId !== null} onClick={() => verifyQuestion(question.id)} className="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-600 disabled:opacity-50">
                                                    {verifyingQuestionId === question.id ? 'Memverifikasi...' : 'Lanjut Verifikasi'}
                                                </button>
                                            </div>}
                                        </div>
                                    )}

                                    {storyMode && !manualBundle && <QuestionStimulus question={{ ...question, stimulus: undefined }} className="mt-5" />}

                                    {question.type === 'category_matrix' && question.metadata?.matrix_columns && question.metadata?.matrix_rows ? (
                                        <div className="mt-4 overflow-x-auto rounded-xl border border-slate-200">
                                            <table className="w-full min-w-[520px] text-sm"><thead className="bg-slate-100"><tr><th className="p-3 text-left">Pernyataan</th>{question.metadata.matrix_columns.map((column) => <th key={column.id} className="p-3 text-center">{column.label}</th>)}</tr></thead><tbody>{question.metadata.matrix_rows.map((row, index) => <tr key={row.id} className="border-t border-slate-200"><td className="p-3">{question.competency.subject?.code === 'BIND' && <span className="mr-2 font-semibold">{index + 1}.</span>}<FormattedText text={row.statement} />{question.matrix_row_image_urls?.[row.id] && <img src={question.matrix_row_image_urls[row.id]} alt={row.illustration?.alt || "Gambar pernyataan"} className="mt-2 max-h-48 rounded-lg object-contain" />}</td>{question.metadata?.matrix_columns?.map((column) => <td key={column.id} className="p-3 text-center">{row.correct_column_id === column.id ? '✓' : '○'}</td>)}</tr>)}</tbody></table>
                                        </div>
                                    ) : question.type === 'matching' && question.metadata?.matching_pairs ? (
                                        <div className="mt-4 overflow-hidden rounded-xl border border-slate-200">
                                            {question.metadata.matching_pairs.map((pair) => (
                                                <div key={pair.left_id} className="grid grid-cols-[minmax(0,1fr)_32px_minmax(0,1fr)] items-center border-b border-slate-100 p-3 text-sm last:border-b-0">
                                                    <span>{pair.left}</span><span className="text-center text-emerald-600">→</span><span className="font-medium text-emerald-800">{pair.right}</span>
                                                </div>
                                            ))}
                                            {(question.metadata.matching_distractors?.length || 0) > 0 && <p className="border-t border-amber-100 bg-amber-50 p-3 text-sm text-amber-800">Distraktor: {question.metadata.matching_distractors?.map((item) => item.content).join(', ')}</p>}
                                        </div>
                                    ) : question.options.length > 0 ? (
                                        <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                            {question.options.map((option, optionIndex) => (
                                                <div key={option.id} className={`rounded-lg border px-3 py-2.5 text-sm ${option.is_correct ? 'border-emerald-300 bg-emerald-50 text-emerald-900' : 'border-slate-200 text-slate-700'}`}>
                                                    {question.type === 'multiple_choice' ? <span className={`mr-2 inline-flex h-5 w-5 items-center justify-center rounded border text-xs ${option.is_correct ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 text-transparent'}`}>✓</span> : <span className="mr-2 font-semibold">{option.label}.</span>}{question.type === 'multiple_choice' && question.competency.subject?.code === 'BIND' && <span className="mr-2 font-semibold">{optionIndex + 1}.</span>}<FormattedText text={option.content} />{question.option_image_urls?.[optionIndex] && <img src={question.option_image_urls[optionIndex] || undefined} alt={question.metadata?.option_illustrations?.[optionIndex]?.alt || `Gambar pilihan ${option.label}`} className="mt-2 max-h-48 rounded-lg object-contain" />}
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="mt-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">Jawaban diterima: {question.metadata?.accepted_answers?.join(', ')}</p>
                                    )}

                                    {question.explanation && <p className="mt-3 border-t border-slate-100 pt-3 text-sm leading-6 text-slate-600"><span className="font-semibold text-slate-800">Pembahasan:</span> <FormattedText text={question.explanation} /></p>}
                                    {question.explanation_image_url && <img src={question.explanation_image_url} alt="Gambar pembahasan" className="mt-3 max-h-56 rounded-lg object-contain" />}
                                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500">
                                        <span>Pembuat: <strong className="text-slate-700">{question.author.name}</strong></span>
                                        <span>Verifikasi: <strong className="text-slate-700">{question.verification.count}/{question.verification.required}</strong>{question.verification.verifiers.length > 0 ? ` · ${question.verification.verifiers.map((item) => item.name).join(', ')}` : ''}</span>
                                    </div>
                                </article>
                            ))}
                        </section>
                    </>
                )}

                {/* Modal Tambah Soal ke Bundle */}
                <Modal show={showAddQuestionModal !== null} onClose={() => setShowAddQuestionModal(null)} maxWidth="2xl">
                    <div className="p-6">
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
                            <div>
                                <h3 className="text-lg font-bold text-slate-900">Tambah Soal ke Bundle Ini</h3>
                                <p className="text-xs text-slate-500">Soal baru akan otomatis mengacu pada stimulus cerita bundle saat ini.</p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowAddQuestionModal(null)}
                                className="text-2xl font-bold leading-none text-slate-400 hover:text-slate-600"
                            >
                                ×
                            </button>
                        </div>

                        {/* Tab Buttons */}
                        <div className="mt-4 flex border-b border-slate-200">
                            <button
                                type="button"
                                onClick={() => setShowAddQuestionModal('ai')}
                                className={`flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold transition ${
                                    showAddQuestionModal === 'ai'
                                        ? 'border-indigo-600 text-indigo-600'
                                        : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'
                                }`}
                            >
                                <span>✨ Buat dengan AI</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => setShowAddQuestionModal('manual')}
                                className={`flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold transition ${
                                    showAddQuestionModal === 'manual'
                                        ? 'border-indigo-600 text-indigo-600'
                                        : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'
                                }`}
                            >
                                <span>✍️ Tulis Manual</span>
                            </button>
                        </div>

                        {/* Tab 1: AI Generation */}
                        {showAddQuestionModal === 'ai' && (
                            <form onSubmit={submitAiQuestion} className="mt-5 space-y-4">
                                <div>
                                    <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                        Kompetensi Dasar / Capaian Pembelajaran
                                    </label>
                                    <select
                                        value={aiForm.competency_id}
                                        onChange={(e) => setAiForm({ ...aiForm, competency_id: e.target.value })}
                                        required
                                        className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    >
                                        {availableCompetencies.map((comp) => (
                                            <option key={comp.id} value={comp.id}>
                                                [{comp.code}] {comp.name} (Kelas {comp.grade_level})
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Bentuk / Tipe Jawaban
                                        </label>
                                        <select
                                            value={aiForm.answer_format}
                                            onChange={(e) => setAiForm({ ...aiForm, answer_format: e.target.value })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            {activeQuestionTypes.map((type) => (
                                                <option key={type.value} value={type.value}>
                                                    {QUESTION_TYPE_DISPLAY_LABELS[type.value] || type.label}
                                                </option>
                                            ))}
                                        </select>
                                        {questionTypes && questionTypes.length > 0 && questionTypes.some((t) => t.active === false) && (
                                            <p className="mt-1 text-[11px] text-slate-500">
                                                * Beberapa tipe soal dinonaktifkan oleh admin sekolah pada pengaturan bentuk soal.
                                            </p>
                                        )}
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Blueprint / Format Soal (Opsional)
                                        </label>
                                        <select
                                            value={aiForm.question_blueprint_id}
                                            onChange={(e) => setAiForm({ ...aiForm, question_blueprint_id: e.target.value })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="">-- Bebas / Otomatis --</option>
                                            {availableBlueprints.map((bp) => (
                                                <option key={bp.id} value={bp.id}>
                                                    {bp.name} ({bp.code})
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Tingkat Kesulitan
                                        </label>
                                        <select
                                            value={aiForm.difficulty}
                                            onChange={(e) => setAiForm({ ...aiForm, difficulty: Number(e.target.value) })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value={1}>1 - Mudah</option>
                                            <option value={2}>2 - Sedang</option>
                                            <option value={3}>3 - Sulit / Menantang</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Level Kognitif
                                        </label>
                                        <select
                                            value={aiForm.cognitive_level}
                                            onChange={(e) => setAiForm({ ...aiForm, cognitive_level: e.target.value })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="Pengetahuan dan Pemahaman (Level 1)">Pengetahuan & Pemahaman (L1)</option>
                                            <option value="Pemahaman Inferensial (Level 2)">Aplikasi / Pemahaman Inferensial (L2)</option>
                                            <option value="Penalaran dan Refleksi (Level 3)">Penalaran & Refleksi (L3)</option>
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                        Petunjuk Tambahan untuk AI <span className="font-normal text-slate-400">(Opsional)</span>
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={aiForm.instruction}
                                        onChange={(e) => setAiForm({ ...aiForm, instruction: e.target.value })}
                                        placeholder="Contoh: Buat pertanyaan mengenai watak tokoh atau amanat cerita..."
                                        className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                </div>

                                <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
                                    <button
                                        type="button"
                                        onClick={() => setShowAddQuestionModal(null)}
                                        className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={generatingAiQuestion}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 disabled:opacity-50 transition"
                                    >
                                        {generatingAiQuestion ? '✨ AI Sedang Membuat Soal...' : '✨ Generate Soal Baru'}
                                    </button>
                                </div>
                            </form>
                        )}

                        {/* Tab 2: Manual Creation */}
                        {showAddQuestionModal === 'manual' && (
                            <form onSubmit={submitManualQuestion} className="mt-5 space-y-4">
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Kompetensi Dasar
                                        </label>
                                        <select
                                            value={manualForm.competency_id}
                                            onChange={(e) => setManualForm({ ...manualForm, competency_id: e.target.value })}
                                            required
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            {availableCompetencies.map((comp) => (
                                                <option key={comp.id} value={comp.id}>
                                                    [{comp.code}] {comp.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Tipe Soal
                                        </label>
                                        <select
                                            value={manualForm.type}
                                            onChange={(e) => setManualForm({ ...manualForm, type: e.target.value as 'single_choice' | 'multiple_choice' })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            {activeManualTypes.map((type) => (
                                                <option key={type.value} value={type.value}>
                                                    {type.value === 'single_choice' ? 'Pilihan Ganda Biasa (1 Jawaban Benar)' : 'Pilihan Ganda Kompleks (Bisa >1 Jawaban Benar)'}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Tingkat Kesulitan
                                        </label>
                                        <select
                                            value={manualForm.difficulty}
                                            onChange={(e) => setManualForm({ ...manualForm, difficulty: Number(e.target.value) })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value={1}>1 - Mudah</option>
                                            <option value={2}>2 - Sedang</option>
                                            <option value={3}>3 - Sulit</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Blueprint (Opsional)
                                        </label>
                                        <select
                                            value={manualForm.question_blueprint_id}
                                            onChange={(e) => setManualForm({ ...manualForm, question_blueprint_id: e.target.value })}
                                            className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="">-- Tanpa Blueprint --</option>
                                            {availableBlueprints.map((bp) => (
                                                <option key={bp.id} value={bp.id}>
                                                    {bp.name} ({bp.code})
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                        Pertanyaan / Butir Soal
                                    </label>
                                    <textarea
                                        rows={3}
                                        value={manualForm.prompt}
                                        onChange={(e) => setManualForm({ ...manualForm, prompt: e.target.value })}
                                        required
                                        placeholder="Tuliskan butir pertanyaan di sini..."
                                        className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                </div>

                                <div>
                                    <div className="flex items-center justify-between mb-1">
                                        <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                            Pilihan Jawaban ({manualForm.type === 'multiple_choice' ? 'minimal 2 jawaban benar' : 'tepat 1 jawaban benar'})
                                        </label>
                                        {manualForm.options.length < 10 && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const nextLabel = String.fromCharCode(65 + manualForm.options.length);
                                                    setManualForm({
                                                        ...manualForm,
                                                        options: [...manualForm.options, { label: nextLabel, content: '', is_correct: false }],
                                                    });
                                                }}
                                                className="text-xs font-semibold text-indigo-600 hover:text-indigo-800"
                                            >
                                                + Tambah Pilihan
                                            </button>
                                        )}
                                    </div>
                                    <div className="space-y-2">
                                        {manualForm.options.map((option, idx) => (
                                            <div key={option.label} className="flex items-center gap-2">
                                                <input
                                                    type={manualForm.type === 'single_choice' ? 'radio' : 'checkbox'}
                                                    name="manual_correct_answer"
                                                    checked={option.is_correct}
                                                    onChange={(e) => {
                                                        const checked = e.target.checked;
                                                        setManualForm({
                                                            ...manualForm,
                                                            options: manualForm.options.map((opt, i) => {
                                                                if (manualForm.type === 'single_choice') {
                                                                    return { ...opt, is_correct: i === idx };
                                                                }
                                                                return i === idx ? { ...opt, is_correct: checked } : opt;
                                                            }),
                                                        });
                                                    }}
                                                    className="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                                    title="Pilih sebagai jawaban benar"
                                                />
                                                <span className="w-6 text-center text-sm font-bold text-slate-600">{manualOptionLabel(idx)}.</span>
                                                <input
                                                    type="text"
                                                    value={option.content}
                                                    onChange={(e) => {
                                                        const val = e.target.value;
                                                        setManualForm({
                                                            ...manualForm,
                                                            options: manualForm.options.map((opt, i) => (i === idx ? { ...opt, content: val } : opt)),
                                                        });
                                                    }}
                                                    placeholder={`Teks pilihan ${manualOptionLabel(idx)}...`}
                                                    className="flex-1 rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                />
                                                {manualForm.options.length > 2 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const filtered = manualForm.options.filter((_, i) => i !== idx).map((opt, i) => ({ ...opt, label: String.fromCharCode(65 + i) }));
                                                            setManualForm({ ...manualForm, options: filtered });
                                                        }}
                                                        className="text-rose-500 hover:text-rose-700 text-xs font-bold px-1"
                                                        title="Hapus pilihan"
                                                    >
                                                        ✕
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                <div>
                                    <label className="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                        Pembahasan Jawaban
                                    </label>
                                    <textarea
                                        rows={2}
                                        value={manualForm.explanation}
                                        onChange={(e) => setManualForm({ ...manualForm, explanation: e.target.value })}
                                        required
                                        placeholder="Tuliskan penjelasan dan alasan kunci jawaban..."
                                        className="mt-1 block w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    />
                                </div>

                                <div className="flex justify-end gap-2 pt-3 border-t border-slate-100">
                                    <button
                                        type="button"
                                        onClick={() => setShowAddQuestionModal(null)}
                                        className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={addingManualQuestion}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-500 disabled:opacity-50 transition"
                                    >
                                        {addingManualQuestion ? 'Menyimpan...' : 'Simpan Soal'}
                                    </button>
                                </div>
                            </form>
                        )}
                    </div>
                </Modal>

                {/* Modal Generate Ulang Soal Tertentu */}
                <Modal show={showRegenerateModal !== null} onClose={() => setShowRegenerateModal(null)} maxWidth="lg">
                    <div className="p-6">
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
                            <h3 className="text-lg font-bold text-slate-900 flex items-center gap-2">
                                <span>✨ Generate Ulang Soal dengan AI</span>
                            </h3>
                            <button
                                type="button"
                                onClick={() => setShowRegenerateModal(null)}
                                className="text-2xl font-bold leading-none text-slate-400 hover:text-slate-600"
                            >
                                ×
                            </button>
                        </div>
                        <div className="mt-4 space-y-4">
                            <p className="text-sm text-slate-600 leading-relaxed">
                                AI akan membuat ulang pertanyaan, pilihan jawaban, dan pembahasan untuk butir soal ini dengan tetap mengacu pada teks stimulus cerita dalam bundel.
                            </p>
                            {showRegenerateModal !== null && (
                                <div className="rounded-lg bg-slate-50 p-3 border border-slate-200">
                                    <span className="text-xs font-semibold text-slate-500 block mb-1">Pertanyaan saat ini:</span>
                                    <p className="text-sm font-medium text-slate-800 line-clamp-3">
                                        {questions.find((q) => q.id === showRegenerateModal)?.prompt}
                                    </p>
                                </div>
                            )}
                            <div>
                                <label className="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1">
                                    Petunjuk / Arahan Tambahan untuk AI <span className="font-normal text-slate-400">(Opsional)</span>
                                </label>
                                <textarea
                                    rows={3}
                                    value={regenerateInstruction}
                                    onChange={(e) => setRegenerateInstruction(e.target.value)}
                                    placeholder="Contoh: Fokus pada paragraf ke-2 cerita, atau buat opsi jawaban yang lebih menantang..."
                                    className="w-full rounded-lg border-slate-300 text-sm focus:border-purple-500 focus:ring-purple-500"
                                />
                            </div>
                            <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
                                <button
                                    type="button"
                                    onClick={() => setShowRegenerateModal(null)}
                                    className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 transition"
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    disabled={regeneratingQuestionId !== null}
                                    onClick={() => showRegenerateModal && handleRegenerateQuestion(showRegenerateModal)}
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-purple-600 px-4 py-2 text-sm font-semibold text-white hover:bg-purple-500 disabled:opacity-50 transition"
                                >
                                    {regeneratingQuestionId !== null ? 'Sedang Membuat Ulang...' : 'Mulai Generate Ulang'}
                                </button>
                            </div>
                        </div>
                    </div>
                </Modal>
            </div>
        </AuthenticatedLayout>
    );
}
