import http from 'k6/http';
import { resultAccessState, nextResultPollSeconds, completionSchedule } from './workload-policy.mjs';
import { check, sleep, randomSeed } from 'k6';
import exec from 'k6/execution';
import { SharedArray } from 'k6/data';
import { Counter, Rate, Trend } from 'k6/metrics';
const path = __ENV.WORKLOAD;
const students = new SharedArray('students', () => JSON.parse(open(path)).students);
const operators = new SharedArray('operators', () => JSON.parse(open(path)).operators);
const metadata = new SharedArray('metadata', () => { const f=JSON.parse(open(path)); return [{ assessment_id:f.assessment_id, cookie_name:f.cookie_name }]; })[0];
const bases=(__ENV.BASE_URLS || __ENV.BASE_URL || 'http://127.0.0.1:18085').split(',');
const studentCount=Number(__ENV.STUDENTS || 1200), operatorCount=Number(__ENV.OPERATORS || 57);
const ramp=Number(__ENV.RAMP_SECONDS || 180), submitAfter=Number(__ENV.SUBMIT_AFTER_SECONDS || 1000);
const startAt=Number(__ENV.START_AT || Date.now());
const finishMode=__ENV.FINISH_MODE || 'normal';
const submitSpread=Number(__ENV.SUBMIT_SPREAD_SECONDS ?? (finishMode==='burst'?30:120));
const resultWait=Number(__ENV.RESULT_WAIT_SECONDS || __ENV.GRADING_WAIT_SECONDS || 600);
const timerCandidates=Number(__ENV.TIMER_GROUP_CANDIDATES ?? 120),monitorAfter=Number(__ENV.MONITOR_AFTER_SUBMIT_SECONDS ?? 180);
if(!['normal','burst'].includes(finishMode)||!Number.isFinite(submitSpread)||submitSpread<0||!Number.isFinite(resultWait)||resultWait<=0)throw new Error('Invalid finish mode, submit spread, or result wait budget.');
const maxDuration=__ENV.MAX_DURATION || `${Math.ceil((submitAfter+submitSpread+Math.max(resultWait,monitorAfter)+90)/60)}m`;
if (studentCount < 1 || studentCount > students.length || operatorCount < 1 || operatorCount > operators.length) throw new Error('Workload account count does not match the requested test.');
const authenticated=new Counter('students_authenticated'), started=new Counter('students_started'), submitted=new Counter('students_submitted'), graded=new Counter('students_graded');
const admittedParticipants=new Counter('students_result_admitted'),resultPages=new Counter('result_pages_loaded');
const admissionSuccess=new Rate('result_admission_success'),resultPageSuccess=new Rate('result_page_success'),admissionWait=new Trend('result_admission_wait_ms',true);
const monitoring=new Counter('operator_refreshes'), statusChecks=new Counter('individual_status_checks');
const workflow=new Rate('workflow_success'), integrity=new Rate('answer_integrity'), operatorSuccess=new Rate('operator_success'), gradingSuccess=new Rate('grading_success');
const timerSaves=new Counter('ten_minute_saves'), batchSaves=new Counter('five_question_saves'), submitSaves=new Counter('submit_flushes'), retryCount=new Counter('save_retries');
const queueWait=new Trend('start_queue_wait_ms',true), gradeWait=new Trend('grading_wait_ms',true);
export const options={
 insecureSkipTLSVerify:__ENV.DIRECT_TEST==='1',
 hosts:__ENV.DIRECT_TEST==='1'?{'toa-loadtest.test':'203.194.113.148'}:{},
 scenarios:{
  students:{executor:'per-vu-iterations',exec:'student',vus:studentCount,iterations:1,maxDuration},
  operators:{executor:'per-vu-iterations',exec:'operator',vus:operatorCount,iterations:1,maxDuration},
 },
 thresholds:{students_authenticated:[`count==${studentCount}`],students_started:[`count==${studentCount}`],students_submitted:[`count==${studentCount}`],students_graded:[`count==${studentCount}`],students_result_admitted:[`count==${studentCount}`],result_pages_loaded:[`count==${studentCount}`],result_admission_success:['rate==1'],result_page_success:['rate==1'],http_req_failed:['rate<0.01'],workflow_success:['rate==1'],answer_integrity:['rate==1'],operator_success:['rate==1'],grading_success:['rate==1'],'http_req_duration{step:login}':['p(95)<2000'],'http_req_duration{step:start}':['p(95)<2000'],'http_req_duration{step:autosave}':['p(95)<1000'],'http_req_duration{step:submit}':['p(95)<3000'],'http_req_duration{step:monitoring}':['p(95)<5000']},
 summaryTrendStats:['avg','med','p(95)','p(99)','max'],
};
function page(r){try{if(r.status!==200)return null;if((r.headers['Content-Type']||'').includes('json'))return r.json();const m=r.body.match(/data-page="([^"]+)"/);return m?JSON.parse(m[1].replace(/&quot;/g,'"').replace(/&#039;/g,"'").replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&amp;/g,'&')):null;}catch(_){return null;}}
function json(r){try{return r.json();}catch(_){return {};}}
function valid(r,component){const p=page(r),ok=!!p&&p.component===component;check(r,{[component+' valid']:()=>ok});if(!ok)console.warn(JSON.stringify({expected:component,status:r.status,component:p?.component,url:r.url,errors:p?.props?.errors}));return ok?p:null;}
function waitUntil(t){if(t>Date.now())sleep((t-Date.now())/1000);}
export function student(){
 const index=exec.scenario.iterationInTest, account=students[index], base=bases[index%bases.length];randomSeed(20261205+index);
 waitUntil(startAt+index*ramp*1000/studentCount);
 const initial=http.get(base+'/login',{tags:{step:'csrf'},timeout:'30s'}), p=page(initial);
 const token=initial.cookies['XSRF-TOKEN']?.[0]?.value;
 if(!token){workflow.add(false);return;}
 const headers={'Content-Type':'application/json','X-XSRF-TOKEN':decodeURIComponent(token),Origin:base,Referer:base+'/login'};
 const nav={...headers,'X-Inertia':'true','X-Inertia-Version':p?.version||''};
 const login=http.post(base+'/student-login',JSON.stringify({nisn:account.nisn,npsn:account.npsn,password:'load-test-only'}),{headers:nav,tags:{step:'login'},timeout:'60s'});
 if(!valid(login,'Dashboard')){workflow.add(false);return;}authenticated.add(1);
 const refreshed=http.cookieJar().cookiesForURL(base)['XSRF-TOKEN']?.[0];if(refreshed){headers['X-XSRF-TOKEN']=decodeURIComponent(refreshed);nav['X-XSRF-TOKEN']=headers['X-XSRF-TOKEN'];}
 let attempt=null,nextHeartbeat=0,pending={},firstChanged=null,versions={},expected={},ok=true;
 function heartbeat(){const r=http.post(base+'/student/presence',JSON.stringify({attempt_id:attempt?.public_id||null}),{headers,tags:{step:'heartbeat'},timeout:'10s'});check(r,{'heartbeat accepted':()=>r.status===204});ok=(r.status===204)&&ok;nextHeartbeat=Date.now()+120000+Math.random()*15000;}
 function flush(reason){
  const ids=Object.keys(pending);if(!ids.length)return true;
  const entries=ids.map(id=>({question_id:Number(id),expected_version:versions[id]||0,response:pending[id]}));
  let response,data;
  for(let retry=0;retry<6;retry++){
   response=http.put(base+'/attempts/'+attempt.public_id+'/answers',JSON.stringify({answers:entries}),{headers,tags:{step:'autosave'},timeout:'20s'});data=json(response);
   if(response.status===200&&ids.every(id=>Number.isInteger(data.versions?.[id])))break;
   if(!(response.status===0||response.status===429||response.status>=500))break;
   retryCount.add(1);sleep(Math.min(20,2**retry)+Math.random()*4);
  }
  const saved=response.status===200&&ids.every(id=>Number.isInteger(data.versions?.[id]));check(response,{'batch acknowledged':()=>saved});
  if(saved){for(const id of ids){versions[id]=data.versions[id];expected[id]=pending[id];}pending={};firstChanged=null;if(reason==='timer')timerSaves.add(1);else if(reason==='five')batchSaves.add(1);else submitSaves.add(1);}
  ok=saved&&ok;return saved;
 }
 function pauseUntil(until){
  while(Date.now()<until){
   if(Date.now()>=nextHeartbeat)heartbeat();
   if(firstChanged!==null&&Date.now()-firstChanged>=600000&&!flush('timer'))return false;
   const due=Math.min(until,nextHeartbeat,firstChanged===null?Infinity:firstChanged+600000);
   if(due>Date.now())sleep((due-Date.now())/1000);
  }return true;
 }
 heartbeat();
 if(!valid(http.get(base+'/assessments',{headers:nav,tags:{step:'list'}}),'Assessments/Index'))ok=false;
 const requested=Date.now(),queueDeadline=requested+720000;
 let response=http.post(base+'/assessments/'+metadata.assessment_id+'/start',null,{headers:nav,tags:{step:'start'},timeout:'60s'});
 let current=page(response);
 while(current?.component==='Attempts/Prepare'&&Date.now()<queueDeadline){const until=Date.parse(current.props.assessment.queued_until);if(!Number.isFinite(until))break;pauseUntil(Math.max(Date.now()+150,until+150));response=http.post(base+'/assessments/'+metadata.assessment_id+'/start',null,{headers:nav,tags:{step:'start'},timeout:'60s'});current=page(response);}
 const startedPage=valid(response,'Attempts/Show');
 if(!startedPage?.props?.attempt?.questions?.length){workflow.add(false);return;}
 attempt=startedPage.props.attempt;queueWait.add(Date.now()-requested);started.add(1);heartbeat();
 const questions=attempt.questions;versions=Object.fromEntries(questions.map(q=>[q.id,attempt.answer_versions?.[q.id]||0]));
 const enteredAt=Date.now();
 const {answerEnd,submitAt}=completionSchedule({mode:finishMode,index,enteredAt,startAt,submitAfter,questionCount:questions.length,submitSpread});
 const timerGroup=index<timerCandidates&&index%10===0;
 for(let i=0;i<questions.length;i++){
  const due=timerGroup?(i<2?enteredAt+(i+1)*5000:enteredAt+660000+(i-2)*4000):enteredAt+(i+1)*Math.max(4000,(answerEnd-enteredAt)/questions.length);
  if(!pauseUntil(due)){workflow.add(false);return;}
  const q=questions[i],option=q.options.find(o=>o.content==='Pilihan A')||q.options[0];
  pending[q.id]={option_ids:[option.id]};firstChanged??=Date.now();
  if(Object.keys(pending).length>=5&&!flush('five')){workflow.add(false);return;}
  if(i===14){const resumed=valid(http.get(base+'/attempts/'+attempt.public_id,{headers:nav,tags:{step:'resume'}}),'Attempts/Show');const match=!!resumed&&Object.entries(expected).every(([id,a])=>JSON.stringify(resumed.props.attempt.questions.find(q=>String(q.id)===id)?.response?.option_ids)===JSON.stringify(a.option_ids));integrity.add(match);ok=match&&ok;}
 }
 if(!pauseUntil(submitAt)||!flush('submit')){workflow.add(false);return;}
 const resumed=valid(http.get(base+'/attempts/'+attempt.public_id,{headers:nav,tags:{step:'resume'}}),'Attempts/Show');
 const match=!!resumed&&questions.length===30&&Object.entries(expected).length===30&&Object.entries(expected).every(([id,a])=>JSON.stringify(resumed.props.attempt.questions.find(q=>String(q.id)===id)?.response?.option_ids)===JSON.stringify(a.option_ids));integrity.add(match);ok=match&&ok;
 const event=http.post(base+'/attempts/'+attempt.public_id+'/events',JSON.stringify({event_type:'connection_restored',payload:{synthetic_test:true}}),{headers,tags:{step:'event'}});ok=(event.status===201)&&ok;
 let receipt=null;
 for(let retry=0;retry<6;retry++){
  const r=http.post(base+'/attempts/'+attempt.public_id+'/submit',JSON.stringify({answer_versions:versions}),{headers:{...headers,Accept:'application/json'},tags:{step:'submit'},timeout:'45s'});
  const d=json(r);if([200,202].includes(r.status)&&d.accepted===true&&d.public_id===attempt.public_id){receipt=d;break;}
  if(!(r.status===0||r.status===408||r.status===429||r.status>=500))break;
  sleep(Math.min(20,2**retry)+Math.random()*3);
 }
 check(receipt,{'durable receipt':()=>!!receipt});if(!receipt){workflow.add(false);gradingSuccess.add(false);return;}submitted.add(1);
 if(index%20===0){const r=http.post(base+'/attempts/'+attempt.public_id+'/submit',JSON.stringify({answer_versions:versions}),{headers:{...headers,Accept:'application/json'},tags:{step:'duplicate-submit'},timeout:'45s'});ok=json(r).accepted===true&&ok;}
 workflow.add(ok);
 const acceptedAt=Date.now(),deadline=acceptedAt+resultWait*1000;
 let gradeSeen=receipt.status==='submitted',gradeSeenAt=gradeSeen?acceptedAt:null,admitted=false,payload={};
 if(gradeSeen){graded.add(1);gradeWait.add(0);}
 for(let poll=0;!admitted&&Date.now()<deadline;poll++){
  sleep(Math.min(nextResultPollSeconds(payload,poll),Math.max(0,(deadline-Date.now())/1000)));
  if(Date.now()>=deadline)break;
  const response=http.get(base+'/attempts/'+attempt.public_id+'/grading-status',{headers,tags:{step:'grading-status'},timeout:'20s'});
  payload=response.status===200?json(response):{};const state=resultAccessState(payload);
  if(state.graded&&!gradeSeen){gradeSeen=true;gradeSeenAt=Date.now();graded.add(1);gradeWait.add(gradeSeenAt-acceptedAt);}
  admitted=state.admitted;
 }
 gradingSuccess.add(gradeSeen);admissionSuccess.add(admitted);
 if(admitted){
  admittedParticipants.add(1);admissionWait.add(Date.now()-gradeSeenAt);
  const result=valid(http.get(base+'/attempts/'+attempt.public_id+'/result',{headers:nav,tags:{step:'result'},timeout:'30s'}),'Attempts/Result');
  const lightweight=!!result&&result.props.summaryOnly===true&&result.props.questionReviews?.length===0;
  check(result,{'lightweight result loaded':()=>lightweight});resultPageSuccess.add(lightweight);if(lightweight)resultPages.add(1);
 }else resultPageSuccess.add(false);
}
export function operator(){
 const index=exec.scenario.iterationInTest,account=operators[index],base=bases[index%bases.length];randomSeed(57000+index);
 waitUntil(startAt+index*120000/operatorCount);
 http.cookieJar().set(base,metadata.cookie_name,encodeURIComponent(account.cookie));
 const first=http.get(base+'/monitoring?assessment_id='+metadata.assessment_id,{tags:{step:'operator-open'},timeout:'30s'}), p=valid(first,'Monitoring/Index');
 if(!p){operatorSuccess.add(false);return;}
 let ok=p.props.aiAnalysis===null;
 const nav={'X-Inertia':'true','X-Inertia-Version':p.version,Accept:'application/json'};
 const list=http.get(base+'/school/students',{headers:nav,tags:{step:'operator-students'},timeout:'30s'});ok=!!valid(list,'Schools/Students/Index')&&ok;
 const monitorEnd=startAt+(submitAfter+submitSpread+monitorAfter)*1000;
 for(let turn=0;Date.now()<monitorEnd;turn++){
  const status=http.get(base+'/school/students/'+account.student_id+'/presence',{headers:{Accept:'application/json'},tags:{step:'individual-status'},timeout:'10s'});const d=json(status);const good=status.status===200&&d.student_id===account.student_id;check(status,{'single student check':()=>good});if(good)statusChecks.add(1);ok=good&&ok;
  sleep(Math.min(120+Math.random()*5,Math.max(0,(monitorEnd-Date.now())/1000)));
  if(Date.now()>=monitorEnd)break;
  const r=http.get(base+'/monitoring?assessment_id='+metadata.assessment_id,{headers:{...nav,'X-Inertia-Partial-Component':'Monitoring/Index','X-Inertia-Partial-Data':'monitor,aiAnalysis'},tags:{step:'monitoring'},timeout:'30s'});const refreshed=valid(r,'Monitoring/Index');const goodMonitor=!!refreshed&&refreshed.props.aiAnalysis===null&&refreshed.props.monitor?.assessment?.id===metadata.assessment_id;check(r,{'monitoring refreshed without analysis':()=>goodMonitor});if(goodMonitor)monitoring.add(1);ok=goodMonitor&&ok;
 }
 operatorSuccess.add(ok);
}
export function handleSummary(data){return{[__ENV.RESULT_JSON||'load-result.json']:JSON.stringify({...data,workload:{finish_mode:finishMode,students:studentCount,operators:operatorCount,login_ramp_seconds:ramp,submit_after_seconds:submitAfter,submit_spread_seconds:submitSpread,result_wait_seconds:resultWait,timer_group_candidates:timerCandidates,monitor_after_submit_seconds:monitorAfter,max_duration:maxDuration}},null,2),stdout:JSON.stringify({metrics:Object.fromEntries(Object.entries(data.metrics).filter(([k])=>['students_authenticated','students_started','students_submitted','students_graded','students_result_admitted','result_pages_loaded','result_admission_success','result_page_success','operator_refreshes','individual_status_checks','workflow_success','answer_integrity','operator_success','grading_success','http_req_failed'].includes(k)))},null,2)+'\n'};}
