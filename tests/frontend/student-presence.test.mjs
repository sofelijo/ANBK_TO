import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
const source = readFileSync(new URL('../../resources/js/Lib/StudentPresence.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { startStudentPresence } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
const settle = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); };
function scenario(t, send = async () => {}, visible = true, random = 0) {
    let now = 1000000, nextId = 0;
    const timers = new Map(), listeners = new Map(), calls = [];
    t.mock.method(Date, 'now', () => now);
    t.mock.method(Math, 'random', () => random);
    t.mock.method(globalThis, 'setTimeout', (callback, delay) => { const id = ++nextId; timers.set(id, { callback, at: now + delay }); return id; });
    t.mock.method(globalThis, 'clearTimeout', id => timers.delete(id));
    globalThis.document = {
        visibilityState: visible ? 'visible' : 'hidden',
        addEventListener: (type, callback) => listeners.set(type, callback),
        removeEventListener: type => listeners.delete(type),
    };
    globalThis.window = { axios: { post: async (...args) => { calls.push(args); return send(...args); } } };
    globalThis.route = name => name;
    const stop = startStudentPresence('attempt-toa');
    t.after(() => { stop(); delete globalThis.document; delete globalThis.window; delete globalThis.route; });
    const tick = async ms => {
        const target = now + ms;
        await settle();
        while (true) {
            const next = [...timers.entries()].filter(([, timer]) => timer.at <= target).sort((a, b) => a[1].at - b[1].at)[0];
            if (!next) break;
            now = next[1].at; timers.delete(next[0]); next[1].callback(); await settle();
        }
        now = target; await settle();
    };
    const visibility = async state => { document.visibilityState = state; listeners.get('visibilitychange')?.(); await settle(); };
    return { calls, timers, tick, stop, visibility };
}

test('heartbeat is immediate then waits at least 120 seconds', async t => {
    const { calls, tick } = scenario(t);
    await tick(0);
    assert.deepEqual(calls[0], ['student.presence', { attempt_id: 'attempt-toa' }, { timeout: 10000 }]);
    await tick(119999); assert.equal(calls.length, 1);
    await tick(1); assert.equal(calls.length, 2);
});

test('jitter spreads the next heartbeat and focus changes cannot bypass it', async t => {
    const { calls, tick, visibility } = scenario(t, undefined, true, 0.5);
    await tick(120000);
    for (let i = 0; i < 5; i++) { await visibility('hidden'); await visibility('visible'); }
    assert.equal(calls.length, 1);
    await tick(7500); assert.equal(calls.length, 2);
});

test('hidden tabs send nothing and become eligible on focus without an extra interval', async t => {
    const { calls, tick, visibility } = scenario(t, undefined, false);
    await tick(10000); assert.equal(calls.length, 0);
    await visibility('visible'); assert.equal(calls.length, 1);
    await visibility('hidden'); await tick(250000); assert.equal(calls.length, 1);
    await visibility('visible'); assert.equal(calls.length, 2);
});

test('no overlapping heartbeat even when focus returns while a request is pending', async t => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    const { calls, tick, visibility } = scenario(t, () => pending);
    await tick(130000);
    await visibility('hidden'); await visibility('visible');
    assert.equal(calls.length, 1);
    finish(); await settle();
});

test('authentication errors stop heartbeats instead of repeatedly requesting', async t => {
    const { calls, timers, tick, visibility } = scenario(t, async () => { throw { response: { status: 419 } }; });
    await tick(600000); await visibility('visible');
    assert.equal(calls.length, 1);
    assert.equal(timers.size, 0);
});

test('unmount cancels future heartbeat and cannot reschedule a late response', async t => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    const { calls, timers, tick, stop } = scenario(t, () => pending);
    stop(); finish(); await settle(); await tick(600000);
    assert.equal(calls.length, 1);
    assert.equal(timers.size, 0);
});
