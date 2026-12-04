export function weekOf(date) {
 return shift(date,-weekday(date));
}
export function currentWeekStart(now=new Date()) {
 const localDay=new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Samara',year:'numeric',month:'2-digit',day:'2-digit'}).format(now);
 return weekOf(localDay);
}
export const START=currentWeekStart();
export const demoPassword = 'chronos';

const demoAccounts = {
 v: 'vladimir@chronos.test',
 e: 'elmir@chronos.test',
 a: 'admin@chronos.test',
};

function demoAdministrator() {
 return { id: 'a', name: 'Администратор', email: demoAccounts.a, role: 'admin',
  schedule: Array.from({ length: 7 }, () => []) };
}

export function withDemoAccounts(state) {
 const people = state.people.map(person => demoAccounts[person.id] && !person.email
  ? { ...person, email: demoAccounts[person.id] } : person);
 if (!people.some(person => person.id === 'a')) people.push(demoAdministrator());
 return { ...state, people };
}

export function demoAccount(state, email, password) {
 if (password !== demoPassword) return null;
 const address = email.trim().toLowerCase();
 return state.people.find(person => person.email?.toLowerCase() === address) || null;
}

export function savedDemoWeek(state) {
 if(state.demoWeek)return state.demoWeek;
 // Older browser saves contain the week in the task plans, without a separate field.
 const sample=state.tasks.find(task=>task.id==='CHR-12') || state.tasks[0];
 const firstDay=Object.keys(sample?.plan || {}).sort()[0];
 return firstDay ? weekOf(firstDay) : currentWeekStart();
}
export function uid(){
 if(globalThis.crypto.randomUUID)return globalThis.crypto.randomUUID();
 return Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)),byte=>byte.toString(16).padStart(2,'0')).join('');
}
export const clone=x=>JSON.parse(JSON.stringify(x));
export function dates(start=START){return Array.from({length:7},(_,i)=>shift(start,i));}
export function shift(date,n){let d=new Date(date+'T12:00:00Z');d.setUTCDate(d.getUTCDate()+n);return d.toISOString().slice(0,10);}
export function weekday(date){return (new Date(date+'T12:00:00Z').getUTCDay()+6)%7;}
export function validDate(date){
 if(!/^\d{4}-\d{2}-\d{2}$/.test(date))return false;
 const parsed=new Date(date+'T12:00:00Z');
 return Number.isFinite(parsed.getTime())&&parsed.toISOString().slice(0,10)===date;
}
export function minute(s){if(!/^\d{2}:\d{2}$/.test(s))return NaN;let [h,m]=s.split(':').map(Number);return h<=24&&m<60&&(h<24||m===0)?h*60+m:NaN;}
export function clock(n){return `${String(Math.floor(n/60)).padStart(2,'0')}:${String(n%60).padStart(2,'0')}`;}
export function intervals(text){if(!text.trim())return [];return text.split(';').map(x=>{let [a,b]=x.trim().split(/[-–]/);return [minute(a||''),minute(b||'')];});}
export function validateIntervals(xs){
 if(xs.some(([a,b])=>!Number.isFinite(a)||!Number.isFinite(b)||a<0||b>1440||a>=b||a%15||b%15))throw Error('Укажите интервалы ЧЧ:ММ–ЧЧ:ММ с шагом 15 минут; начало раньше конца.');
 let sorted=[...xs].sort((a,b)=>a[0]-b[0]);
 if(sorted.some((x,i)=>i>0&&x[0]<sorted[i-1][1]))throw Error('Рабочие интервалы пересекаются.');
 return sorted;
}
function union(xs){let result=[];for(let [a,b] of [...xs].sort((a,b)=>a[0]-b[0])){let last=result.at(-1);if(last&&a<=last[1])last[1]=Math.max(b,last[1]);else result.push([a,b]);}return result;}
function intervalHours(intervals) {
 const minutes = intervals.reduce((total, [start, end]) => total + end - start, 0);
 return minutes / 60;
}

export function dayAvailability(state, personId, date) {
 const person = state.people.find(item => item.id === personId);
 const changes = state.changes.filter(change => change.personId === personId && change.date === date);
 const added = changes.filter(change => change.kind === 'extra').map(change => [change.start, change.end]);
 const working = union([...(person.schedule[weekday(date)] || []), ...added]);
 const absences = union(changes.filter(change => change.kind === 'absence')
  .map(change => change.fullDay ? [0, 1440] : [change.start, change.end]));

 const intervals = [];
 for (const [start, end] of working) {
  let cursor = start;
  for (const [absenceStart, absenceEnd] of absences) {
   if (absenceEnd <= cursor) continue;
   if (absenceStart >= end) break;
   if (cursor < absenceStart) intervals.push([cursor, absenceStart]);
   cursor = absenceEnd;
   if (cursor >= end) break;
  }
  if (cursor < end) intervals.push([cursor, end]);
 }
 return { intervals, hours: intervalHours(intervals) };
}

