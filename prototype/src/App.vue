<script setup>
import {ref,computed,onUnmounted,watch,nextTick} from 'vue';
import {savedDemoWeek,uid,clone,dates,shift,clock,minute,intervals,validateIntervals,available,day,period,metrics,validateChange,validateTask,replaceTask,checkProposal,applyProposal,startTimer,stopTimer,seed} from './domain.mjs';
const KEY='chronos.lab2.v1';
let initial=seed(),loadError='';
try{let saved=localStorage.getItem(KEY);if(saved){let p=JSON.parse(saved);if(p.schema!==1||!Array.isArray(p.tasks)||!Array.isArray(p.people))throw Error();initial=p;}}catch{loadError='Локальные данные не прочитаны. Загружен учебный пример.';}
const state=ref(initial),role=ref('employee'),logged=ref(false),route=ref('week'),menu=ref(false),week=ref(savedDemoWeek(initial)),personId=ref('v');
const toast=ref(loadError),error=ref(''),networkError=ref(false),selectedDay=ref(shift(week.value,2));
const login=ref({email:'vladimir@chronos.test',password:'chronos',role:'employee'}),loginErrors=ref(0),lockedUntil=ref(0);
const tick=ref(Date.now()),interval=setInterval(()=>tick.value=Date.now(),1000);onUnmounted(()=>clearInterval(interval));
const isManager=computed(()=>role.value==='manager');
const isAdmin=computed(()=>role.value==='admin');
const person=computed(()=>state.value.people.find(p=>p.id===personId.value));
const ds=computed(()=>dates(week.value));
const summary=computed(()=>period(state.value,personId.value,ds.value));
const visibleTasks=computed(()=>state.value.tasks.filter(t=>isManager.value||t.personId===personId.value));
const who=id=>state.value.people.find(p=>p.id===id)?.name||'Участник';
const format=n=>new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(n);
const dateLabel=d=>new Date(d+'T12:00:00Z').toLocaleDateString('ru-RU',{day:'numeric',month:'short',timeZone:'UTC'});
const dow=d=>new Date(d+'T12:00:00Z').toLocaleDateString('ru-RU',{weekday:'short',timeZone:'UTC'});
const percent=m=>m.percent===null?'—':format(m.percent)+'%';
const status=m=>m.tone==='red'?'Перегрузка':m.tone==='none'?'Нет рабочих часов':m.tone==='green'?'Менее 50%':'50–100%';
const heading=computed(()=>({week:'Мой план недели',schedule:'Мой график',tasks:'Задачи',task:'Карточка задачи',time:'Учёт времени',team:'Загрузка команды',ai:'Помощь с перегрузкой',members:'Участники и роли'}[route.value]));
const navigation=computed(()=>isAdmin.value?[['members','Участники']]:[['week','План недели'],['schedule','Мой график'],['tasks','Задачи'],['time','Учёт времени'],...(isManager.value?[['team','Команда']]:[])]);
function go(to){if(!['team','ai'].includes(to))personId.value='v';route.value=to;menu.value=false;error.value='';proposal.value=null;}
function persist(next,message='Сохранено в локальном прототипе'){
 if(networkError.value)throw Error('Имитация сбоя сохранения. Изменения не сохранены; повторите попытку.');
 try{localStorage.setItem(KEY,JSON.stringify(next));}catch{throw Error('Локальное хранилище недоступно или заполнено. Изменения не сохранены.');}
 state.value=next;toast.value=message;error.value='';
}
function run(fn){try{error.value='';toast.value='';fn();}catch(e){error.value=e.message;}}
watch(error,async value=>{if(value){await nextTick();document.querySelector('[role="alert"]')?.focus();}});
function signIn(){run(()=>{
 if(tick.value<lockedUntil.value)throw Error('Вход заблокирован на 15 минут после пяти ошибок.');
 if(login.value.email!=='vladimir@chronos.test'||login.value.password!=='chronos'){
  loginErrors.value++;if(loginErrors.value>=5)lockedUntil.value=Date.now()+15*60*1000;
  throw Error(loginErrors.value>=5?'Пять ошибок: вход заблокирован на 15 минут.':'Неверные демонстрационные данные.');
 }
 role.value=login.value.role;logged.value=true;toast.value='';go(isAdmin.value?'members':'week');loginErrors.value=0;
});}
function reset(){run(()=>{
 persist(seed(week.value),'Учебный пример восстановлен на выбранной неделе');
 personId.value='v';selectedDay.value=shift(week.value,2);
 change.value={id:'',date:shift(week.value,2),kind:'extra',start:'09:00',end:'12:00',fullDay:false};
 entry.value={id:'',date:shift(week.value,4),start:'13:00',end:'14:00'};
 timeTask.value='CHR-12';changePreview.value=null;taskPreview.value=null;loadSchedule();
 go(isAdmin.value?'members':'week');
});}
function moveWeek(n){
 const previous=week.value;
 week.value=shift(previous,n*7);
 selectedDay.value=shift(week.value,2);
 if(!change.value.id && change.value.date===shift(previous,2))change.value.date=shift(week.value,2);
 if(!entry.value.id && entry.value.date===shift(previous,4))entry.value.date=shift(week.value,4);
}

