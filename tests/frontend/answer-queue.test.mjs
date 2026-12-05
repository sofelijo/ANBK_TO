import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
const source = readFileSync(new URL('../../resources/js/Lib/AnswerQueue.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { AnswerQueue, AnswerSaveError, hasUnconfirmedBackup, finalAutosaveDelay } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
const deferred = () => { let resolve, reject; const promise = new Promise((yes, no) => { resolve = yes; reject = no; }); return { promise, resolve, reject }; };
const make = (send, stored, server = { 1: {}, 2: {}, 3: {} }, versions = {}) => {
    const snapshots = [], states = [];
    const queue = new AnswerQueue(server, versions, { send, persist: (backup) => snapshots.push(backup), changed: (state) => states.push(state), delay: 100000, retryDelay: () => 100000 }, stored);
    return { queue, snapshots, states };
};
const a = { option_ids: [11] }, b = { option_ids: [12] }, c = { option_ids: [13] };

test('saving indicators track only the in-flight batch, including edits during a request and retry waits', async () => {
    const request = deferred();
    const { queue, states } = make(() => request.promise);
    try {
        queue.update(1, a);
        assert.equal(states.at(-1).status, 'queued');
        assert.deepEqual(states.at(-1).savingIds, []);
        const flush = queue.flush(false);
        await Promise.resolve();
        assert.equal(states.at(-1).status, 'saving');
        assert.deepEqual(states.at(-1).savingIds, [1]);
        queue.update(2, b);
        queue.update(1, c);
        assert.equal(states.at(-1).status, 'saving');
        assert.deepEqual(states.at(-1).savingIds, [1]);
        request.reject(new Error('Network unavailable'));
        assert.equal(await flush, false);
        assert.equal(states.at(-1).status, 'retrying');
        assert.deepEqual(states.at(-1).savingIds, []);
        assert.deepEqual(states.at(-1).pendingIds, [1, 2]);
    } finally { queue.dispose(); }
});

test('successful save stops indicators while newer answers wait for their batch', async () => {
    const request = deferred();
    const { queue, states } = make(() => request.promise);
    try {
        queue.update(1, a);
        const flush = queue.flush(false);
        await Promise.resolve();
        queue.update(2, b);
        request.resolve({ 1: 1 });
        assert.equal(await flush, true);
        assert.equal(states.at(-1).status, 'queued');
        assert.deepEqual(states.at(-1).pendingIds, [2]);
        assert.deepEqual(states.at(-1).savingIds, []);
    } finally { queue.dispose(); }
});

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

const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); };
const batchClock = (t, send, stored) => {
    let now = 1000000, nextId = 0;
    const timers = new Map(), sent = [], snapshots = [];
    t.mock.method(Date, 'now', () => now);
    t.mock.method(globalThis, 'setTimeout', (callback, delay) => {
        const id = ++nextId; timers.set(id, { callback, at: now + delay }); return id;
    });
    t.mock.method(globalThis, 'clearTimeout', (id) => timers.delete(id));
    const queue = new AnswerQueue(Object.fromEntries(Array.from({ length: 8 }, (_, i) => [i + 1, {}])), {}, {
        batchSize: 5, delay: 600000, retryDelay: () => 5000,
        send: async (batch) => {
            sent.push(batch);
            return send ? send(batch, sent.length) : Object.fromEntries(batch.map(item => [item.question_id, item.expected_version + 1]));
        },
        persist: backup => snapshots.push(backup), changed: () => {},
    }, stored);
    const tick = async (ms) => {
        const target = now + ms;
        while (true) {
            const next = [...timers.entries()].filter(([, timer]) => timer.at <= target).sort((a, b) => a[1].at - b[1].at)[0];
            if (!next) break;
            now = next[1].at; timers.delete(next[0]); next[1].callback(); await settle();
        }
        now = target; await settle();
    };
    t.after(() => queue.dispose());
    return { queue, sent, snapshots, tick };
};

test('five distinct changed questions send one batch before the ten-minute limit', async (t) => {
    const { queue, sent, snapshots, tick } = batchClock(t);
    queue.start();
    for (let id = 1; id <= 4; id++) queue.update(id, a);
    await tick(1000);
    assert.equal(sent.length, 0);
    queue.update(5, b);
    assert.equal(snapshots.at(-1).responses[5].option_ids[0], 12);
    await tick(0);
    assert.equal(sent.length, 1);
    assert.deepEqual(sent[0].map(item => item.question_id), [1, 2, 3, 4, 5]);
    await tick(600000);
    assert.equal(sent.length, 1);
});

test('repeated edits do not count as five questions or restart the ten-minute timer', async (t) => {
    const { queue, sent, tick } = batchClock(t);
    queue.update(1, a);
    await tick(300000);
    for (let i = 0; i < 6; i++) queue.update(1, i % 2 ? b : a);
    await tick(299999);
    assert.equal(sent.length, 0);
    await tick(1);
    assert.equal(sent.length, 1);
    assert.deepEqual(sent[0][0].response, b);
});

