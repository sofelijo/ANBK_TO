import http from 'k6/http';
import { check, randomSeed, sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Counter, Rate } from 'k6/metrics';

const fixture = new SharedArray('live metadata', () => {
    const f = JSON.parse(open(__ENV.WORKLOAD));
    return [{ base_url: f.base_url, assessment_id: f.assessment_id, password: f.password, cookie_name: f.cookie_name }];
})[0];
const students = new SharedArray('live students', () => JSON.parse(open(__ENV.WORKLOAD)).students);
const base = (__ENV.BASE_URL || fixture.base_url).replace(/\/$/, '');
if (base !== fixture.base_url.replace(/\/$/, '')) throw new Error('Target must match the prepared workload URL.');
const target = Number(__ENV.TARGET_VUS || 1200);
if (target > students.length || target < 1) throw new Error('Invalid participant count.');
const ramp = Number(__ENV.RAMP_SECONDS || 120);
const hold = Number(__ENV.HOLD_SECONDS || 900);
const authenticated = new Counter('participants_authenticated');
const started = new Counter('participants_started');
const saved = new Counter('answer_batches_saved');
const failed = new Counter('workflow_failures');
const integrity = new Rate('answer_integrity');

export const options = {
    scenarios: { students: { executor: 'per-vu-iterations', vus: target, iterations: 1, maxDuration: `${ramp + hold + 180}s` } },
    thresholds: {
        http_req_failed: [{ threshold: 'rate<0.10', abortOnFail: true, delayAbortEval: '60s' }],
        'http_req_duration{step:autosave}': [{ threshold: 'p(95)<10000', abortOnFail: true, delayAbortEval: '120s' }],
        answer_integrity: ['rate==1'],
    },
    summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
};

function page(response) {
    if (response.status !== 200) return null;
    try {
        if ((response.headers['Content-Type'] || '').includes('application/json')) return response.json();
        const match = response.body.match(/data-page="([^"]+)"/);
        return match ? JSON.parse(match[1].replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')) : null;
    } catch { return null; }
}

export default function () {
    randomSeed(20261206 + __VU);
    const deadline = Date.now() + (ramp + hold) * 1000;
    sleep((__VU - 1) * ramp / target);
    const account = students[__VU - 1];
    if (account.cookie) http.cookieJar().set(base, fixture.cookie_name, encodeURIComponent(account.cookie));
    const initial = http.get(`${base}/login`, { tags: { step: 'csrf' }, timeout: '20s' });
    const token = initial.cookies['XSRF-TOKEN']?.[0]?.value;
    if (!token) { failed.add(1); return; }
    const headers = { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token), Origin: base, Referer: `${base}/login` };
    const nav = { ...headers, 'X-Inertia': 'true', 'X-Inertia-Version': page(initial)?.version || '', 'X-TOA-Packet': '0' };
    const login = account.cookie ? initial : http.post(`${base}/student-login`, JSON.stringify({ nisn: account.nisn, password: fixture.password }), { headers: nav, tags: { step: 'login' }, timeout: '30s' });
    if (!check(login, { authenticated: r => page(r)?.component === 'Dashboard' })) { failed.add(1); return; }
    authenticated.add(1);
    const refreshed = http.cookieJar().cookiesForURL(base)['XSRF-TOKEN']?.[0];
    if (refreshed) headers['X-XSRF-TOKEN'] = nav['X-XSRF-TOKEN'] = decodeURIComponent(refreshed);
    const preparation = http.get(`${base}/assessments/${fixture.assessment_id}/prepare`, { headers: nav, tags: { step: 'prepare' }, timeout: '30s' });
    const prepared = page(preparation);
    if (!['Attempts/Prepare', 'Attempts/Show'].includes(prepared?.component)) { failed.add(1); return; }
    const response = prepared.component === 'Attempts/Show' ? preparation : http.post(`${base}/assessments/${fixture.assessment_id}/start`, null, { headers: nav, tags: { step: 'start' }, timeout: '30s' });
    const data = page(response);
    const attempt = data?.props?.attempt;
    if (!check(response, { 'ten-question exam started': () => data?.component === 'Attempts/Show' && attempt?.questions?.length === 10 })) { failed.add(1); return; }
    started.add(1);
    const versions = { ...attempt.answer_versions };
    const questions = attempt.questions;
    const expected = {};
    let pending = [], turn = 0, heartbeatAt = 0;
    function flush() {
        if (!pending.length) return true;
        for (let retry = 0; retry < 3; retry++) {
            const r = http.put(`${base}/attempts/${attempt.public_id}/answers`, JSON.stringify({ answers: pending }), { headers, tags: { step: 'autosave' }, timeout: '20s' });
            let result;
            try { result = r.json(); } catch { result = null; }
            if (r.status === 200 && pending.every(a => Number.isInteger(result?.versions?.[a.question_id]))) {
                for (const a of pending) { versions[a.question_id] = result.versions[a.question_id]; expected[a.question_id] = a.response.option_ids; }
                pending = []; saved.add(1); return true;
            }
            if (r.status !== 0 && r.status !== 429 && r.status < 500) break;
            sleep(2 + Math.random() * 4);
        }
        failed.add(1); return false;
    }
    while (Date.now() < deadline) {
        if (Date.now() >= heartbeatAt) {
            http.post(`${base}/student/presence`, JSON.stringify({ attempt_id: attempt.public_id }), { headers, tags: { step: 'heartbeat' }, timeout: '15s' });
            heartbeatAt = Date.now() + 120000 + Math.random() * 15000;
        }
        sleep(Number(__ENV.THINK_MIN_SECONDS || 5) + Math.random() * Number(__ENV.THINK_SPREAD_SECONDS || 10));
        const q = questions[turn++ % questions.length];
        const option = q.options[Math.floor(Math.random() * q.options.length)];
        pending.push({ question_id: q.id, expected_version: versions[q.id] || 0, response: { option_ids: [option.id] } });
        if (pending.length >= 5 && !flush()) return;
    }
    if (!flush()) return;
    const resumed = page(http.get(`${base}/attempts/${attempt.public_id}`, { headers: nav, tags: { step: 'resume' }, timeout: '30s' }));
    const matches = resumed?.component === 'Attempts/Show' && Object.entries(expected).every(([id, ids]) => JSON.stringify(resumed.props.attempt.questions.find(q => String(q.id) === id)?.response?.option_ids) === JSON.stringify(ids));
    integrity.add(Boolean(matches));
    if (!matches) failed.add(1);
    if (__ENV.SKIP_SUBMIT === '1') return;
    // Spread final submissions instead of creating an unrelated simultaneous burst.
    sleep(Math.random() * 30);
    const submitted = http.post(`${base}/attempts/${attempt.public_id}/submit`, JSON.stringify({ answer_versions: versions }), { headers: { ...headers, Accept: 'application/json' }, tags: { step: 'submit' }, timeout: '45s' });
    let receipt;
    try { receipt = submitted.json(); } catch { receipt = null; }
    if (!check(submitted, { 'submission acknowledged': () => [200, 202].includes(submitted.status) && receipt?.accepted === true })) failed.add(1);
}

export function handleSummary(data) {
    return { [__ENV.RESULT_JSON || '/tmp/toa-live-traffic-result.json']: JSON.stringify(data, null, 2) };
}