const schedule=ref([]),schedulePreview=ref(null);
function loadSchedule(){schedule.value=person.value.schedule.map(xs=>xs.map(([a,b])=>`${clock(a)}–${clock(b)}`).join('; '));schedulePreview.value=null;}
loadSchedule();
function previewSchedule(){run(()=>{let next=clone(state.value);next.people.find(p=>p.id===personId.value).schedule=schedule.value.map(x=>validateIntervals(intervals(x)));schedulePreview.value=next;});}
function saveSchedule(){run(()=>{if(!schedulePreview.value)throw Error('Сначала проверьте график.');let next=clone(schedulePreview.value);next.revision++;persist(next);schedulePreview.value=null;});}
watch(schedule,()=>schedulePreview.value=null,{deep:true});
const change=ref({id:'',date:shift(week.value,2),kind:'extra',start:'09:00',end:'12:00',fullDay:false}),changePreview=ref(null);
const ownChanges=computed(()=>state.value.changes.filter(c=>c.personId===personId.value));
watch(change,()=>changePreview.value=null,{deep:true});
function makeChange(){return {...change.value,id:change.value.id||uid(),personId:personId.value,start:minute(change.value.start),end:minute(change.value.end)};}
function previewChange(){run(()=>{let c=makeChange();validateChange(state.value,c);let next=clone(state.value);next.changes=next.changes.filter(x=>x.id!==c.id);next.changes.push(c);changePreview.value=next;});}
function saveChange(){run(()=>{if(!changePreview.value)throw Error('Сначала посмотрите новый расчёт.');let next=clone(changePreview.value);next.revision++;persist(next);change.value.id='';changePreview.value=null;});}
function editChange(c){change.value={...c,start:clock(c.start||0),end:clock(c.end||1440)};}
function deleteChange(c){run(()=>{let next=clone(state.value);next.changes=next.changes.filter(x=>x.id!==c.id);next.revision++;persist(next,'Изменение на дату удалено; часы пересчитаны');});}

const filter=ref({status:'',priority:'',due:'',personId:''});
const filtered=computed(()=>visibleTasks.value.filter(t=>(!filter.value.status||t.status===filter.value.status)&&(!filter.value.priority||t.priority===filter.value.priority)&&(!filter.value.due||t.due===filter.value.due)&&(!filter.value.personId||t.personId===filter.value.personId)));
const draft=ref(null),taskPreview=ref(null),taskAi=ref(null),aiMode=ref('success'),aiBusy=ref(false);
function openTask(t=null){go('task');draft.value=t?clone(t):{id:'CHR-'+uid().slice(0,6),title:'',description:'',estimate:5,due:ds.value[4],priority:'Средний',status:'Запланирована',personId:personId.value,plan:Object.fromEntries(ds.value.slice(0,5).map(d=>[d,1]))};taskPreview.value=null;taskAi.value=null;}
const planDates=computed(()=>draft.value?[...new Set([...ds.value,...Object.keys(draft.value.plan)])].sort():[]);
watch(draft,()=>taskPreview.value=null,{deep:true});
function previewTask(){run(()=>{validateTask(draft.value);if(!isManager.value&&draft.value.personId!==personId.value)throw Error('Можно менять только свои задачи.');taskPreview.value=replaceTask(state.value,draft.value);});}
function saveTask(){run(()=>{if(!taskPreview.value)throw Error('Сначала проверьте дневной план.');validateTask(draft.value);let next=clone(taskPreview.value);next.revision++;persist(next,'Задача сохранена; загрузка пересчитана');go('tasks');});}
const facts=t=>state.value.entries.filter(e=>e.taskId===t.id).reduce((a,e)=>a+(e.end-e.start)/3600000,0);
const taskShare=computed(()=>draft.value?metrics(period(state.value,draft.value.personId,ds.value).capacity,Object.entries(draft.value.plan).filter(([d])=>ds.value.includes(d)).reduce((a,[,v])=>a+Number(v||0),0)):metrics(0,0));
function estimateAi(){run(()=>{if(!draft.value.description.trim())throw Error('Сначала опишите задачу.');aiBusy.value=true;taskAi.value=null;let mode=aiMode.value;setTimeout(()=>{
 aiBusy.value=false;
 if(mode==='timeout'){error.value='Имитация тайм-аута ИИ. Оценка не изменена; введите часы вручную.';return;}
 taskAi.value={min:4,max:6,chosen:5,explanation:'Нужны запросы, обработка ошибок и проверка. Это фиксированный учебный ответ; история задач в оценке не использовалась.'};
 },450);});}
