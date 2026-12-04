import test from 'node:test';
import assert from 'node:assert/strict';
import {seed,dates,shift,currentWeekStart,savedDemoWeek,day,dayAvailability,period,rangeLoad,available,metrics,validateIntervals,validateChange,validateTask,replaceSchedule,replaceTask,compareTaskPlan,checkProposal,applyProposal,startTimer,stopTimer,clone,demoAccount,demoPassword,withDemoAccounts} from '../src/domain.mjs';
test('16 + 3 часа только на выбранной неделе; дневной дефицит остаётся',()=>{
 let s=seed(),ds=dates();assert.equal(period(s,'v',ds).capacity,16);assert.equal(period(s,'v',ds).deficit,4);
 let c={id:'extra',personId:'v',date:ds[2],kind:'extra',start:540,end:720};validateChange(s,c);s.changes.push(c);
 assert.equal(period(s,'v',ds).capacity,19);assert.equal(period(s,'v',ds).deficit,1);
 assert.equal(period(s,'v',ds).dailyDeficit,2);assert.equal(day(s,'v',ds[0]).deficit,1);
 assert.equal(period(s,'v',dates(shift(ds[0],7))).capacity,16);
});
test('отсутствия объединяются, вычитается только пересечение с рабочим временем',()=>{
 let s=seed();s.changes=[{personId:'v',date:dates()[0],kind:'absence',start:480,end:600},{personId:'v',date:dates()[0],kind:'absence',start:540,end:630}];
 assert.equal(available(s,'v',dates()[0]),2.5);
 s.changes.push({personId:'v',date:dates()[0],kind:'absence',fullDay:true});assert.equal(available(s,'v',dates()[0]),0);
});
test('таблица показывает общие рабочие интервалы после разовых часов и отсутствия', () => {
 const state = seed();
 const monday = state.demoWeek;
 state.changes = [
  { personId: 'v', date: monday, kind: 'extra', start: 660, end: 720 },
  { personId: 'v', date: monday, kind: 'absence', start: 600, end: 630 },
  { personId: 'v', date: monday, kind: 'absence', start: 615, end: 645 },
 ];
 assert.deepEqual(dayAvailability(state, 'v', monday), { intervals: [[540, 600], [645, 720], [780, 900]], hours: 4.25 });
 assert.equal(day(state, 'v', monday).capacity, 4.25);
 assert.deepEqual(dayAvailability(state, 'v', shift(monday, 7)), { intervals: [[540, 660], [780, 900]], hours: 4 });
});
test('границы цветов, отсутствие процента при нуле и отдельная доля задачи',()=>{
 assert.equal(metrics(4,1.99).tone,'green');assert.equal(metrics(4,2).tone,'yellow');assert.equal(metrics(4,4).tone,'yellow');assert.equal(metrics(4,4.25).tone,'red');
 assert.equal(metrics(0,0).percent,null);assert.equal(metrics(0,0).tone,'none');assert.equal(metrics(0,1).tone,'red');assert.equal(metrics(20,10).percent,50);
});
test('ошибки интервалов, шаг 15 минут и пересечение разовых часов с шаблоном',()=>{
 assert.throws(()=>validateIntervals([[540,660],[630,720]]));assert.throws(()=>validateIntervals([[541,660]]));
 assert.throws(()=>validateChange(seed(),{personId:'v',date:dates()[0],kind:'extra',start:600,end:720}));
 assert.doesNotThrow(()=>validateIntervals([[540,660],[660,720]]));
});
test('сумма плана, положительная оценка и срок',()=>{
 let t=clone(seed().tasks[0]);assert.doesNotThrow(()=>validateTask(t));t.estimate=6;assert.throws(()=>validateTask(t));t.estimate=5;t.due=dates()[3];assert.throws(()=>validateTask(t));t.estimate=NaN;assert.throws(()=>validateTask(t));
});
test('перенос не маскирует дневную перегрузку, проверка для обоих участников',()=>{
 let s=seed(),t=clone(s.tasks[0]);t.plan[dates()[2]]=0;t.plan[dates()[3]]=2;
 assert.equal(checkProposal(s,t).allowed,false);
 t=clone(s.tasks[0]);t.personId='e';let p={task:t,revision:s.revision};assert.equal(checkProposal(s,t).allowed,true);
 let next=applyProposal(s,p,'manager');assert.equal(next.tasks[0].personId,'e');assert.equal(s.tasks[0].personId,'v');assert.equal(day(next,'e',dates()[2]).plan,3);
 assert.throws(()=>applyProposal(s,p,'employee'));assert.throws(()=>applyProposal({...s,revision:2},p,'manager'));
});
test('таймер один; повторная остановка не дублирует факт; план не меняется',()=>{
 let s=seed(),before=clone(s.tasks),n=s.entries.length;
 s=startTimer(s,'v','CHR-12',1000);let id=s.timers.v.id;s=startTimer(s,'v','CHR-15',2000);assert.equal(s.timers.v.id,id);
 s=stopTimer(s,'v',3601000);s=stopTimer(s,'v',3602000);assert.equal(s.entries.length,n+1);assert.equal(s.entries.at(-1).end-s.entries.at(-1).start,3600000);assert.deepEqual(s.tasks,before);
});