export function available(state, personId, date) {
 return dayAvailability(state, personId, date).hours;
}
export function metrics(capacity,plan){let remaining=capacity-plan;let percent=capacity?plan/capacity*100:null;return {capacity,plan,remaining,free:Math.max(0,remaining),deficit:Math.max(0,-remaining),percent,tone:percent===null?(plan>0?'red':'none'):percent<50?'green':percent<=100?'yellow':'red'};}
export function day(state,personId,date){return metrics(available(state,personId,date),state.tasks.filter(x=>x.personId===personId).reduce((a,t)=>a+Number(t.plan[date]||0),0));}
export function period(state,personId,ds){let days=ds.map(d=>day(state,personId,d));return {...metrics(days.reduce((a,d)=>a+d.capacity,0),days.reduce((a,d)=>a+d.plan,0)),dailyDeficit:days.reduce((a,d)=>a+d.deficit,0)};}

export function rangeLoad(state, personId, from, to) {
 const person = state.people.find(item => item.id === personId);
 const length = (Date.parse(to) - Date.parse(from)) / 86400000 + 1;
 const weeks = Math.floor(length / 7);
 const startDay = weekday(from);
 const template = person.schedule.map(intervals => intervalHours(union(intervals)));
 let capacity = template.reduce((sum, hours, index) => {
  const offset = (index - startDay + 7) % 7;
  return sum + hours * (weeks + Number(offset < length % 7));
 }, 0);
 const changes = state.changes.filter(change => change.personId === personId && change.date >= from && change.date <= to);
 for (const date of new Set(changes.map(change => change.date))) {
  capacity += available(state, personId, date) - template[weekday(date)];
 }
 const plan = state.tasks.filter(task => task.personId === personId).reduce((sum, task) => {
  return sum + Object.entries(task.plan).reduce((hours, [date, value]) => {
   return date >= from && date <= to ? hours + (Number(value) || 0) : hours;
  }, 0);
 }, 0);
 return metrics(capacity, plan);
}
export function validateChange(state,change){
 if(!validDate(change.date))throw Error('Выберите дату.');
 if(!['extra','absence'].includes(change.kind))throw Error('Неизвестный тип изменения.');
 if(change.taskId){
  const task=state.tasks.find(task=>task.id===change.taskId);
  const previous=state.changes.find(item=>item.id===change.id&&item.personId===change.personId);
  if(!task||(task.personId!==change.personId&&previous?.taskId!==task.id)){
   throw Error('Выберите свою задачу или оставьте поле задачи пустым.');
  }
 }
 if(change.kind==='absence'&&change.fullDay)return;
 validateIntervals([[change.start,change.end]]);
 if(change.kind==='extra'){
  let p=state.people.find(p=>p.id===change.personId);
  validateIntervals([...(p.schedule[weekday(change.date)]||[]),...state.changes.filter(x=>x.kind==='extra'&&x.personId===change.personId&&x.date===change.date&&x.id!==change.id).map(x=>[x.start,x.end]),[change.start,change.end]]);
 }
}
export function replaceSchedule(state,personId,intervalsByDay){
 const next=clone(state);
 const person=next.people.find(person=>person.id===personId);
 person.schedule=intervalsByDay.map(validateIntervals);
 for(const change of next.changes.filter(change=>change.personId===personId&&change.kind==='extra')){
  try{validateChange(next,change);}
  catch{throw Error('Недельный шаблон пересекается с разовыми часами на '+change.date+'. Исправьте интервал.');}
 }
 return next;
}
export function validateTask(task){
 if(!task.title.trim()||!task.description.trim())throw Error('Заполните название и описание.');
 if(!Number.isFinite(+task.estimate)||+task.estimate<=0||(+task.estimate*4)%1)throw Error('Оценка должна быть больше 0 с шагом 0,25 часа.');
 if(!validDate(task.due))throw Error('Укажите срок задачи.');
 let total=0;
 for(let [date,value] of Object.entries(task.plan)){
  if(!validDate(date))throw Error('Укажите корректную дату дневного плана.');
  let n=Number(value);if(!Number.isFinite(n)||n<0||(n*4)%1)throw Error('Часы по дням: неотрицательные числа с шагом 0,25.');
  if(n>0&&date>task.due)throw Error('План выходит за срок. Сначала явно измените срок задачи.');total+=n;
 }
 if(Math.abs(total-Number(task.estimate))>.000001)throw Error('Сумма дневного плана должна равняться оценке задачи.');
}
export function replaceTask(state,task){let next=clone(state),index=next.tasks.findIndex(x=>x.id===task.id);if(index<0)next.tasks.push(clone(task));else next.tasks[index]=clone(task);return next;}
export function compareTaskPlan(state,next,task){
 const original=state.tasks.find(item=>item.id===task.id);
 const people=[...new Set([original?.personId,task.personId].filter(Boolean))];
 const affectedDates=[...new Set([...Object.keys(original?.plan||{}),...Object.keys(task.plan)])]
  .filter(date=>Number(original?.plan[date]||0)>0||Number(task.plan[date]||0)>0).sort();
 return people.flatMap(personId=>affectedDates.map(date=>({
  personId,date,before:day(state,personId,date),after:day(next,personId,date)
 })));
}
export function checkProposal(state,task){
 try{validateTask(task);}catch(e){return {allowed:false,reason:e.message};}
 if(!state.people.some(person=>person.id===task.personId&&person.role!=='admin'))return {allowed:false,reason:'Выберите участника с рабочей ролью.'};
 let original=state.tasks.find(x=>x.id===task.id);if(!original)return {allowed:false,reason:'Задача больше не существует.'};
 const rows=compareTaskPlan(state,replaceTask(state,task),task);
 let allowed=rows.every(r=>r.after.deficit<=r.before.deficit+.000001);
 return {allowed,reason:allowed?'Срок соблюдён; новый дефицит не создаётся.':'Вариант создаёт или увеличивает дефицит дня.',rows};
}
export function applyProposal(state,proposal,role){
 if(role!=='manager')throw Error('Недостаточно прав.');
 if(proposal.revision!==state.revision)throw Error('Данные изменились. Запросите новый расчёт.');
 let check=checkProposal(state,proposal.task);if(!check.allowed)throw Error(check.reason);
 let next=replaceTask(state,proposal.task);next.revision++;return next;
}
export function startTimer(state,personId,taskId,now=Date.now()){
 if(state.timers[personId])return state;
 let next=clone(state);next.timers[personId]={id:uid(),taskId,startedAt:now};return next;
}
export function stopTimer(state,personId,now=Date.now()){
 let timer=state.timers[personId];if(!timer)return state;
 let next=clone(state);next.entries.push({id:timer.id,personId,taskId:timer.taskId,start:timer.startedAt,end:Math.max(now,timer.startedAt)});delete next.timers[personId];return next;
}
export function seed(weekStart=currentWeekStart()){
 const schedule=[[[540,660],[780,900]],[[540,660],[780,900]],[],[[540,660],[780,900]],[[540,660],[780,900]],[],[]];
 const ds=dates(weekOf(weekStart));
 const timeOn=(dayIndex,time)=>Date.parse(ds[dayIndex]+'T'+time+':00+04:00');
 return withDemoAccounts({schema:1,revision:1,demoWeek:ds[0],people:[{id:'v',name:'Владимир',role:'employee',schedule},{id:'e',name:'Эльмир',role:'manager',schedule:Array.from({length:7},(_,i)=>i<5?[[540,780]]:[])},...['Анна','Илья','Мария'].map((name,i)=>({id:'demo'+i,name,role:'employee',schedule:clone(schedule)}))],
 changes:[],tasks:[
 {id:'CHR-12',title:'Настроить интеграцию API',description:'Добавить запросы, обработку ошибок и проверку интеграции.',estimate:5,due:ds[4],priority:'Высокий',status:'Запланирована',personId:'v',plan:Object.fromEntries(ds.slice(0,5).map(d=>[d,1]))},
 {id:'CHR-15',title:'Проверить отчёт',description:'Проверить расчёты графика и отчёт по часам.',estimate:15,due:ds[4],priority:'Средний',status:'В работе',personId:'v',plan:Object.fromEntries(ds.slice(0,5).map((d,i)=>[d,[4,4,1,3,3][i]]))},
 {id:'CHR-18',title:'Подготовить сервис расчёта',description:'Спроектировать интерфейс расчёта доступности.',estimate:10,due:ds[4],priority:'Высокий',status:'В работе',personId:'e',plan:Object.fromEntries(ds.slice(0,5).map(d=>[d,2]))}],
 entries:[{id:'entry1',personId:'v',taskId:'CHR-12',start:timeOn(3,'09:00'),end:timeOn(3,'11:00')},{id:'entry2',personId:'v',taskId:'CHR-12',start:timeOn(4,'09:00'),end:timeOn(4,'10:00')},{id:'entry3',personId:'e',taskId:'CHR-18',start:timeOn(3,'10:00'),end:timeOn(3,'12:00')}],timers:{},invitations:[]});
}