function acceptEstimate(){run(()=>{let n=Number(taskAi.value.chosen);if(!(n>0)||(n*4)%1)throw Error('Выберите значение > 0 с шагом 0,25.');draft.value.estimate=n;taskAi.value=null;toast.value='Оценка добавлена в черновик. Согласуйте дневной план и подтвердите сохранение.';});}

const proposal=ref(null),proposalTaskId=ref('CHR-12');
const proposalCheck=computed(()=>proposal.value?checkProposal(state.value,proposal.value.task):null);
const dayTasks=computed(()=>visibleTasks.value.filter(t=>t.personId===personId.value && Number(t.plan[selectedDay.value])>0));
function startAi(){
 go('ai');
 proposalTaskId.value=dayTasks.value[0]?.id || '';
}
function makeProposal(kind='valid'){run(()=>{
 if(!isManager.value)throw Error('Рекомендации по команде доступны руководителю.');
 let original=dayTasks.value.find(t=>t.id===proposalTaskId.value);if(!original)throw Error('Выберите задачу этого дня.');
 const requestedDay=selectedDay.value,requestedRevision=state.value.revision;
 aiBusy.value=true;proposal.value=null;
 setTimeout(()=>run(()=>{aiBusy.value=false;
  if(!logged.value || route.value!=='ai' || !isManager.value || proposalTaskId.value!==original.id || selectedDay.value!==requestedDay)return;
  if(aiMode.value==='timeout')throw Error('Имитация тайм-аута ИИ. План не изменён; доступна ручная правка.');
  let task=clone(original),explanation='';
  if(kind==='invalid'){
   let source=requestedDay;
   let target=shift(source,1);let amount=Number(task.plan[source]||0);task.plan[source]=0;task.plan[target]=Number(task.plan[target]||0)+amount;explanation='Учебный вариант переноса; система проверяет каждый затронутый день.';
  }else{
   let candidate=state.value.people.find(p=>p.id!==task.personId&&checkProposal(state.value,{...task,personId:p.id}).allowed);
   if(!candidate)throw Error('Выполнимый вариант не найден. Измените план вручную.');
   task.personId=candidate.id;explanation=`Передать задачу участнику ${candidate.name}. Это фиксированный учебный поиск по доступным участникам, имитация ответа ИИ.`;
  }
  proposal.value={task,revision:requestedRevision,explanation};
 }),450);
});}
function confirmProposal(){run(()=>{let next=applyProposal(state.value,proposal.value,role.value);persist(next,'Подтверждённое изменение применено; все затронутые дни пересчитаны');proposal.value=null;});}

const timeTask=ref('CHR-12'),entry=ref({id:'',date:shift(week.value,4),start:'13:00',end:'14:00'});
const active=computed(()=>state.value.timers[personId.value]);
const elapsed=computed(()=>active.value?Math.max(0,Math.floor((tick.value-active.value.startedAt)/1000)):0);
const elapsedText=computed(()=>[Math.floor(elapsed.value/3600),Math.floor(elapsed.value/60)%60,elapsed.value%60].map(n=>String(n).padStart(2,'0')).join(':'));
const timeEntries=computed(()=>state.value.entries.filter(e=>e.personId===personId.value&&e.taskId===timeTask.value));
const currentTimeTask=computed(()=>state.value.tasks.find(t=>t.id===timeTask.value));
function beginTimer(){run(()=>{if(!visibleTasks.value.some(t=>t.id===timeTask.value))throw Error('Нет доступа к задаче.');persist(startTimer(state.value,personId.value,timeTask.value),'Таймер запущен');});}
function endTimer(){run(()=>persist(stopTimer(state.value,personId.value),'Таймер остановлен; запись сохранена'))}
function saveEntry(){run(()=>{
 let a=Date.parse(`${entry.value.date}T${entry.value.start}:00+04:00`),b=Date.parse(`${entry.value.date}T${entry.value.end}:00+04:00`);
 if(!Number.isFinite(a)||!Number.isFinite(b)||a>=b)throw Error('Начало записи должно быть раньше конца.');
 let next=clone(state.value),value={id:entry.value.id||uid(),personId:personId.value,taskId:timeTask.value,start:a,end:b};
 if(entry.value.id&&!next.entries.some(e=>e.id===entry.value.id&&e.personId===personId.value))throw Error('Можно менять только свои записи.');
 next.entries=next.entries.filter(e=>e.id!==value.id);next.entries.push(value);persist(next,'Запись сохранена; факт обновлён, план прежний');entry.value.id='';
 });}
