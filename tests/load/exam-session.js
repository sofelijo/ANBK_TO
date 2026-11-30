import http from 'k6/http';
import { check, sleep } from 'k6';
import { Rate } from 'k6/metrics';

// Run only against a disposable test app with synthetic accounts and its own database.
const base = (__ENV.BASE_URL || 'http://127.0.0.1:18080').replace(/\/$/, '');
const target = Number(__ENV.TARGET_VUS || 25);
const correctness = new Rate('workflow_success');
export const options = {
    scenarios: { exam: { executor: 'per-vu-iterations', vus: target, iterations: 1, maxDuration: '6m' } },
    thresholds: {
        http_req_failed: [{ threshold: 'rate<0.01', abortOnFail: true, delayAbortEval: '30s' }],
        workflow_success: ['rate>0.99'],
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
    return ok ? data : null;
}
export default function () {
    sleep((__VU - 1) * Number(__ENV.RAMP_SECONDS || 30) / target);
    let ok = true;
    const loginPage = http.get(`${base}/login`, { tags: { step: 'csrf' } });
    const token = loginPage.cookies['XSRF-TOKEN']?.[0]?.value;
    if (!token) { correctness.add(false); return; }
    const headers = { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token), Referer: `${base}/login`, Origin: base };
    const suffix = String(__VU).padStart(4, '0');
    const login = http.post(`${base}/login`, JSON.stringify({ email: `loadtest+${suffix}@toa.invalid`, password: __ENV.LOAD_PASSWORD || 'load-test-only' }), { headers, tags: { step: 'login' } });
    if (!valid(login, 'Dashboard')) { correctness.add(false); return; }
    // Laravel regenerates the CSRF token when the session is regenerated.
    const refreshed = http.cookieJar().cookiesForURL(base)['XSRF-TOKEN']?.[0];
    if (refreshed) headers['X-XSRF-TOKEN'] = decodeURIComponent(refreshed);
    ok = !!valid(http.get(`${base}/assessments`, { tags: { step: 'list' } }), 'Assessments/Index') && ok;
    const started = http.post(`${base}/assessments/${__ENV.ASSESSMENT_ID}/start`, null, { headers, tags: { step: 'start' } });
    const data = valid(started, 'Attempts/Show');
    if (!data?.props?.attempt?.questions?.length) { correctness.add(false); return; }
    const attempt = data.props.attempt;
    const questions = attempt.questions;
    const rounds = Number(__ENV.ANSWER_ROUNDS || 4);
    for (let i = 0; i < rounds; i++) {
        sleep(Number(__ENV.ANSWER_INTERVAL || 15));
        const q = questions[i % questions.length];
        const response = http.put(`${base}/attempts/${attempt.public_id}/answers/${q.id}`, JSON.stringify({ option_ids: [q.options[0].id], duration_seconds: 15 }), { headers, tags: { step: 'autosave' } });
        const saved = response.status === 200 && !!response.json('saved_at');
        check(response, { 'answer persisted': () => saved });
        ok = saved && ok;
    }
    const event = http.post(`${base}/attempts/${attempt.public_id}/events`, JSON.stringify({ event_type: 'connection_restored', payload: { test: true } }), { headers, tags: { step: 'event' } });
    ok = (event.status === 201) && ok;
    ok = !!valid(http.get(`${base}/attempts/${attempt.public_id}`, { tags: { step: 'resume' } }), 'Attempts/Show') && ok;
    sleep((__VU % 10) / 2);
    const submitted = http.post(`${base}/attempts/${attempt.public_id}/submit`, null, { headers, tags: { step: 'submit' } });
    ok = !!valid(submitted, 'Attempts/Result') && ok;
    correctness.add(ok);
}
