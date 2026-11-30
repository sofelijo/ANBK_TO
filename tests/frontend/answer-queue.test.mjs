import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
const source = readFileSync(new URL('../../resources/js/Lib/AnswerQueue.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { AnswerQueue, AnswerSaveError, hasUnconfirmedBackup } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
const deferred = () => { let resolve, reject; const promise = new Promise((yes, no) => { resolve = yes; reject = no; }); return { promise, resolve, reject }; };
const make = (send, stored, server = { 1: {}, 2: {}, 3: {} }, versions = {}) => {
    const snapshots = [], states = [];
    const queue = new AnswerQueue(server, versions, { send, persist: (backup) => snapshots.push(backup), changed: (state) => states.push(state), delay: 100000, retryDelay: () => 100000 }, stored);
    return { queue, snapshots, states };
};
const a = { option_ids: [11] }, b = { option_ids: [12] }, c = { option_ids: [13] };

test('coalesces edits and sends only changed questions in one request', async () => {
    const sent = [];
    const { queue } = make(async (batch) => { sent.push(batch); return { 1: 1, 2: 1 }; });
    queue.update(1, a); queue.update(1, b); queue.update(2, c);
    assert.equal(await queue.flush(), true);
    assert.deepEqual(sent, [[{ question_id: 1, expected_version: 0, response: b }, { question_id: 2, expected_version: 0, response: c }]]);
    await queue.flush();
    assert.equal(sent.length, 1);
    assert.equal(queue.hasPending(), false);
    queue.dispose();
});

test('one in-flight batch serializes edits and keeps only the latest answer', async () => {
    const first = deferred(), sent = [];
    const { queue } = make(async (batch) => { sent.push(batch); return sent.length === 1 ? first.promise : { 1: 2 }; });
    queue.update(1, a);
    const flush = queue.flush(); await Promise.resolve();
    queue.update(1, b); queue.update(1, c);
    assert.equal(sent.length, 1);
    first.resolve({ 1: 1 });
    assert.equal(await flush, true);
    assert.deepEqual(sent[1], [{ question_id: 1, expected_version: 1, response: c }]);
    assert.deepEqual(queue.getBackup().acknowledged[1], c);
    queue.dispose();
});

test('retries a failed batch unchanged before sending newer edits', async () => {
    const sent = [];
    const { queue } = make(async (batch) => { sent.push(batch); if (sent.length === 1) throw new Error('network timeout'); return { 1: sent.length - 1 }; });
    queue.update(1, a);
    assert.equal(await queue.flush(), false);
    queue.update(1, b);
    assert.equal(await queue.flush(), true);
    assert.deepEqual(sent[0], sent[1]);
    assert.deepEqual(sent[2], [{ question_id: 1, expected_version: 1, response: b }]);
    queue.dispose();
});

test('reload recovers an ambiguous save and the newer browser edit without reordering', async () => {
    const original = make(async () => { throw new Error('lost acknowledgement'); });
    original.queue.update(1, a); await original.queue.flush(); original.queue.update(1, b);
    const stored = JSON.stringify(original.queue.getBackup()); original.queue.dispose();
    const sent = [];
    const restored = make(async (batch) => { sent.push(batch); return { 1: sent.length === 1 ? 1 : 2 }; }, stored, { 1: a, 2: {}, 3: {} }, { 1: 1 });
    assert.deepEqual(restored.queue.responses[1], b);
    assert.equal(await restored.queue.flush(), true);
    assert.equal(sent[0][0].expected_version, 0);
    assert.deepEqual(sent[0][0].response, a);
    assert.equal(sent[1][0].expected_version, 1);
    assert.deepEqual(sent[1][0].response, b);
    restored.queue.dispose();
});

test('a clean local copy never overwrites a newer server answer', async () => {
    const backup = JSON.stringify({ format: 2, responses: { 1: a }, acknowledged: { 1: a }, versions: { 1: 1 }, pending: null });
    const { queue } = make(async () => { throw new Error('must not send'); }, backup, { 1: b }, { 1: 2 });
    assert.deepEqual(queue.responses[1], b);
    assert.equal(await queue.flush(), true);
    assert.equal(queue.hasPending(), false);
    queue.dispose();
});

test('a conflict blocks further writes and preserves the unconfirmed answer', async () => {
    let calls = 0;
    const { queue, states } = make(async () => { calls++; throw new AnswerSaveError('Changed in another tab', false); });
    queue.update(1, b);
    assert.equal(await queue.flush(), false);
    assert.equal(await queue.flush(), false);
    assert.equal(calls, 1);
    assert.deepEqual(queue.getBackup().responses[1], b);
    assert.equal(states.at(-1).status, 'blocked');
    queue.dispose();
});

test('automatic retry works without an online event', async () => {
    let calls = 0;
    const queue = new AnswerQueue({ 1: {} }, {}, { send: async () => { if (++calls === 1) throw new Error('temporary failure'); return { 1: 1 }; }, persist: () => {}, changed: () => {}, delay: 1, retryDelay: () => 5 });
    queue.update(1, a);
    for (let i = 0; i < 100 && queue.hasPending(); i++) await new Promise((resolve) => setTimeout(resolve, 5));
    assert.equal(calls, 2);
    assert.equal(queue.hasPending(), false);
    queue.dispose();
});

test('unmounted queue cannot overwrite the backup of a newer page', async () => {
    const response = deferred();
    const { queue, snapshots } = make(() => response.promise);
    queue.update(1, a); const flush = queue.flush(); await Promise.resolve();
    queue.dispose(); const count = snapshots.length;
    response.resolve({ 1: 1 });
    assert.equal(await flush, false);
    assert.equal(snapshots.length, count);
    assert.deepEqual(snapshots.at(-1).pending[0].response, a);
});

test('restores legacy backups and ignores unknown questions or malformed input', async () => {
    const { queue } = make(async () => ({ 1: 1 }), JSON.stringify({ 1: a, 2: 'invalid', 999: b }));
    assert.deepEqual(queue.responses, { 1: a, 2: {}, 3: {} });
    assert.equal(await queue.flush(), true);
    queue.dispose();
});

test('result page identifies unsent backups without warning about fully acknowledged answers', async () => {
    const { queue } = make(async () => ({ 1: 1 }));
    queue.update(1, a);
    assert.equal(hasUnconfirmedBackup(JSON.stringify(queue.getBackup())), true);
    await queue.flush();
    assert.equal(hasUnconfirmedBackup(JSON.stringify(queue.getBackup())), false);
    assert.equal(hasUnconfirmedBackup('{invalid'), false);
    assert.equal(hasUnconfirmedBackup(JSON.stringify({ 1: a })), true);
    assert.equal(hasUnconfirmedBackup(JSON.stringify({ 1: {} })), false);
    queue.dispose();
});

test('offline changes remain dirty and flush after connectivity returns', async () => {
    let online = false, calls = 0;
    const queue = new AnswerQueue({ 1: {} }, {}, { online: () => online, send: async () => { calls++; return { 1: 1 }; }, persist: () => {}, changed: () => {}, delay: 100000, retryDelay: () => 100000 });
    queue.update(1, a);
    assert.equal(await queue.flush(), false);
    assert.equal(calls, 0);
    assert.equal(queue.hasPending(), true);
    online = true;
    assert.equal(await queue.flush(), true);
    assert.equal(calls, 1);
    queue.dispose();
});

test('missing acknowledgement never marks an answer saved', async () => {
    const { queue, states } = make(async () => undefined);
    queue.update(1, a);
    assert.equal(await queue.flush(), false);
    assert.equal(queue.hasPending(), true);
    assert.equal(states.at(-1).status, 'blocked');
    queue.dispose();
});