const localDate=n=>new Date(n).toLocaleDateString('en-CA',{timeZone:'Europe/Samara'});
const localTime=n=>new Date(n).toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',timeZone:'Europe/Samara'});
function editEntry(e){entry.value={id:e.id,date:localDate(e.start),start:localTime(e.start),end:localTime(e.end)};}
function deleteEntry(e){run(()=>{if(e.personId!==personId.value)throw Error('Можно удалять только свои записи.');let next=clone(state.value);next.entries=next.entries.filter(x=>x.id!==e.id);persist(next,'Запись удалена; план не изменён');});}
const invite=ref({email:'',role:'employee'});
function addInvite(){run(()=>{if(!isAdmin.value)throw Error('Недостаточно прав.');if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(invite.value.email))throw Error('Укажите корректный email.');let next=clone(state.value);next.invitations.push({...invite.value,id:uid(),status:'Ожидает принятия'});persist(next,'Демонстрационное приглашение создано. Письмо не отправлялось.');invite.value.email='';});}
function changeRole(id,value){run(()=>{if(!isAdmin.value)throw Error('Недостаточно прав.');let next=clone(state.value);next.people.find(p=>p.id===id).role=value;persist(next,'Роль изменена в учебных данных');});}
const roleLabel=r=>({employee:'Сотрудник',manager:'Руководитель',admin:'Администратор'}[r]);
</script>

