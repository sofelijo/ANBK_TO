import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
const source = readFileSync(new URL('../../resources/js/Lib/SubmitAttempt.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { submitWithRetry, SubmissionError, gradingPollDelay, canOpenResult, resultPollDelay } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
const receipt = { accepted: true, public_id: 'attempt-one', received_at: '2026-12-03T16:00:00Z', status: 'processing', result_url: '/attempts/attempt-one/result' };
test('recovers a lost receipt by retrying without inventing an acknowledgement', async () => {
    let calls = 0;
    const delays = [];
    const result = await submitWithRetry('attempt-one', {
        send: async () => { if (++calls === 1) throw new Error('reply lost after server commit'); return receipt; },
        sleep: async delay => { delays.push(delay); }, random: () => 0.5,
    });
    assert.equal(result, receipt); assert.equal(calls, 2); assert.deepEqual(delays, [2500]);
});
test('validation failures are shown immediately instead of retried', async () => {
    let calls = 0;
    await assert.rejects(submitWithRetry('attempt-one', { send: async () => { calls++; throw { response: { status: 422, data: { errors: { attempt: ['Jawaban belum sinkron.'] } } } }; } }), /Jawaban belum sinkron/);
    assert.equal(calls, 1);
});
test('an HTML login response or another attempt receipt cannot confirm submission', async () => {
    for (const response of ['<html>Login</html>', { ...receipt, public_id: 'someone-else' }, { ...receipt, received_at: 'invalid' }]) {
        await assert.rejects(submitWithRetry('attempt-one', { send: async () => response }), SubmissionError);
    }
});
test('persistent server errors stop after six attempts and preserve failure', async () => {
    let calls = 0;
    await assert.rejects(submitWithRetry('attempt-one', { send: async () => { calls++; throw { response: { status: 503 } }; }, sleep: async () => {}, random: () => 0 }), SubmissionError);
    assert.equal(calls, 6);
});
test('leaving the page cancels retries', async () => {
    const controller = new AbortController(); let calls = 0;
    await assert.rejects(submitWithRetry('attempt-one', { signal: controller.signal, send: async () => { calls++; throw new Error('offline'); }, sleep: async () => controller.abort() }), { name: 'AbortError' });
    assert.equal(calls, 1);
});
test('status polling starts with jitter and backs off to one minute', () => {
    assert.equal(gradingPollDelay(0, () => 0), 10000);
    assert.equal(gradingPollDelay(0, () => 0.5), 12500);
    assert.equal(gradingPollDelay(100, () => 0), 60000);
});

test('a reply arriving after cancellation cannot confirm on the abandoned page', async () => {
    const controller = new AbortController();
    await assert.rejects(submitWithRetry('attempt-one', { signal: controller.signal, send: async () => { controller.abort(); return receipt; } }), { name: 'AbortError' });
});

test('grading completion alone never opens results before server admission', () => {
    assert.equal(canOpenResult({status:'submitted'}), false);
    assert.equal(canOpenResult({status:'submitted', result_ready:false}), false);
    assert.equal(canOpenResult({status:'processing', result_ready:true}), false);
    assert.equal(canOpenResult({status:'submitted', result_ready:true}), true);
});
test('a queued result waits for its assigned slot instead of polling grading repeatedly', () => {
    assert.equal(resultPollDelay({status:'submitted', result_ready:false, result_after_seconds:120}, 0, () => 0), 120000);
    assert.equal(resultPollDelay({status:'submitted', result_ready:false, result_after_seconds:120}, 0, () => .5), 120750);
    assert.equal(resultPollDelay({status:'processing'}, 0, () => 0), 10000);
});
test('invalid queue timing cannot create an immediate polling loop', () => {
    for (const result_after_seconds of [null, undefined, -1, NaN, Infinity]) {
        assert.equal(resultPollDelay({status:'submitted', result_ready:false, result_after_seconds}, 0, () => 0), 10000);
    }
    assert.equal(resultPollDelay({status:'submitted', result_ready:false, result_after_seconds:100000}, 0, () => 0), 3600000);
});
