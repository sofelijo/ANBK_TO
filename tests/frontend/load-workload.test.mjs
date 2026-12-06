import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
import { completionSchedule, resultAccessState, nextResultPollSeconds } from '../load/workload-policy.mjs';
const source = readFileSync(new URL('../../resources/js/Lib/SubmitAttempt.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, {compilerOptions:{target:ts.ScriptTarget.ES2022,module:ts.ModuleKind.ESNext}}).outputText;
const {canOpenResult,resultPollDelay}=await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);

test('load scenarios require the same result admission confirmation as the browser', () => {
    for (const payload of [{status:'processing'},{status:'submitted'},{status:'submitted',result_ready:false},{status:'submitted',result_ready:true},{status:'processing',result_ready:true}]) {
        assert.equal(resultAccessState(payload).admitted, canOpenResult(payload));
    }
    assert.deepEqual(resultAccessState({status:'submitted',result_ready:false}), {graded:true,admitted:false});
});
test('load polling follows server slots and browser backoff instead of repeated grading checks', () => {
    for (const payload of [{status:'processing'},{status:'submitted',result_after_seconds:123},{status:'submitted',result_after_seconds:-1},{status:'submitted',result_after_seconds:NaN},{status:'submitted',result_after_seconds:Infinity}]) {
        for(const poll of [0,3,100]) assert.equal(nextResultPollSeconds(payload,poll,()=>.5)*1000,resultPollDelay(payload,poll,()=>.5));
    }
});
const common={index:0,enteredAt:0,startAt:0,submitAfter:1400,questionCount:30,submitSpread:120};
test('normal profile spreads last batches 60–120 seconds before each planned submission', () => {
    const early=completionSchedule({...common,mode:'normal',random:()=>0});
    const late=completionSchedule({...common,mode:'normal',random:()=>.999});
    assert.notEqual(early.answerEnd,late.answerEnd);
    assert.equal(early.submitAt-early.answerEnd,60000);
    assert(late.submitAt-late.answerEnd>=60000 && late.submitAt-late.answerEnd<=120000);
});
test('burst profile deliberately converges last batches and can synchronize all submissions', () => {
    const a=completionSchedule({...common,mode:'burst',submitSpread:0,index:0});
    const b=completionSchedule({...common,mode:'burst',submitSpread:0,index:1199});
    assert.equal(a.answerEnd,b.answerEnd);assert.equal(a.submitAt,b.submitAt);
});
test('late arrivals still receive time to answer and invalid profile names fail before traffic', () => {
    const late=completionSchedule({...common,mode:'normal',enteredAt:1500000,random:()=>.5});
    assert(late.answerEnd>=1500000+30*4000);
    assert.throws(()=>completionSchedule({...common,mode:'unknown'}),/FINISH_MODE/);
    assert.throws(()=>completionSchedule({...common,mode:'normal',submitSpread:-1}),/SUBMIT_SPREAD/);
});
