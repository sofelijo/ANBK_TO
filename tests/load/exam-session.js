import http from 'k6/http';
import { resultAccessState, nextResultPollSeconds } from './workload-policy.mjs';
import { check, randomSeed, sleep } from 'k6';
import { Rate, Counter, Trend } from 'k6/metrics';

// Run only against a disposable test app with synthetic accounts and its own database.
const base = (__ENV.BASE_URL || 'http://127.0.0.1:18080').replace(/\/$/, '');
const target = Number(__ENV.TARGET_VUS || 25);
const correctness = new Rate('workflow_success');
const integrity = new Rate('answer_integrity');
const startedParticipants = new Counter('participants_started');
const submittedParticipants = new Counter('participants_submitted');
const gradingSuccess = new Rate('grading_success');
const admissionSuccess = new Rate('result_admission_success');
const resultPageSuccess = new Rate('result_page_success');
const admittedParticipants = new Counter('participants_result_admitted');
const resultPages = new Counter('result_pages_loaded');
const admissionWait = new Trend('result_admission_wait_ms', true);
const gradingWait = new Trend('grading_wait_ms', true);
const authenticatedParticipants = new Counter('participants_authenticated');
const queuedParticipants = new Counter('participants_queued');
const queueWait = new Trend('start_queue_wait_ms', true);
const submitRetries = new Counter('submit_retries');
export const options = {
    scenarios: { exam: { executor: 'per-vu-iterations', vus: target, iterations: 1, maxDuration: __ENV.MAX_DURATION || '8m' } },
    thresholds: {
        http_req_failed: [{ threshold: 'rate<0.01', abortOnFail: true, delayAbortEval: '30s' }],
        workflow_success: ['rate>0.99'],
        answer_integrity: ['rate==1'],
        grading_success: ['rate==1'],
        result_admission_success: ['rate==1'],
        result_page_success: ['rate==1'],
        'http_req_duration{step:autosave}': ['p(95)<1000'],
        'http_req_duration{step:login}': ['p(95)<2000'],
        'http_req_duration{step:start}': ['p(95)<2000'],
        'http_req_duration{step:submit}': ['p(95)<3000'],
    },
    summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
};
function page(response) {
    if (!response || response.status !== 200) return null;
    try {
        if ((response.headers['Content-Type'] || '').includes('application/json')) return response.json();
        const match = response.body.match(/data-page="([^"]+)"/);
        if (!match) return null;
        return JSON.parse(match[1].replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
    } catch (_) { return null; }
}
function valid(response, component) {
    const data = page(response);
    const ok = !!data && (!component || data.component === component);
    check(response, { [`${component || 'request'} valid`]: () => ok });
    if (!ok && __VU === 1) console.warn(`Expected ${component}, got HTTP ${response.status} component ${data?.component || 'unknown'} errors ${JSON.stringify(data?.props?.errors)} URL ${response.url}`);
    return ok ? data : null;
}
export default function () {
    randomSeed(Number(__ENV.RANDOM_SEED || 20261203) + __VU);
    const finishAt = Date.now() + (Number(__ENV.RAMP_SECONDS || 30) + Number(__ENV.HOLD_SECONDS || 60)) * 1000;
    sleep((__VU - 1) * Number(__ENV.RAMP_SECONDS || 30) / target);
    let ok = true;
    const loginPage = http.get(`${base}/login`, { tags: { step: 'csrf' } });
    const initialPage = page(loginPage);
    const token = loginPage.cookies['XSRF-TOKEN']?.[0]?.value;
    if (!token) { correctness.add(false); return; }
    const headers = { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token), Referer: `${base}/login`, Origin: base };
    const navigation = { ...headers, 'X-Inertia': 'true', 'X-Inertia-Version': initialPage?.version || '' };
    const suffix = String(__VU).padStart(4, '0');
    const emailLogin = __ENV.LOGIN_MODE === 'email';
    const loginBody = emailLogin
        ? { email: `loadtest+${suffix}@toa.invalid`, password: __ENV.LOAD_PASSWORD || 'load-test-only' }
        : { npsn: String(Number(__ENV.SCHOOL_BASE_NPSN || 69999990) + ((__VU - 1) % Number(__ENV.SCHOOL_COUNT || 10))), nisn: String(Number(__ENV.NISN_BASE || 9000000000) + __VU) };
    const login = http.post(`${base}/${emailLogin ? 'login' : 'student-login'}`, JSON.stringify(loginBody), { headers: navigation, tags: { step: 'login' } });
    if (!valid(login, 'Dashboard')) { correctness.add(false); return; }
    authenticatedParticipants.add(1);
    // Laravel regenerates the CSRF token when the session is regenerated.
    const refreshed = http.cookieJar().cookiesForURL(base)['XSRF-TOKEN']?.[0];
    if (refreshed) { headers['X-XSRF-TOKEN'] = decodeURIComponent(refreshed); navigation['X-XSRF-TOKEN'] = decodeURIComponent(refreshed); }
    ok = !!valid(http.get(`${base}/assessments`, { headers: navigation, tags: { step: 'list' } }), 'Assessments/Index') && ok;
    const startUrl = `${base}/assessments/${__ENV.ASSESSMENT_ID}/start`;
    const queueDeadline = Date.now() + Number(__ENV.MAX_START_QUEUE_WAIT_SECONDS || 660) * 1000;
    const requestedStartAt = Date.now();
    let waitedInQueue = false;
    let started = http.post(startUrl, null, { headers: navigation, tags: { step: 'start' } });
    for (let queued = page(started); queued?.component === 'Attempts/Prepare'; queued = page(started)) {
        if (!waitedInQueue) { queuedParticipants.add(1); waitedInQueue = true; }
        const readyAt = Date.parse(queued.props?.assessment?.queued_until || '');
        const waitSeconds = Math.max(0.15, (readyAt - Date.now()) / 1000 + 0.15);
        if (!Number.isFinite(waitSeconds) || Date.now() + waitSeconds * 1000 >= queueDeadline) break;
        sleep(waitSeconds);
        started = http.post(startUrl, null, { headers: navigation, tags: { step: 'start' } });
    }
    const data = valid(started, 'Attempts/Show');
    if (!data?.props?.attempt?.questions?.length) { correctness.add(false); return; }
    queueWait.add(Date.now() - requestedStartAt);
    startedParticipants.add(1);
    const expected = {};
    const attempt = data.props.attempt;
    const questions = attempt.questions;
    const versions = Object.fromEntries(questions.map((question) => [question.id, attempt.answer_versions?.[question.id] ?? 0]));
    const batchAutosave = __ENV.BATCH_AUTOSAVE !== '0';
    const rounds = __ENV.ANSWER_ROUNDS ? Number(__ENV.ANSWER_ROUNDS) : Infinity;
    const answeringUntil = Math.max(finishAt, Date.now() + Number(__ENV.MIN_ANSWERING_SECONDS || 30) * 1000);
    for (let i = 0; i < rounds && (__ENV.ANSWER_ROUNDS || Date.now() < answeringUntil); i++) {
        const minimumThink = Number(__ENV.THINK_MIN_SECONDS || __ENV.ANSWER_INTERVAL || 15);
        const maximumThink = Number(__ENV.THINK_MAX_SECONDS || minimumThink);
        sleep(minimumThink + Math.random() * Math.max(0, maximumThink - minimumThink));
        const q = questions[i % questions.length];
        const answer = { option_ids: [q.options[0].id], duration_seconds: Math.round(minimumThink) };
        const payload = batchAutosave ? { answers: [{ question_id: q.id, expected_version: versions[q.id], response: answer }] } : answer;
        const response = http.put(`${base}/attempts/${attempt.public_id}/answers${batchAutosave ? '' : `/${q.id}`}`, JSON.stringify(payload), { headers, tags: { step: 'autosave' } });
        const saved = response.status === 200 && !!response.json('saved_at');
        if (saved) expected[q.id] = answer.option_ids;
        if (saved) versions[q.id] = batchAutosave ? response.json('versions')[String(q.id)] : response.json('version');
        check(response, { 'answer persisted': () => saved });
        ok = saved && ok;
    }
    const event = http.post(`${base}/attempts/${attempt.public_id}/events`, JSON.stringify({ event_type: 'connection_restored', payload: { test: true } }), { headers, tags: { step: 'event' } });
    ok = (event.status === 201) && ok;
    const resumed = valid(http.get(`${base}/attempts/${attempt.public_id}`, { headers: navigation, tags: { step: 'resume' } }), 'Attempts/Show');
    const answersMatch = !!resumed && Object.entries(expected).every(([id, optionIds]) => {
        const answer = resumed.props.attempt.questions.find((question) => String(question.id) === id)?.response;
        return JSON.stringify(answer?.option_ids) === JSON.stringify(optionIds);
    });
    integrity.add(answersMatch);
    check(resumed, { 'saved answers match after reload': () => answersMatch });
    ok = answersMatch && ok;
    sleep((__VU % 10) / 2);
    const jsonReceipt = __ENV.SUBMIT_PROTOCOL !== 'legacy';
    const submitPayload = batchAutosave ? JSON.stringify({ answer_versions: versions }) : null;
    let submitted;
    for (let retry = 0; ; retry++) {
        submitted = http.post(`${base}/attempts/${attempt.public_id}/submit`, submitPayload, {
            headers: jsonReceipt ? { ...headers, Accept: 'application/json' } : navigation,
            timeout: jsonReceipt ? '45s' : '60s', tags: { step: 'submit' },
        });
        if (!jsonReceipt || retry >= 5 || !(submitted.status === 0 || submitted.status === 408 || submitted.status === 429 || submitted.status >= 500)) break;
        submitRetries.add(1);
        sleep(Math.min(20, 2 ** retry) + Math.random() * 3);
    }
    let receipt = null;
    if (jsonReceipt && [200, 202].includes(submitted.status)) { try { receipt = submitted.json(); } catch (_) { /* Invalid responses never acknowledge submission. */ } }
    const result = jsonReceipt ? null : page(submitted);
    const received = jsonReceipt
        ? receipt?.accepted === true && receipt.public_id === attempt.public_id && !!receipt.received_at
        : result && ['Attempts/Result', 'Attempts/Processing'].includes(result.component);
    check(submitted, { 'durable submission receipt received': () => !!received });
    if (received) submittedParticipants.add(1);
    ok = !!received && ok;
    correctness.add(ok);
    if (!received) { gradingSuccess.add(false); return; }
    const acceptedAt = Date.now();
    const deadline = acceptedAt + Number(__ENV.RESULT_WAIT_SECONDS || __ENV.GRADING_WAIT_SECONDS || 600) * 1000;
    let graded = jsonReceipt ? receipt.status === 'submitted' : result.component === 'Attempts/Result';
    let gradeSeenAt = graded ? acceptedAt : null, admitted = false, payload = {};
    if (graded) gradingWait.add(0);
    for (let poll = 0; !admitted && Date.now() < deadline; poll++) {
        sleep(Math.min(nextResultPollSeconds(payload, poll), Math.max(0, (deadline - Date.now()) / 1000)));
        if (Date.now() >= deadline) break;
        const status = http.get(`${base}/attempts/${attempt.public_id}/grading-status`, { headers, tags: { step: 'grading-status' } });
        try { payload = status.status === 200 ? status.json() : {}; } catch { payload = {}; }
        const state = resultAccessState(payload);
        if (state.graded && !graded) { graded = true; gradeSeenAt = Date.now(); gradingWait.add(gradeSeenAt - acceptedAt); }
        admitted = state.admitted;
    }
    gradingSuccess.add(graded);
    admissionSuccess.add(admitted);
    if (admitted) {
        admittedParticipants.add(1); admissionWait.add(Date.now() - gradeSeenAt);
        const opened = valid(http.get(`${base}/attempts/${attempt.public_id}/result`, { headers: navigation, tags: { step: 'result' } }), 'Attempts/Result');
        const lightweight = !!opened && opened.props.summaryOnly === true && opened.props.questionReviews?.length === 0;
        resultPageSuccess.add(lightweight); if (lightweight) resultPages.add(1);
    } else resultPageSuccess.add(false);
}