test('пример привязан к выбранной неделе, сохранённые планы открываются на своей неделе',()=>{
 const current=currentWeekStart();
 const monday=shift(current,35);
 const ds=dates(monday);
 const s=seed(ds[2]);
 assert.equal(savedDemoWeek(s),monday);
 assert.equal(period(s,'v',ds).plan,20);
 assert.equal(period(s,'v',dates(current)).plan,0);
 assert.ok(s.tasks.every(t=>t.due===ds[4]));
 assert.ok(s.entries.every(e=>ds.includes(new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Samara'}).format(e.start))));
 delete s.demoWeek;
 assert.equal(savedDemoWeek(s),monday);
 const sundayEvening=new Date(ds[6]+'T21:00:00Z');
 assert.equal(currentWeekStart(sundayEvening),shift(monday,7));
});

test('новый недельный шаблон не пересекается с уже сохранёнными разовыми часами', () => {
 const state = seed();
 const date = dates(state.demoWeek)[2];
 state.changes.push({ id: 'extra', personId: 'v', date, kind: 'extra', start: 540, end: 720 });
 const schedule = clone(state.people[0].schedule);
 schedule[2] = [[600, 660]];
 assert.throws(() => replaceSchedule(state, 'v', schedule), /разовыми часами/);
 assert.deepEqual(state.people[0].schedule[2], []);
 schedule[2] = [[720, 780]];
 const next = replaceSchedule(state, 'v', schedule);
 assert.equal(available(next, 'v', date), 4);
});

test('предпросмотр переназначения охватывает обе недели и обоих исполнителей', () => {
 const state = seed();
 const thisMonday = state.demoWeek;
 const nextMonday = shift(thisMonday, 7);
 const original = state.tasks[0];
 const task = clone(original);
 task.personId = 'e';
 task.due = nextMonday;
 task.plan = { [nextMonday]: 5 };
 const next = replaceTask(state, task);
 const rows = compareTaskPlan(state, next, task);
 assert.ok(rows.some(row => row.personId === 'v' && row.date === thisMonday && row.after.plan === row.before.plan - 1));
 assert.ok(rows.some(row => row.personId === 'e' && row.date === nextMonday && row.after.plan === 5));
 assert.equal(checkProposal(state, task).allowed, false);
 assert.equal(state.tasks[0].personId, 'v');
});

test('привязка разового изменения сохраняет дневной план и историю при переназначении', () => {
 const state = seed();
 const date = dates(state.demoWeek)[2];
 const change = { id: 'linked', personId: 'v', taskId: 'CHR-12', date, kind: 'extra', start: 540, end: 720 };
 assert.doesNotThrow(() => validateChange(state, change));
 assert.doesNotThrow(() => validateChange(state, { ...change, taskId: null }));
 assert.throws(() => validateChange(state, { ...change, taskId: 'CHR-18' }), /свою задачу/);
 state.changes.push(change);
 assert.equal(day(state, 'v', date).capacity, 3);
 assert.equal(day(state, 'v', date).plan, 2);

 const next = replaceTask(state, { ...state.tasks[0], personId: 'e' });
 assert.equal(available(next, 'v', date), 3);
 assert.doesNotThrow(() => validateChange(next, change));
 assert.throws(() => validateChange(next, { ...change, id: 'new' }), /свою задачу/);
});

test('учётные записи сохраняют назначенные роли и данные в старой копии', () => {
 const legacy = seed();
 legacy.people = legacy.people.filter(person => person.id !== 'a').map(({ email, ...person }) => person);
 legacy.people[0].role = 'manager';
 legacy.changes.push({ id: 'legacy', personId: 'v', kind: 'absence', fullDay: true, date: legacy.demoWeek });
 const state = withDemoAccounts(legacy);
 assert.equal(demoAccount(state, '  VLADIMIR@CHRONOS.TEST ', demoPassword).role, 'manager');
 assert.equal(demoAccount(state, 'admin@chronos.test', demoPassword).role, 'admin');
 assert.equal(demoAccount(state, 'elmir@chronos.test', 'wrong'), null);
 assert.equal(demoAccount(state, 'unknown@chronos.test', demoPassword), null);
 assert.deepEqual(state.changes, legacy.changes);
 assert.deepEqual(state.tasks, legacy.tasks);
 assert.equal(withDemoAccounts(state).people.length, state.people.length);
});

test('остаток до срока учитывает все задачи исполнителя и изменения доступности в периоде', () => {
 const state = seed();
 const days = dates(state.demoWeek);
 const due = shift(days[4], 7);
 state.changes.push(
  { personId: 'v', date: days[2], kind: 'extra', start: 540, end: 720 },
  { personId: 'v', date: due, kind: 'absence', fullDay: true },
  { personId: 'v', date: shift(due, 1), kind: 'extra', start: 540, end: 720 },
 );
 assert.equal(rangeLoad(state, 'v', days[0], days[4]).remaining, -1);
 const result = rangeLoad(state, 'v', days[0], due);
 assert.equal(result.capacity, 31);
 assert.equal(result.plan, 20);
 assert.equal(result.remaining, 11);
});