<template>
 <div class="demo">Учебный прототип · данные хранятся в браузере · ИИ имитируется · настоящей авторизации и отправки писем нет</div>
 <header class="top"><div class="actions"><button v-if="logged" class="menu" aria-label="Открыть меню" @click="menu=!menu">☰</button><div class="brand">chronos<em>.</em></div></div><div class="identity" v-if="logged"><span>Владимир · {{roleLabel(role)}}</span><button @click="logged=false;error=''">Выйти</button></div><small v-else>План по реальным часам</small></header>
 <section v-if="!logged" class="panel login"><small>Демонстрационная рабочая область</small><h1>Добро пожаловать</h1><p class="muted">Посмотрите, как личный график меняет план и помогает заранее увидеть перегрузку.</p><form @submit.prevent="signIn"><label>Email<input v-model="login.email" type="email" autocomplete="username"></label><label>Пароль<input v-model="login.password" type="password" autocomplete="current-password"></label><label>Демонстрационная роль<select v-model="login.role"><option value="employee">Сотрудник</option><option value="manager">Руководитель</option><option value="admin">Администратор</option></select></label><p class="muted">Учебные данные: vladimir@chronos.test / chronos</p><div v-if="error" class="notice error" role="alert">{{error}}</div><button class="primary">Войти в демо</button></form></section>
 <div v-else class="shell" :class="{open:menu}"><nav aria-label="Основная навигация"><button v-for="[key,label] in navigation" :key="key" :class="{active:route===key||(route==='task'&&key==='tasks')}" @click="go(key)">{{label}}</button><div class="section-gap"><small>Проверка ошибок</small><label class="checkbox section-gap"><input type="checkbox" v-model="networkError">Сбой сохранения</label><button class="section-gap" @click="reset">Сбросить демо</button></div></nav>
 <main><div v-if="toast" class="toast" role="status">{{toast}} <button class="link" @click="toast=''" aria-label="Скрыть сообщение">Закрыть</button></div><div class="heading"><div><h1>{{heading}}</h1><small v-if="!isAdmin">Неделя {{dateLabel(ds[0])}} — {{dateLabel(ds[6])}} · личный график</small></div><div class="actions" v-if="!isAdmin"><button @click="moveWeek(-1)" aria-label="Предыдущая неделя">←</button><button @click="moveWeek(1)" aria-label="Следующая неделя">→</button><button v-if="['week','tasks'].includes(route)" class="primary" @click="openTask()">Новая задача</button></div></div>
 <div v-if="error" class="notice error" role="alert" tabindex="-1">{{error}}</div>

 <template v-if="route==='week'">
  <div class="stats"><div class="stat" v-for="[label,n] in [['Доступно',summary.capacity],['План',summary.plan],['Свободно за неделю',summary.free],['Дефицит недели',summary.deficit]]"><small>{{label}}</small><strong>{{format(n)}} ч</strong></div></div>
  <div class="toolbar"><span class="pill" :class="summary.tone">{{percent(summary)}} · {{status(summary)}}</span><button @click="go('schedule')">Изменить доступность</button></div>
  <div class="panel"><h2>Загрузка по дням</h2><p class="muted">Дневной дефицит показывается отдельно: {{format(summary.dailyDeficit)}} ч. Свободные часы другого дня его не отменяют.</p><table class="responsive-table"><thead><tr><th>День</th><th>Доступно</th><th>План</th><th>Дефицит</th><th>Загрузка</th></tr></thead><tbody><tr v-for="d in ds" :key="d" class="clickable" @click="selectedDay=d"><td data-label="День"><button class="link" @click.stop="selectedDay=d">{{dow(d)}} {{dateLabel(d)}}</button></td><td data-label="Доступно">{{format(day(state,personId,d).capacity)}} ч</td><td data-label="План">{{format(day(state,personId,d).plan)}} ч</td><td data-label="Дефицит">{{format(day(state,personId,d).deficit)}} ч</td><td data-label="Загрузка"><span class="pill" :class="day(state,personId,d).tone">{{percent(day(state,personId,d))}} · {{status(day(state,personId,d))}}</span></td></tr></tbody></table>
  <div class="day-detail"><h3>{{dateLabel(selectedDay)}} · задачи дня</h3><div v-for="t in visibleTasks.filter(t=>t.personId===personId&&Number(t.plan[selectedDay])>0)" :key="t.id" class="toolbar"><button class="link" @click="openTask(t)">{{t.id}} · {{t.title}}</button><span>{{format(t.plan[selectedDay])}} ч</span></div><p v-if="!visibleTasks.some(t=>t.personId===personId&&Number(t.plan[selectedDay])>0)" class="muted">Плановых часов на эту дату нет.</p><button v-if="isManager" class="primary" @click="startAi">ИИ: проверить варианты</button><button v-else @click="go('tasks')">Скорректировать задачи вручную</button></div></div>
  <div class="legend"><span class="pill green">Менее 50%</span><span class="pill yellow">50–100%</span><span class="pill red">Более 100% или план при 0 ч</span><span class="pill none">0 ч и нет плана</span></div>
 </template>

 <template v-if="route==='schedule'">
  <div class="panel"><h2>Недельный шаблон</h2><p class="muted">Отдельные интервалы через «;». Например: 09:00–11:00; 13:00–15:00. Пустое поле — нерабочий день.</p><div class="stack"><label v-for="(name,i) in ['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье']" :key="i">{{name}}<input v-model="schedule[i]" :aria-label="name" placeholder="Нет рабочих часов"></label></div><div class="actions section-gap"><button @click="previewSchedule">Проверить график</button><button :disabled="!schedulePreview" class="primary" @click="saveSchedule">Подтвердить график</button><button @click="loadSchedule">Отменить</button></div><div v-if="schedulePreview" class="notice">Неделя: {{format(summary.capacity)}} → {{format(period(schedulePreview,personId,ds).capacity)}} ч; дефицит {{format(summary.deficit)}} → {{format(period(schedulePreview,personId,ds).deficit)}} ч. Изменится повторяющийся шаблон.</div></div>
  <div class="panel"><h2>Изменение только на дату</h2><div class="grid"><label>Дата<input type="date" v-model="change.date"></label><label>Тип<select v-model="change.kind"><option value="extra">Разовые рабочие часы</option><option value="absence">Отсутствие</option></select></label><label v-if="change.kind==='absence'" class="checkbox wide"><input type="checkbox" v-model="change.fullDay">Весь день</label><label v-if="!(change.kind==='absence'&&change.fullDay)">Начало<input type="time" step="900" v-model="change.start"></label><label v-if="!(change.kind==='absence'&&change.fullDay)">Конец<input type="time" step="900" v-model="change.end"></label></div><div class="actions section-gap"><button @click="previewChange">Предпросмотр</button><button class="primary" :disabled="!changePreview" @click="saveChange">Подтвердить изменение</button><button @click="changePreview=null;change.id=''">Отменить</button></div><div v-if="changePreview" class="notice">{{dateLabel(change.date)}}: доступно {{format(available(state,personId,change.date))}} → {{format(available(changePreview,personId,change.date))}} ч. Неделя {{format(summary.capacity)}} → {{format(period(changePreview,personId,ds).capacity)}} ч; дефицит {{format(summary.deficit)}} → {{format(period(changePreview,personId,ds).deficit)}} ч. Следующая неделя не изменяется.</div></div>
  <div class="panel"><h2>Разовые изменения</h2><p v-if="!ownChanges.length" class="muted">Пока нет. Добавьте 3 часа на среду выбранной недели.</p><div class="entry" v-for="c in ownChanges" :key="c.id"><div class="toolbar"><span>{{dateLabel(c.date)}} · {{c.kind==='extra'?'Дополнительные часы':'Отсутствие'}} · {{c.fullDay&&c.kind==='absence'?'весь день':clock(c.start)+'–'+clock(c.end)}}</span><div class="actions"><button @click="editChange(c)">Изменить</button><button class="danger" @click="deleteChange(c)">Удалить</button></div></div></div></div>
 </template>

 <template v-if="route==='tasks'">
  <div class="panel"><div class="filters"><label>Статус<select v-model="filter.status"><option value="">Все</option><option v-for="v in ['Запланирована','В работе','Завершена']">{{v}}</option></select></label><label>Приоритет<select v-model="filter.priority"><option value="">Все</option><option v-for="v in ['Высокий','Средний','Низкий']">{{v}}</option></select></label><label>Срок<input type="date" v-model="filter.due"></label><label>Исполнитель<select v-model="filter.personId"><option value="">Все доступные</option><option v-for="p in state.people.filter(p=>isManager||p.id===personId)" :value="p.id">{{p.name}}</option></select></label></div><button class="link section-gap" @click="filter={status:'',priority:'',due:'',personId:''}">Сбросить фильтры</button></div>
  <div class="panel"><table class="responsive-table"><thead><tr><th>Задача</th><th>Исполнитель</th><th>Срок</th><th>Оценка / факт</th><th>Статус</th></tr></thead><tbody><tr v-for="t in filtered" :key="t.id"><td data-label="Задача" class="full"><button class="link" @click="openTask(t)">{{t.id}} · {{t.title}}</button></td><td data-label="Исполнитель">{{who(t.personId)}}</td><td data-label="Срок">{{dateLabel(t.due)}}</td><td data-label="Оценка / факт">{{format(t.estimate)}} / {{format(facts(t))}} ч</td><td data-label="Статус">{{t.status}}</td></tr></tbody></table><p v-if="!filtered.length">Задач по этим фильтрам нет.</p></div>
 </template>

 <template v-if="route==='task'&&draft">
  <div class="panel"><div class="grid"><label class="wide">Название<input v-model="draft.title"></label><label class="wide">Описание<textarea v-model="draft.description"></textarea></label><label>Оценка, часы<input type="number" min=".25" step=".25" v-model.number="draft.estimate"></label><label>Срок<input type="date" v-model="draft.due"></label><label>Исполнитель<select v-model="draft.personId" :disabled="!isManager"><option v-for="p in state.people" :value="p.id">{{p.name}}</option></select></label><label>Приоритет<select v-model="draft.priority"><option v-for="v in ['Высокий','Средний','Низкий']">{{v}}</option></select></label><label>Статус<select v-model="draft.status"><option v-for="v in ['Запланирована','В работе','Завершена']">{{v}}</option></select></label></div></div>
  <div class="panel"><div class="toolbar"><h2>Оценка с ИИ</h2><span class="pill none">Имитация</span></div><div class="actions"><label>Состояние ответа<select v-model="aiMode"><option value="success">Успех</option><option value="timeout">Тайм-аут</option></select></label><button @click="estimateAi" :disabled="aiBusy">{{aiBusy?'Ожидаем ответ…':'Получить диапазон'}}</button></div><div v-if="taskAi" class="notice"><h3>{{taskAi.min}}–{{taskAi.max}} часов</h3><p>{{taskAi.explanation}}</p><p>ИИ даёт ориентир; выбранную оценку можно исправить.</p><label>Выбранные часы<input type="number" min=".25" step=".25" v-model.number="taskAi.chosen"></label><div class="actions section-gap"><button class="primary" @click="acceptEstimate">В черновик задачи</button><button @click="taskAi=null">Отменить</button></div></div></div>
  <div class="panel"><h2>Дневной план</h2><p class="muted">Сумма: {{format(Object.values(draft.plan).reduce((a,v)=>a+Number(v||0),0))}} ч из {{format(draft.estimate)}} ч. Даты не позже срока.</p><div class="dayplan"><label v-for="d in planDates" :key="d">{{dow(d)}} {{dateLabel(d)}}<input type="number" min="0" step=".25" v-model.number="draft.plan[d]"></label></div><p><span class="pill" :class="taskShare.tone">Доля задачи в выбранной неделе: {{percent(taskShare)}}</span></p><p class="muted">Оценка {{format(draft.estimate)}} ч; факт {{format(facts(draft))}} ч; отклонение {{format(facts(draft)-draft.estimate)}} ч ({{format((facts(draft)-draft.estimate)/draft.estimate*100)}}%). Факт не меняет план.</p><div class="actions"><button @click="previewTask">Проверить план</button><button class="primary" :disabled="!taskPreview" @click="saveTask">Подтвердить сохранение</button><button @click="go('tasks')">Отменить</button><button @click="timeTask=draft.id;go('time')" :disabled="!state.tasks.some(t=>t.id===draft.id)">Перейти к таймеру</button></div>
  <div v-if="taskPreview" class="section-gap preview"><h3>Часы до и после</h3><div v-for="pid in [...new Set([state.tasks.find(t=>t.id===draft.id)?.personId,draft.personId].filter(Boolean))]" :key="pid"><p><strong>{{who(pid)}}</strong> · неделя {{format(period(state,pid,ds).plan)}} → {{format(period(taskPreview,pid,ds).plan)}} ч; дефицит {{format(period(state,pid,ds).deficit)}} → {{format(period(taskPreview,pid,ds).deficit)}} ч</p><p v-for="d in ds.filter(d=>Number(draft.plan[d])>0||day(state,pid,d).plan!==day(taskPreview,pid,d).plan)" :key="d"><span class="pill" :class="day(taskPreview,pid,d).tone">{{dateLabel(d)}}: план {{format(day(state,pid,d).plan)}} → {{format(day(taskPreview,pid,d).plan)}} ч; доступно {{format(day(taskPreview,pid,d).capacity)}} ч; дефицит {{format(day(taskPreview,pid,d).deficit)}} ч</span></p></div><div class="notice">Ручной план с перегрузкой допускается с этим предупреждением. Изменения применятся только по кнопке подтверждения.</div></div></div>
 </template>

 <template v-if="route==='team'&&isManager">
  <div class="panel"><h2>Каждый человек — свой график</h2><table class="responsive-table"><thead><tr><th>Участник</th><th>Доступно</th><th>План</th><th>Дефицит недели</th><th>Загрузка</th></tr></thead><tbody><tr v-for="p in state.people" :key="p.id"><td data-label="Участник"><button class="link" @click="personId=p.id;selectedDay=ds[2]">{{p.name}}</button></td><td data-label="Доступно">{{format(period(state,p.id,ds).capacity)}} ч</td><td data-label="План">{{format(period(state,p.id,ds).plan)}} ч</td><td data-label="Дефицит">{{format(period(state,p.id,ds).deficit)}} ч</td><td data-label="Загрузка"><span class="pill" :class="period(state,p.id,ds).tone">{{percent(period(state,p.id,ds))}}</span></td></tr></tbody></table></div>
  <div class="panel"><h2>{{who(personId)}} · дни с перегрузкой</h2><p v-if="!ds.some(d=>day(state,personId,d).deficit>0)">Перегруженных дней нет.</p><div class="entry" v-for="d in ds.filter(d=>day(state,personId,d).deficit>0)" :key="d"><div class="toolbar"><span>{{dateLabel(d)}} · {{format(day(state,personId,d).capacity)}} ч доступно / {{format(day(state,personId,d).plan)}} ч план · дефицит {{format(day(state,personId,d).deficit)}} ч</span><button @click="selectedDay=d;startAi()">Проверить варианты</button></div></div></div>
 </template>

 <template v-if="route==='ai'&&isManager">
  <div class="panel"><h2>{{who(personId)}} · {{dateLabel(selectedDay)}}</h2><p class="muted">Учебный ответ ИИ — предложение. Система проверяет все дни и обоих участников до подтверждения.</p><div class="grid"><label>Задача<select v-model="proposalTaskId" @change="proposal=null"><option v-for="t in dayTasks" :value="t.id">{{t.id}} · {{t.title}}</option></select></label><label>Состояние сервиса<select v-model="aiMode"><option value="success">Успех</option><option value="timeout">Тайм-аут</option></select></label></div><div class="actions section-gap"><button class="primary" :disabled="aiBusy||!dayTasks.length" @click="makeProposal('valid')">{{aiBusy?'Ожидаем…':'Предложить исполнителя'}}</button><button :disabled="aiBusy||!dayTasks.length" @click="makeProposal('invalid')">Проверить пример переноса</button><button :disabled="!dayTasks.length" @click="openTask(dayTasks.find(t=>t.id===proposalTaskId))">Изменить вручную</button></div></div>
  <div v-if="proposal" class="panel"><h2>Предложенный вариант</h2><p>{{proposal.explanation}}</p><div class="notice" :class="{error:!proposalCheck.allowed}">{{proposalCheck.reason}}</div><div class="entry" v-for="r in proposalCheck.rows?.filter(r=>r.before.plan!==r.after.plan)" :key="r.personId+r.date"><strong>{{who(r.personId)}} · {{dateLabel(r.date)}}</strong><p>Доступно {{format(r.after.capacity)}} ч · план {{format(r.before.plan)}} → {{format(r.after.plan)}} ч · дефицит {{format(r.before.deficit)}} → {{format(r.after.deficit)}} ч</p><span class="pill" :class="r.after.tone">{{percent(r.after)}} · {{status(r.after)}}</span></div><div class="actions section-gap"><button class="primary" :disabled="!proposalCheck.allowed" @click="confirmProposal">Подтвердить изменение</button><button @click="proposal=null">Отменить</button></div></div>
 </template>

 <template v-if="route==='time'">
  <div class="panel"><label>Задача<select v-model="timeTask"><option v-for="t in visibleTasks" :value="t.id">{{t.id}} · {{t.title}}</option></select></label><div class="toolbar section-gap"><div><div class="timer">{{elapsedText}}</div><small>{{active?'Активный таймер: '+active.taskId:'Таймер остановлен'}}</small></div><button v-if="active" class="primary" @click="endTimer">Остановить и сохранить</button><button v-else class="primary" @click="beginTimer">Запустить таймер</button></div><p v-if="currentTimeTask">Оценка {{format(currentTimeTask.estimate)}} ч · факт {{format(facts(currentTimeTask))}} ч · отклонение {{format(facts(currentTimeTask)-currentTimeTask.estimate)}} ч. <span v-if="active">Активный таймер ещё не включён в факт.</span></p></div>
  <div class="panel"><h2>{{entry.id?'Изменить запись':'Ручная запись времени'}}</h2><p class="muted">Часовой пояс Europe/Samara (UTC+4).</p><div class="grid"><label>Дата<input type="date" v-model="entry.date"></label><label>Начало<input type="time" v-model="entry.start"></label><label>Конец<input type="time" v-model="entry.end"></label></div><div class="actions section-gap"><button class="primary" @click="saveEntry">Сохранить запись</button><button v-if="entry.id" @click="entry.id=''">Отменить правку</button></div></div>
  <div class="panel"><h2>Мои записи по задаче</h2><p v-if="!timeEntries.length">Сохранённых записей пока нет.</p><div v-for="e in timeEntries" :key="e.id" class="entry"><div class="toolbar"><span>{{dateLabel(localDate(e.start))}} · {{localTime(e.start)}}–{{localTime(e.end)}} · {{format((e.end-e.start)/3600000)}} ч</span><div class="actions"><button @click="editEntry(e)">Изменить</button><button class="danger" @click="deleteEntry(e)">Удалить</button></div></div></div></div>
 </template>

 <template v-if="route==='members'&&isAdmin">
  <div class="panel"><h2>Роли участников</h2><p class="muted">Администратор управляет доступом. Рабочие задачи и графики на этом экране недоступны.</p><div class="entry" v-for="p in state.people" :key="p.id"><div class="grid"><strong>{{p.name}}</strong><label>Роль<select :value="p.role" @change="changeRole(p.id,$event.target.value)"><option value="employee">Сотрудник</option><option value="manager">Руководитель</option><option value="admin">Администратор</option></select></label></div></div></div>
  <div class="panel"><h2>Демонстрационное приглашение</h2><form @submit.prevent="addInvite"><div class="grid"><label>Email<input type="email" v-model="invite.email" required></label><label>Роль<select v-model="invite.role"><option value="employee">Сотрудник</option><option value="manager">Руководитель</option><option value="admin">Администратор</option></select></label></div><button class="primary section-gap">Создать приглашение</button></form><div class="entry section-gap" v-for="i in state.invitations" :key="i.id">{{i.email}} · {{roleLabel(i.role)}} · {{i.status}}</div></div>
 </template>
 <footer class="footer">Chronos · ЛР2 · Vue 3 · проектируемый сервер Laravel + PostgreSQL</footer>
 </main></div>
</template>
