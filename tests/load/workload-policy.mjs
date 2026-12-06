// Pure workload rules shared by k6 scenarios and Node checks. No service calls here.
export function resultAccessState(payload) {
    const graded = payload?.status === 'submitted';
    return { graded, admitted: graded && payload?.result_ready === true };
}

export function nextResultPollSeconds(payload, poll, random = Math.random) {
    const wait = payload?.result_after_seconds;
    if (payload?.status === 'submitted' && payload?.result_ready !== true && typeof wait === 'number' && Number.isFinite(wait) && wait > 0) {
        return (Math.min(3600, Math.ceil(wait)) * 1000 + Math.floor(random() * 1500)) / 1000;
    }
    return (Math.min(60000, 10000 + Math.floor(poll / 3) * 5000) + Math.floor(random() * 5000)) / 1000;
}

export function completionSchedule({ mode, index, enteredAt, startAt, submitAfter, questionCount, submitSpread, random = Math.random }) {
    if (!['normal', 'burst'].includes(mode)) throw new Error('FINISH_MODE must be normal or burst.');
    if (!Number.isFinite(submitSpread) || submitSpread < 0) throw new Error('SUBMIT_SPREAD_SECONDS must be nonnegative.');
    const base = startAt + submitAfter * 1000;
    // Burst preserves a shared last-answer time; normal separates last batches by 60–120s.
    const submitAt = base + (mode === 'burst' ? index % (Math.floor(submitSpread) + 1) : random() * submitSpread) * 1000;
    const answerEnd = mode === 'burst' ? base - 60000 : submitAt - (60 + random() * 60) * 1000;
    return { submitAt, answerEnd: Math.max(enteredAt + questionCount * 4000, answerEnd) };
}
