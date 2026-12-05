import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';

const source = readFileSync(new URL('../../resources/js/Lib/ExamPackets.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const url = `data:text/javascript;base64,${Buffer.from(compiled + '\n//# sourceURL=toa-exam-packets.js\n').toString('base64')}`;
const fixture = JSON.parse(readFileSync(new URL('../fixtures/exam-packet-v1.json', import.meta.url)));
let serial = 0;
const fresh = () => import(`${url}#${serial++}`);
async function scenario(t, { denied = false, corrupt = false } = {}) {
    const rows = new Map(), calls = { slot: 0, release: 0, body: 0 };
    const cache = {
        match: async key => rows.get(typeof key === 'string' ? key : key.url)?.clone(),
        put: async (key, value) => rows.set(key, value.clone()),
        delete: async key => rows.delete(typeof key === 'string' ? key : key.url),
        keys: async () => [...rows.keys()].map(key => ({ url: key })),
    };
    t.mock.method(globalThis, 'fetch', async () => {
        calls.body++;
        const bytes = Buffer.from(fixture.ciphertext, 'base64');
        if (corrupt) bytes[0] ^= 1;
        return new Response(bytes);
    });
    const oldWindow = globalThis.window, oldCaches = globalThis.caches, oldRoute = globalThis.route, oldNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: {} });
    globalThis.window = { isSecureContext: true, axios: {
        post: async () => { calls.slot++; return { data: { lease: '12345678-1234-4234-8234-123456789abc' } }; },
        delete: async () => { calls.release++; },
    } };
    globalThis.caches = { open: async () => { if (denied) throw new Error('storage denied'); return cache; } };
    globalThis.route = () => '/student/packet-slots/lease';
    t.after(() => { globalThis.window = oldWindow; globalThis.caches = oldCaches; globalThis.route = oldRoute; if (oldNavigator) Object.defineProperty(globalThis, 'navigator', oldNavigator); else delete globalThis.navigator; });
    return { api: await fresh(), calls, rows };
}

test('decrypts the PHP AES-GCM fixture and restores per-student labels and responses', async t => {
    const { api, calls } = await scenario(t);
    const rows = await api.loadExamPacket(fixture.descriptor, { 1: { option_ids: [11] } });
    assert.equal(rows[0].prompt, 'SOAL TOA');
    assert.deepEqual(rows[0].options.map(row => [row.id, row.label]), [[12, 'A'], [11, 'B']]);
    assert.deepEqual(rows[0].response, { option_ids: [11] });
    assert.deepEqual(calls, { slot: 1, release: 1, body: 1 });
});

test('another student and a fresh page reuse ciphertext with zero slot or body requests', async t => {
    const { api, calls, rows } = await scenario(t);
    await api.loadExamPacket(fixture.descriptor, { 1: { option_ids: [11] } });
    const second = await fresh();
    const result = await second.loadExamPacket({ ...fixture.descriptor, choices: { 1: { options: [11, 12], matching: [], matrix: [] } } }, {});
    assert.equal(result[0].response, null);
    assert.deepEqual(result[0].options.map(row => row.id), [11, 12]);
    assert.deepEqual(calls, { slot: 1, release: 1, body: 1 });
    const persisted = await rows.values().next().value.arrayBuffer();
    assert.equal(Buffer.from(persisted).includes(Buffer.from('SOAL TOA')), false);
});

test('a truncated or altered packet is rejected and its download lease is released', async t => {
    const { api, calls, rows } = await scenario(t, { corrupt: true });
    await assert.rejects(api.loadExamPacket(fixture.descriptor, {}), /belum lengkap/);
    assert.equal(rows.size, 0);
    assert.equal(calls.release, 1);
});

test('a wrong decryption key cannot open the packet', async t => {
    const { api } = await scenario(t);
    await assert.rejects(api.loadExamPacket({ ...fixture.descriptor, key: Buffer.alloc(32).toString('base64') }, {}), { name: 'OperationError' });
});

test('browser cache restrictions fall back to memory without preventing the exam', async t => {
    const { api, calls } = await scenario(t, { denied: true });
    await api.loadExamPacket(fixture.descriptor, {});
    await api.loadExamPacket(fixture.descriptor, {});
    assert.equal(calls.body, 1);
});

test('personalization preserves IDs for matching and matrix answers and never mutates shared content', async () => {
    const { personalizePacket } = await fresh();
    const base = [
        { id: 1, numbered_options: false, options: [], matching: { right_items: [{ id: 'r1' }, { id: 'r2' }] }, matrix: null },
        { id: 2, numbered_options: false, options: [], matching: null, matrix: { columns: [{ id: 'yes' }, { id: 'no' }] } },
    ];
    const before = JSON.stringify(base);
    const result = personalizePacket(base, { order: [2, 1], choices: {
        1: { options: [], matching: ['r2', 'r1'], matrix: [] }, 2: { options: [], matching: [], matrix: ['no', 'yes'] },
    } }, { 1: { matches: { l1: 'r1' } }, 2: { matrix_answers: { row1: 'yes' } } });
    assert.equal(result[0].position, 1);
    assert.deepEqual(result[0].matrix.columns.map(row => row.id), ['no', 'yes']);
    assert.deepEqual(result[0].response, { matrix_answers: { row1: 'yes' } });
    assert.deepEqual(result[1].matching.right_items.map(row => row.id), ['r2', 'r1']);
    assert.equal(JSON.stringify(base), before);
    assert.throws(() => personalizePacket(base, { order: [1, 1], choices: {} }, {}), /tidak valid/);
});


test('two tabs serialize the first fill and the second reads the shared browser cache', async t => {
    const { api, calls } = await scenario(t);
    let previous = Promise.resolve();
    navigator.locks = { request: (_name, _options, run) => {
        const result = previous.then(run);
        previous = result.catch(() => {});
        return result;
    } };
    const second = await fresh();
    await Promise.all([api.ensureExamPacket(fixture.descriptor), second.ensureExamPacket(fixture.descriptor)]);
    assert.deepEqual(calls, { slot: 1, release: 1, body: 1 });
});
