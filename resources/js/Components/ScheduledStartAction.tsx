import SessionStartNotice from '@/Components/SessionStartNotice';
import useAssessmentStartWindow, { type AssessmentStartWindow } from '@/Hooks/useAssessmentStartWindow';
import { Link } from '@inertiajs/react';

export default function ScheduledStartAction({ assessmentId, window }: { assessmentId: number; window: AssessmentStartWindow }) {
    const state = useAssessmentStartWindow(window);
    return state.canStart
        ? <Link href={route('attempts.prepare', assessmentId)} className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-center text-sm font-semibold text-white">Mulai try out</Link>
        : <SessionStartNotice window={window} countdown={state.countdown} awaitingSession={state.awaitingSession} />;
}