test('reverting all changes cancels autosave and starts a fresh timer on the next edit', async (t) => {
    const { queue, sent, tick } = batchClock(t);
    queue.update(1, a); await tick(300000); queue.update(1, {});
    await tick(600000);
    assert.equal(sent.length, 0);
    queue.update(2, b); await tick(599999);
    assert.equal(sent.length, 0);
    await tick(1);
    assert.equal(sent.length, 1);
});

test('reload preserves the original first-change deadline', async (t) => {
    const backup = JSON.stringify({ format: 2, responses: { 1: a }, acknowledged: { 1: {} }, versions: { 1: 0 }, pending: null, firstChangedAt: 700000 });
    const { queue, sent, tick } = batchClock(t, undefined, backup);
    queue.start(); await tick(299999);
    assert.equal(sent.length, 0);
    await tick(1);
    assert.equal(sent.length, 1);
});

test('a fifth-question save failure retries promptly and edits cannot skip the backoff', async (t) => {
    const { queue, sent, tick } = batchClock(t, (batch, call) => {
        if (call === 1) throw new Error('temporary failure');
        return Object.fromEntries(batch.map(item => [item.question_id, 1]));
    });
    for (let id = 1; id <= 5; id++) queue.update(id, a);
    await tick(0); assert.equal(sent.length, 1);
    queue.update(6, b);
    await tick(4999); assert.equal(sent.length, 1);
    await tick(1); assert.equal(sent.length, 2);
    assert.deepEqual(sent[0], sent[1]);
    assert.equal(queue.hasPending(), true);
});

test('edits during automatic save wait for their own batch and submit still drains them', async (t) => {
    const response = deferred();
    const { queue, sent, tick } = batchClock(t, (batch, call) => call === 1 ? response.promise : Object.fromEntries(batch.map(item => [item.question_id, item.expected_version + 1])));
    for (let id = 1; id <= 5; id++) queue.update(id, a);
    await tick(0);
    queue.update(6, b);
    response.resolve({ 1: 1, 2: 1, 3: 1, 4: 1, 5: 1 }); await settle();
    assert.equal(sent.length, 1);
    assert.equal(queue.hasPending(), true);
    assert.equal(await queue.flush(), true);
    assert.equal(sent.length, 2);
    assert.equal(queue.hasPending(), false);
});

test('submit joining an automatic save waits for newer unsent edits too', async (t) => {
    const response = deferred();
    const { queue, sent, tick } = batchClock(t, (batch, call) => call === 1 ? response.promise : Object.fromEntries(batch.map(item => [item.question_id, item.expected_version + 1])));
    for (let id = 1; id <= 5; id++) queue.update(id, a);
    await tick(0); queue.update(1, b);
    const submit = queue.flush();
    response.resolve({ 1: 1, 2: 1, 3: 1, 4: 1, 5: 1 });
    assert.equal(await submit, true);
    assert.equal(sent.length, 2);
    assert.deepEqual(sent[1][0].response, b);
    assert.equal(queue.hasPending(), false);
});

test('deadline flush sends fewer than five changes without waiting ten minutes', async (t) => {
    const { queue, sent } = batchClock(t);
    queue.update(1, a);
    assert.equal(await queue.flush(false), true);
    assert.equal(sent.length, 1);
    assert.equal(queue.hasPending(), false);
});

test('reverting the fifth question before dispatch returns to the original deadline', async (t) => {
    const { queue, sent, tick } = batchClock(t);
    for (let id = 1; id <= 5; id++) queue.update(id, a);
    queue.update(5, {});
    await tick(599999);
    assert.equal(sent.length, 0);
    await tick(1);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].length, 4);
});


test('final autosave jitter stays within 1.2–2 seconds', () => {
    assert.equal(finalAutosaveDelay(() => 0), 1200);
    assert.equal(finalAutosaveDelay(() => 0.5), 1600);
    assert.equal(finalAutosaveDelay(() => 0.999999), 2000);
});

test('an explicit submit flush bypasses autosave jitter and drains every pending answer', async () => {
    const sent = [];
    const queue = new AnswerQueue({ 1: {}, 2: {} }, {}, {
        send: async batch => { sent.push(batch); return { 1: 1, 2: 1 }; },
        persist: () => {}, changed: () => {}, delay: 600000, batchSize: 2, thresholdDelay: 800,
    });
    queue.update(1, a);
    queue.update(2, b);
    assert.equal(sent.length, 0);
    assert.equal(await queue.flush(), true);
    assert.equal(sent.length, 1);
    assert.equal(queue.hasPending(), false);
    queue.dispose();
});
