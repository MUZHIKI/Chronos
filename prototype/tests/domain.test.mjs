import test from 'node:test';
import assert from 'node:assert/strict';
import {seed,dates,shift,currentWeekStart,savedDemoWeek,day,period,available,metrics,validateIntervals,validateChange,validateTask,checkProposal,applyProposal,startTimer,stopTimer,clone} from '../src/domain.mjs';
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
