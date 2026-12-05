import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';

const source = readFileSync(new URL('../../resources/js/Lib/PeakTraffic.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { createPeakTrafficClock, guardPeakTrafficRequest } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
const time = value => Date.parse(value);
const policy = {
    serverNow: '2026-12-07T06:29:00+07:00',
    windows: [7, 8, 9, 10].map(day => ({
        startsAt: `2026-12-${String(day).padStart(2, '0')}T06:30:00+07:00`,
        endsAt: `2026-12-${String(day).padStart(2, '0')}T12:30:00+07:00`,
    })),
};

test('blocks sessions 1–3 on each of the four dates, with an exclusive end boundary', () => {
    const clock = createPeakTrafficClock(policy, time(policy.serverNow));
    for (const { startsAt, endsAt } of policy.windows) {
        assert.equal(clock.currentWindow(time(startsAt) - 1), null);
        assert.equal(clock.currentWindow(time(startsAt)).endsAt, endsAt);
        assert.equal(clock.currentWindow(time(endsAt) - 1).endsAt, endsAt);
        assert.equal(clock.currentWindow(time(endsAt)), null);
        assert.equal(clock.currentWindow(time(endsAt) + 1800000), null);
    }
    assert.equal(clock.currentWindow(time('2026-12-11T08:00:00+07:00')), null);
});

test('uses server time when a browser clock is hours ahead or behind', () => {
    for (const difference of [-36000000, 36000000]) {
        const browserNow = time(policy.serverNow) + difference;
        const clock = createPeakTrafficClock(policy, browserNow);
        assert.equal(clock.currentWindow(browserNow), null);
        assert.equal(clock.nextBoundary(browserNow), browserNow + 60000);
        assert.ok(clock.currentWindow(browserNow + 60000));
        assert.equal(clock.currentWindow(browserNow + 21660000), null);
    }
});

test('a delayed poll from a suspended tab is rejected before any network call', t => {
    let now = time(policy.serverNow), requests = 0, blocked = 0;
    t.mock.method(Date, 'now', () => now);
    const clock = createPeakTrafficClock(policy);
    const send = () => { requests++; return 'sent'; };
    assert.equal(guardPeakTrafficRequest(clock, () => blocked++, send), 'sent');
    now = time('2026-12-07T09:45:00+07:00');
    for (let poll = 0; poll < 10; poll++) {
        assert.throws(() => guardPeakTrafficRequest(clock, () => blocked++, send), { name: 'AbortError' });
    }
    assert.equal(requests, 1);
    assert.equal(blocked, 10);
    now = time('2026-12-07T12:30:00+07:00');
    assert.equal(guardPeakTrafficRequest(clock, () => blocked++, send), 'sent');
    assert.equal(requests, 2);
});

test('exempt roles with a null policy are never intercepted or scheduled', () => {
    const clock = createPeakTrafficClock(null);
    assert.equal(clock.currentWindow(time('2026-12-07T08:30:00+07:00')), null);
    assert.equal(clock.nextBoundary(), null);
    assert.equal(guardPeakTrafficRequest(clock, () => assert.fail('Exempt role was blocked'), () => 'sent'), 'sent');
});

test('the local timer advances through each start and end and expires permanently', () => {
    const clock = createPeakTrafficClock(policy, time(policy.serverNow));
    for (let i = 0; i < policy.windows.length; i++) {
        const { startsAt, endsAt } = policy.windows[i];
        assert.equal(clock.nextBoundary(time(startsAt)), time(endsAt));
        assert.equal(clock.nextBoundary(time(endsAt)), policy.windows[i + 1] ? time(policy.windows[i + 1].startsAt) : null);
    }
});


test('partial page reloads with the same policy cannot rewind the restriction clock', t => {
    let now = time(policy.serverNow);
    t.mock.method(Date, 'now', () => now);
    const clock = createPeakTrafficClock(policy);
    now += 120000;
    clock.updatePolicy(JSON.parse(JSON.stringify(policy)));
    assert.ok(clock.currentWindow());
    clock.updatePolicy(null);
    assert.equal(clock.currentWindow(), null);
});
