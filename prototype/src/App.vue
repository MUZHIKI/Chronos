<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import CapacitySummary from './CapacitySummary.vue';
import DayLoadTable from './DayLoadTable.vue';
import PlanComparison from './PlanComparison.vue';
import {
  applyProposal, checkProposal, clock, clone, compareTaskPlan, dates, day, dayAvailability, metrics, minute,
  period, rangeLoad, replaceSchedule, replaceTask, savedDemoWeek, seed, shift, startTimer, stopTimer,
  demoAccount, demoPassword, uid, validDate, validateChange, validateTask, weekday, weekOf, withDemoAccounts,
} from './domain.mjs';
import { dateLabel, format, hours, loadLabel, localDate, localTime, priorities, roles, shortWeekdays, statuses, weekdays } from './presentation.mjs';

const DATA_KEY = 'chronos.lab2.v1';
const ATTEMPTS_KEY = 'chronos.lab2.login';
const primaryDemoMember = 'v';

function decodeSaved(raw) {
  const value = JSON.parse(raw);
  if (value.schema !== 1 || !['people', 'tasks', 'entries', 'changes', 'invitations'].every(key => Array.isArray(value[key]))
      || !value.people.some(person => person.id === primaryDemoMember) || !value.timers) {
    throw new Error('Не удалось прочитать данные Chronos.');
  }
  return withDemoAccounts(value);
}

let stored = null;
let initial = seed();
let loadMessage = '';
try {
  stored = localStorage.getItem(DATA_KEY);
  if (stored) initial = decodeSaved(stored);
} catch {
  loadMessage = 'Не удалось прочитать локальные данные. Открыт учебный пример.';
}

const state = ref(initial);
const route = ref('week');
const sessionId = ref('');
const actorId = computed(() => sessionId.value || primaryDemoMember);
const role = computed(() => sessionId.value ? actor.value?.role || '' : '');
const menu = ref(false);
const networkError = ref(false);
const simulateTimeout = ref(false);
const feedback = ref(null);
const notice = ref(loadMessage);
const week = ref(savedDemoWeek(initial));
const days = computed(() => dates(week.value));
const isManager = computed(() => role.value === 'manager');
const isAdmin = computed(() => role.value === 'admin');
const actor = computed(() => state.value.people.find(person => person.id === actorId.value));
const workingPeople = computed(() => state.value.people.filter(person => person.role !== 'admin'));
const who = id => state.value.people.find(person => person.id === id)?.name || 'Участник';
const summary = computed(() => period(state.value, actorId.value, days.value));
const weekLabel = computed(() => dateLabel(days.value[0]) + ' — ' + dateLabel(days.value[6]));
const navigation = computed(() => {
  if (isAdmin.value) return [['members', 'Участники']];
  const items = [['week', 'План недели'], ['schedule', 'Мой график'], ['tasks', 'Задачи'], ['time', 'Учёт времени']];
  if (isManager.value) items.push(['team', 'Команда']);
  return items;
});
const navRoute = computed(() => ({
  'schedule-template': 'schedule', task: 'tasks', estimate: 'tasks', correction: 'team',
})[route.value] || route.value);
const heading = computed(() => ({
  week: 'Мой план недели', schedule: 'Мой график', 'schedule-template': 'Недельный шаблон', tasks: 'Задачи',
  task: taskDraft.value ? 'Задача ' + taskDraft.value.id.toUpperCase() : 'Новая задача',
  estimate: 'Оценка трудоёмкости с ИИ', team: 'Загрузка команды',
  correction: 'Корректировка плана', time: 'Учёт времени', members: 'Участники и роли',
})[route.value]);

let requestTimer;
const aiPending = ref(false);
function cancelRequest() {
  clearTimeout(requestTimer);
  aiPending.value = false;
}
function go(screen) {
  cancelRequest();
  feedback.value = null;
  route.value = screen;
  menu.value = false;
}
function run(action, place = 'page') {
  feedback.value = null;
  notice.value = '';
  try { action(); } catch (error) { feedback.value = { place, text: error.message }; }
}
watch(feedback, async error => {
  if (error) {
    await nextTick();
    document.querySelector('[role="alert"]')?.focus();
  }
});
function commit(next, message) {
  if (networkError.value) throw new Error('Имитация сбоя сохранения. Изменения не записаны. Повторите попытку.');
  let latest;
  try {
    latest = localStorage.getItem(DATA_KEY);
  } catch {
    throw new Error('Браузер не дал доступ к локальному хранилищу.');
  }
  if (latest !== stored) {
    state.value = latest ? decodeSaved(latest) : seed(week.value);
    stored = latest;
    schedulePreview.value = changePreview.value = taskPreview.value = proposal.value = null;
    throw new Error('Данные обновились в другом окне. Проверьте изменения снова.');
  }
  next.revision = state.value.revision + 1;
  const raw = JSON.stringify(next);
  try { localStorage.setItem(DATA_KEY, raw); } catch { throw new Error('Не удалось сохранить данные в браузере.'); }
  stored = raw;
  state.value = next;
  notice.value = message;
}
function prepared(next) {
  return { next, revision: state.value.revision };
}
function confirmPreview(preview, message) {
  if (!preview || preview.revision !== state.value.revision) throw new Error('Сначала заново проверьте расчёт.');
  commit(preview.next, message);
}
function askDemoAI(answer, errorText, place) {
  const timeout = simulateTimeout.value;
  cancelRequest();
  aiPending.value = true;
  requestTimer = setTimeout(() => {
    aiPending.value = false;
    run(() => {
      if (timeout) throw new Error(errorText);
      answer();
    }, place);
  }, 500);
}

const credentials = ref({ email: 'vladimir@chronos.test', password: demoPassword });
const loginAddress = computed(() => credentials.value.email.trim().toLowerCase());
const emptyAttempts = { count: 0, until: 0 };

function readAttempts() {
  try {
    const saved = JSON.parse(localStorage.getItem(ATTEMPTS_KEY));
    if (Number.isInteger(saved?.count) && Number.isFinite(saved?.until)) return { 'vladimir@chronos.test': saved };
    if (saved && typeof saved === 'object' && !Array.isArray(saved)) return saved;
  } catch { /* The demo can still track attempts for this page. */ }
  return {};
}
const attempts = ref(readAttempts());
const accountAttempts = computed(() => {
  const saved = attempts.value[loginAddress.value];
  return Number.isInteger(saved?.count) && Number.isFinite(saved?.until) ? saved : emptyAttempts;
});
const now = ref(Date.now());
const clockTimer = setInterval(() => { now.value = Date.now(); }, 1000);
onUnmounted(() => {
  clearInterval(clockTimer);
  cancelRequest();
});
const lockMinutes = computed(() => Math.max(0, Math.ceil((accountAttempts.value.until - now.value) / 60000)));
function saveAttempts(email, value) {
  attempts.value = { ...attempts.value, [email]: value };
  try { localStorage.setItem(ATTEMPTS_KEY, JSON.stringify(attempts.value)); } catch { /* Keep attempts for this page. */ }
}
function signIn() {
  run(() => {
    const email = loginAddress.value;
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !credentials.value.password) {
      throw new Error('Укажите email и пароль.');
    }
    const previous = accountAttempts.value;
    if (previous.until > Date.now()) throw new Error('Вход этой учётной записи временно заблокирован.');
    const account = demoAccount(state.value, email, credentials.value.password);
    if (!account) {
      const count = (previous.until ? 0 : previous.count) + 1;
      saveAttempts(email, { count, until: count >= 5 ? Date.now() + 15 * 60000 : 0 });
      throw new Error(count >= 5 ? 'Пять ошибок. Вход заблокирован на 15 минут.' : 'Неверный email или пароль.');
    }
    saveAttempts(email, emptyAttempts);
    sessionId.value = account.id;
    filters.value = blankFilters();
    timeTask.value = '';
    if (isManager.value) {
      const overloaded = workingPeople.value.find(person => period(state.value, person.id, days.value).dailyDeficit > 0);
      selectMember(overloaded?.id || account.id);
    }
    go(isAdmin.value ? 'members' : 'week');
  }, 'login');
}
function signOut() {
  sessionId.value = '';
  editingPerson.value = '';
  taskDraft.value = taskPreview.value = estimate.value = proposal.value = null;
  dayDetail.value = '';
  notice.value = '';
  go('week');
}

const dayDetail = ref('');
const weekRows = computed(() => makeDayRows(actorId.value));
const detailTasks = computed(() => tasksFor(actorId.value, dayDetail.value));
const selectedDayRow = computed(() => weekRows.value.find(row => row.date === dayDetail.value));
function makeDayRows(personId) {
  return days.value.map((date, index) => ({
    date, short: shortWeekdays[index], label: dateLabel(date), load: day(state.value, personId, date),
  }));
}
function tasksFor(personId, date) {
  return state.value.tasks.filter(task => task.personId === personId && Number(task.plan[date]) > 0);
}
function moveWeek(increment) {
  week.value = shift(week.value, increment * 7);
  dayDetail.value = '';
  teamDay.value = week.value;
  clearDateChange();
  entryDraft.value = blankEntry();
  taskPreview.value = null;
  feedback.value = null;
}
function showDay(date) {
  dayDetail.value = date;
  nextTick(() => document.querySelector('#day-detail')?.scrollIntoView({ block: 'nearest' }));
}

const scheduleDraft = ref([]);
const editingDay = ref(-1);
const schedulePreview = ref(null);
const scheduleRows = computed(() => days.value.map((date, index) => ({
  date, weekday: weekdays[index], short: shortWeekdays[index],
  ...dayAvailability(state.value, actorId.value, date),
})));
const selectedScheduleDate = ref('');
const changePreview = ref(null);
const changeDraft = ref(null);
const selectedScheduleRow = computed(() => scheduleRows.value.find(row => row.date === selectedScheduleDate.value));
const changesForDate = computed(() => state.value.changes.filter(change =>
  change.personId === actorId.value && change.date === selectedScheduleDate.value,
));
const changeTasks = computed(() => state.value.tasks.filter(task => task.personId === actorId.value));
const scheduleTotals = computed(() => {
  if (!schedulePreview.value) return [];
  const before = summary.value;
  const after = period(schedulePreview.value.next, actorId.value, days.value);
  return [{ label: 'Неделя', before, after }];
});
const changeMetrics = computed(() => {
  if (!changePreview.value) return null;
  const date = selectedScheduleDate.value;
  const datesInWeek = dates(weekOf(date));
  return [
    { label: dateLabel(date), before: day(state.value, actorId.value, date), after: day(changePreview.value.next, actorId.value, date) },
    { label: 'Неделя выбранной даты', before: period(state.value, actorId.value, datesInWeek), after: period(changePreview.value.next, actorId.value, datesInWeek) },
  ];
});
function readSchedule() {
  scheduleDraft.value = actor.value.schedule.map(ranges => ranges.map(([start, end]) => ({
    start: clock(start), end: clock(end),
  })));
  schedulePreview.value = null;
  editingDay.value = -1;
}
function openScheduleTemplate() {
  clearDateChange();
  readSchedule();
  go('schedule-template');
}
function editTemplateDay(index) {
  editingDay.value = index;
  feedback.value = null;
  nextTick(() => document.getElementById('template-day-title')?.focus());
}
function blankChange() {
  return { id: '', kind: 'extra', taskId: '', fullDay: false, start: '', end: '' };
}
function clearDateChange() {
  selectedScheduleDate.value = '';
  changeDraft.value = null;
  changePreview.value = null;
}
function openSchedule() {
  clearDateChange();
  go('schedule');
}
function openDateChange(date) {
  if (route.value !== 'schedule') openSchedule();
  if (date !== selectedScheduleDate.value) {
    selectedScheduleDate.value = date;
    changeDraft.value = changesForDate.value.length ? null : blankChange();
    changePreview.value = null;
    feedback.value = null;
    notice.value = '';
  }
  nextTick(() => document.getElementById('change-title')?.focus());
}
function closeDateChange() {
  const date = selectedScheduleDate.value;
  clearDateChange();
  feedback.value = null;
  nextTick(() => document.getElementById('schedule-edit-' + date)?.focus());
}
function addInterval(index) {
  scheduleDraft.value[index].push({ start: '', end: '' });
}
function draftHours(intervals) {
  return intervals.reduce((total, interval) => total + Math.max(0, minute(interval.end) - minute(interval.start) || 0) / 60, 0);
}
watch(scheduleDraft, () => { schedulePreview.value = null; }, { deep: true });
watch(changeDraft, () => { changePreview.value = null; }, { deep: true });
function previewSchedule() {
  run(() => {
    const intervals = scheduleDraft.value.map(ranges => ranges.map(row => [minute(row.start), minute(row.end)]));
    schedulePreview.value = prepared(replaceSchedule(state.value, actorId.value, intervals));
  }, 'schedule');
}
function saveSchedule() {
  run(() => {
    confirmPreview(schedulePreview.value, 'Недельный шаблон сохранён.');
    openSchedule();
  }, 'schedule');
}
function previewChange() {
  run(() => {
    const form = changeDraft.value;
    const change = {
      ...form, date: selectedScheduleDate.value, id: form.id || uid(), personId: actorId.value,
      taskId: form.taskId || null, fullDay: form.kind === 'absence' && form.fullDay,
      start: minute(form.start), end: minute(form.end),
    };
    if (change.fullDay) {
      change.start = 0;
      change.end = 1440;
    }
    validateChange(state.value, change);
    const next = clone(state.value);
    next.changes = next.changes.filter(item => item.id !== change.id);
    next.changes.push(change);
    changePreview.value = prepared(next);
  }, 'change');
}
function saveChange() {
  run(() => {
    confirmPreview(changePreview.value, 'Изменение на дату сохранено. Загрузка пересчитана.');
    closeDateChange();
  }, 'change');
}
function cancelChange() {
  if (!changesForDate.value.length) {
    closeDateChange();
    return;
  }
  changeDraft.value = null;
  changePreview.value = null;
  feedback.value = null;
  nextTick(() => document.getElementById('change-title')?.focus());
}
function editChange(change) {
  changeDraft.value = change ? {
    id: change.id, kind: change.kind, taskId: change.taskId || '', fullDay: change.fullDay,
    start: clock(change.start ?? 0), end: clock(change.end ?? 1440),
  } : blankChange();
  changePreview.value = null;
  feedback.value = null;
  nextTick(() => document.getElementById('change-form-title')?.focus());
}
function changeInterval(change) {
  return change.kind === 'absence' && change.fullDay ? 'Весь день' : clock(change.start) + '–' + clock(change.end);
}
function deleteChange(id) {
  run(() => {
    const next = clone(state.value);
    next.changes = next.changes.filter(item => item.personId !== actorId.value || item.id !== id);
    commit(next, 'Изменение на дату удалено. Загрузка пересчитана.');
    changePreview.value = null;
    if (!changesForDate.value.length || changeDraft.value?.id === id) {
      changeDraft.value = null;
      nextTick(() => document.getElementById('change-title')?.focus());
    }
  }, 'change');
}

const visibleTasks = computed(() => isAdmin.value ? [] : state.value.tasks.filter(task => isManager.value || task.personId === actorId.value));
const blankFilters = () => ({ status: '', priority: '', due: '', personId: '' });
const filters = ref(blankFilters());
const filteredTasks = computed(() => visibleTasks.value.filter(task =>
  (!filters.value.status || task.status === filters.value.status)
  && (!filters.value.priority || task.priority === filters.value.priority)
  && (!filters.value.due || task.due === filters.value.due)
  && (!filters.value.personId || task.personId === filters.value.personId),
));
const taskDraft = ref(null);
const taskReturn = ref('tasks');
const newPlanDate = ref('');
const creatingTask = ref(false);
const taskPreview = ref(null);
const estimate = ref(null);
const existingTask = computed(() => state.value.tasks.find(task => task.id === taskDraft.value?.id));
const taskDays = computed(() => {
  const weekDates = days.value.slice(0, 5);
  const otherDays = Object.keys(taskDraft.value?.plan || {}).filter(date => !weekDates.includes(date));
  return [...weekDates, ...otherDays].sort();
});
const plannedHours = computed(() => Object.values(taskDraft.value?.plan || {}).reduce((sum, hours) => sum + (Number(hours) || 0), 0));
const liveTaskPlan = computed(() => {
  if (!taskDraft.value || !state.value.people.some(item => item.id === taskDraft.value.personId)) return null;
  const task = taskDraft.value;
  const next = replaceTask(state.value, task);
  const total = period(next, task.personId, days.value);
  const taskWeekHours = days.value.reduce((sum, date) => sum + (Number(task.plan[date]) || 0), 0);
  const overloads = days.value.filter(date => Number(task.plan[date]) > 0)
    .map(date => ({ date, load: day(next, task.personId, date) }))
    .filter(row => row.load.deficit > 0).sort((a, b) => b.load.deficit - a.load.deficit);
  const toDeadline = validDate(task.due) && task.due >= week.value ? rangeLoad(next, task.personId, week.value, task.due) : null;
  return { total, share: metrics(total.capacity, taskWeekHours), toDeadline, overloads };
});
const comparison = computed(() => taskPreview.value ? compareTaskPlan(state.value, taskPreview.value.next, taskDraft.value) : []);
watch(taskDraft, () => { taskPreview.value = null; }, { deep: true });
function openTask(task = null, returnTo = 'tasks') {
  if (task && !visibleTasks.value.some(item => item.id === task.id)) return;
  notice.value = '';
  taskReturn.value = returnTo;
  creatingTask.value = !task;
  taskDraft.value = task ? clone(task) : {
    id: 'CHR-' + uid().slice(0, 6), title: '', description: '', estimate: 5,
    due: days.value[4], priority: 'Средний', status: 'Запланирована', personId: actorId.value,
    plan: Object.fromEntries(days.value.slice(0, 5).map(date => [date, 1])),
  };
  taskPreview.value = estimate.value = null;
  newPlanDate.value = '';
  go('task');
}
function cancelTask() {
  taskDraft.value = taskPreview.value = estimate.value = null;
  go(taskReturn.value);
}
function addPlanDate() {
  run(() => {
    if (!validDate(newPlanDate.value)) throw new Error('Выберите день для планирования.');
    if (newPlanDate.value > taskDraft.value.due) throw new Error('Выберите день не позже срока задачи.');
    taskDraft.value.plan[newPlanDate.value] ??= 0;
    newPlanDate.value = '';
  }, 'task');
}
function checkTaskAccess(task) {
  if (!isManager.value && (task.personId !== actorId.value || (existingTask.value && existingTask.value.personId !== actorId.value))) {
    throw new Error('Сотрудник может менять только свои задачи.');
  }
  if (!workingPeople.value.some(person => person.id === task.personId)) {
    throw new Error('Выберите исполнителя с рабочей ролью.');
  }
  validateTask(task);
}
function previewTask() {
  run(() => {
    checkTaskAccess(taskDraft.value);
    taskPreview.value = prepared(replaceTask(state.value, taskDraft.value));
  }, 'task');
}
function saveTask() {
  run(() => {
    checkTaskAccess(taskDraft.value);
    confirmPreview(taskPreview.value, 'Задача сохранена. Загрузка пересчитана.');
    if (taskReturn.value === 'correction') {
      proposal.value = null;
      taskReturn.value = 'team';
    }
    cancelTask();
  }, 'task');
}
function showEstimate() {
  run(() => {
    if (!taskDraft.value.description.trim()) throw new Error('Добавьте описание задачи для расчёта оценки.');
    go('estimate');
    requestEstimate();
  }, 'task');
}
function requestEstimate() {
  estimate.value = null;
  feedback.value = null;
  askDemoAI(() => {
    const history = visibleTasks.value.filter(task => task.id !== taskDraft.value.id && task.status === 'Завершена' && facts(task) > 0);
    const average = history.length ? history.reduce((sum, task) => sum + facts(task), 0) / history.length : 5;
    const chosen = Math.max(0.25, Math.round(average * 4) / 4);
    estimate.value = { min: Math.max(0.25, chosen - 1), max: chosen + 1, chosen, history: history.length > 0 };
  }, 'Истекло время ожидания оценки. Вернитесь в карточку и укажите часы вручную.', 'estimate');
}
function takeEstimate() {
  run(() => {
    const selected = Number(estimate.value.chosen);
    if (!Number.isFinite(selected) || selected <= 0 || selected * 4 % 1) {
      throw new Error('Укажите положительную оценку с шагом 0,25 ч.');
    }
    taskDraft.value.estimate = selected;
    closeEstimate();
    notice.value = 'Оценка перенесена в черновик. Проверьте распределение по дням.';
  }, 'estimate');
}
function closeEstimate() {
  estimate.value = null;
  go('task');
}

const teamPerson = ref(actorId.value);
const teamDay = ref(week.value);
const showAllMembers = ref(false);
const showAllDays = ref(false);
const teamRows = computed(() => workingPeople.value.map(person => ({ ...person, load: period(state.value, person.id, days.value) })));
const shownPeople = computed(() => {
  const activePeople = teamRows.value.filter(person => person.load.plan > 0 || person.id === teamPerson.value);
  return showAllMembers.value ? teamRows.value : activePeople;
});
const teamDays = computed(() => makeDayRows(teamPerson.value));
const overloadedDays = computed(() => teamDays.value.filter(row => row.load.deficit > 0));
const shownTeamDays = computed(() => showAllDays.value || !overloadedDays.value.length ? teamDays.value : overloadedDays.value);
const teamDayTasks = computed(() => tasksFor(teamPerson.value, teamDay.value));
const proposalTaskId = ref('');
const proposal = ref(null);
const proposalTask = computed(() => teamDayTasks.value.find(item => item.id === proposalTaskId.value));
const proposalCheck = computed(() => proposal.value ? checkProposal(state.value, proposal.value.task) : null);
const largerDeficit = computed(() => proposalCheck.value?.rows?.find(row => row.after.deficit > row.before.deficit));
function selectMember(id) {
  teamPerson.value = id;
  teamDay.value = overloadedDays.value[0]?.date || week.value;
}
function openCorrection(date = teamDay.value) {
  teamDay.value = date;
  if (!isManager.value || !teamDayTasks.value.length) return;
  proposal.value = null;
  proposalTaskId.value = teamDayTasks.value[0].id;
  go('correction');
}
function makeProposal(kind) {
  run(() => {
    if (!isManager.value || !proposalTask.value) throw new Error('Выберите задачу для корректировки.');
    const original = clone(proposalTask.value);
    const source = teamDay.value;
    const revision = state.value.revision;
    proposal.value = null;
    askDemoAI(() => {
      const task = clone(original);
      let title;
      if (kind === 'move') {
        const target = shift(source, 1);
        const amount = Number(task.plan[source]);
        task.plan[source] = 0;
        task.plan[target] = (Number(task.plan[target]) || 0) + amount;
        title = 'Перенести ' + hours(amount) + ' · ' + weekdays[weekday(source)].toLowerCase()
          + ' → ' + weekdays[weekday(target)].toLowerCase();
      } else {
        const candidate = workingPeople.value.find(person => person.id !== task.personId
          && checkProposal(state.value, { ...task, personId: person.id }).allowed);
        if (!candidate) throw new Error('Подходящий исполнитель не найден. Откройте задачу для ручной правки.');
        task.personId = candidate.id;
        title = 'Передать ' + task.id + ' участнику ' + candidate.name;
      }
      proposal.value = { task, title, revision };
    }, 'Истекло время ожидания рекомендации. Можно изменить задачу вручную.', 'correction');
  }, 'correction');
}
function confirmProposal() {
  run(() => {
    if (!proposal.value || !proposalCheck.value.allowed) throw new Error('Сначала выберите допустимый вариант.');
    const next = applyProposal(state.value, proposal.value, role.value);
    commit(next, 'Изменение подтверждено. Загрузка участников пересчитана.');
    proposal.value = null;
    go('team');
  }, 'correction');
}

const timeTask = ref('');
const activeTimer = computed(() => state.value.timers[actorId.value]);
const timeChoices = computed(() => state.value.tasks.filter(task => !isAdmin.value && (
  isManager.value || task.personId === actorId.value || activeTimer.value?.taskId === task.id
  || state.value.entries.some(entry => entry.personId === actorId.value && entry.taskId === task.id)
)));
const currentTimeTask = computed(() => timeChoices.value.find(task => task.id === timeTask.value));
const canRecord = computed(() => visibleTasks.value.some(task => task.id === timeTask.value));
const entryDraft = ref(blankEntry());
const timeRows = computed(() => state.value.entries.filter(entry => entry.personId === actorId.value && entry.taskId === timeTask.value)
  .sort((a, b) => a.start - b.start));
const elapsed = computed(() => activeTimer.value ? Math.max(0, Math.floor((now.value - activeTimer.value.startedAt) / 1000)) : 0);
const elapsedText = computed(() => [Math.floor(elapsed.value / 3600), Math.floor(elapsed.value / 60) % 60, elapsed.value % 60]
  .map(unit => String(unit).padStart(2, '0')).join(':'));
function facts(task) {
  const wholeTask = isManager.value || task.personId === actorId.value;
  return state.value.entries.filter(entry => entry.taskId === task.id && (wholeTask || entry.personId === actorId.value))
    .reduce((sum, entry) => sum + (entry.end - entry.start) / 3600000, 0);
}
const currentFact = computed(() => currentTimeTask.value ? facts(currentTimeTask.value) : 0);
function blankEntry() {
  return { id: '', date: shift(week.value, 4), start: '13:00', end: '14:00', endDate: '' };
}
function openTime(taskId) {
  timeTask.value = activeTimer.value?.taskId || [taskId, timeTask.value].find(id => timeChoices.value.some(task => task.id === id))
    || timeChoices.value.find(task => task.personId === actorId.value)?.id || timeChoices.value[0]?.id || '';
  entryDraft.value = blankEntry();
  go('time');
}
function beginTimer() {
  run(() => {
    if (!canRecord.value) throw new Error('Выберите доступную задачу.');
    if (activeTimer.value) return;
    const startedAt = Date.now();
    commit(startTimer(state.value, actorId.value, timeTask.value, startedAt), '');
    now.value = startedAt;
  }, 'timer');
}
function endTimer() {
  run(() => {
    if (activeTimer.value) commit(stopTimer(state.value, actorId.value), 'Таймер остановлен. Запись сохранена.');
  }, 'timer');
}
function saveEntry() {
  run(() => {
    const form = entryDraft.value;
    const previous = timeRows.value.find(entry => entry.id === form.id);
    if (form.id ? !previous : !canRecord.value) throw new Error('Выберите свою запись или доступную задачу.');
    const start = Date.parse(form.date + 'T' + form.start + ':00+04:00');
    const endDate = form.endDate || form.date;
    const end = Date.parse(endDate + 'T' + form.end + ':00+04:00');
    if (!validDate(form.date) || !validDate(endDate) || !Number.isFinite(start) || !Number.isFinite(end) || end <= start) {
      throw new Error('Укажите дату. Конец записи должен быть позже её начала.');
    }
    const next = clone(state.value);
    const value = { id: form.id || uid(), personId: actorId.value, taskId: timeTask.value, start, end };
    next.entries = next.entries.filter(entry => entry.id !== value.id);
    next.entries.push(value);
    commit(next, 'Запись сохранена. Факт пересчитан.');
    entryDraft.value = blankEntry();
  }, 'entry');
}
function editEntry(entry) {
  const date = localDate(entry.start);
  entryDraft.value = { id: entry.id, date, start: localTime(entry.start), end: localTime(entry.end),
    endDate: localDate(entry.end) === date ? '' : localDate(entry.end) };
  nextTick(() => document.querySelector('#manual-entry')?.scrollIntoView({ block: 'nearest' }));
}
function deleteEntry(id) {
  run(() => {
    const next = clone(state.value);
    next.entries = next.entries.filter(entry => entry.id !== id || entry.personId !== actorId.value);
    commit(next, 'Запись удалена. Факт пересчитан.');
    if (entryDraft.value.id === id) entryDraft.value = blankEntry();
  }, 'entry');
}

const invite = ref({ email: '', role: 'employee' });
const showAllRoles = ref(false);
const roleRows = computed(() => showAllRoles.value ? state.value.people : state.value.people.slice(0, 2));
const editingPerson = ref('');
const editedRole = ref('employee');
function addInvite() {
  run(() => {
    const email = invite.value.email.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) throw new Error('Введите корректный email.');
    if (state.value.invitations.some(item => item.email === email)
        || state.value.people.some(person => person.email === email)) {
      throw new Error('Этот адрес уже есть в списке участников или приглашений.');
    }
    const next = clone(state.value);
    next.invitations.push({ ...invite.value, email, id: uid(), status: 'Ожидает принятия' });
    commit(next, '');
    invite.value.email = '';
  }, 'invite');
}
function acceptInvite(id) {
  run(() => {
    const next = clone(state.value);
    const item = next.invitations.find(invitation => invitation.id === id && invitation.status === 'Ожидает принятия');
    if (!item) return;
    item.status = 'Принято';
    next.people.push({ id: uid(), name: item.email.split('@')[0], email: item.email, role: item.role,
      schedule: Array.from({ length: 7 }, () => []) });
    commit(next, 'Приглашение принято. Участник добавлен.');
    showAllRoles.value = true;
  }, 'invite');
}
function saveRole(id) {
  run(() => {
    const next = clone(state.value);
    next.people.find(person => person.id === id).role = editedRole.value;
    commit(next, 'Роль участника обновлена.');
    editingPerson.value = '';
  }, 'members');
}
function resetDemo() {
  run(() => {
    commit(seed(week.value), 'Учебный пример восстановлен.');
    dayDetail.value = '';
    teamPerson.value = primaryDemoMember;
    teamDay.value = week.value;
    filters.value = blankFilters();
    editingPerson.value = '';
    go(isAdmin.value ? 'members' : 'week');
  });
}
watch(role, (current, previous) => {
  if (!current && sessionId.value) signOut();
  if (current && previous && current !== previous) go(isAdmin.value ? 'members' : 'week');
});

function navigate(screen) {
  notice.value = '';
  if (screen === 'schedule') return openSchedule();
  if (screen === 'time') return openTime();
  if (screen === 'team') {
    const selected = workingPeople.value.some(person => person.id === teamPerson.value);
    selectMember(selected ? teamPerson.value : actorId.value);
    showAllDays.value = false;
  }
  go(screen);
}
</script>
<template>
  <header class="topbar">
    <div class="brand-group">
      <button v-if="role" type="button" class="menu-button" aria-label="Меню" aria-controls="chronos-navigation" :aria-expanded="menu" @click="menu = !menu">
        <span aria-hidden="true">☰</span>
      </button>
      <span class="brand">Chronos</span>
    </div>
    <div v-if="role" class="session">
      <span class="session-person">{{ actor.name }}</span>
      <span>{{ roles[role] }}</span>
      <button class="text-button logout" aria-label="Выход" @click="signOut">Выход</button>
    </div>
    <span v-else class="header-note">Доступ по email</span>
  </header>

  <main v-if="!role" class="login-layout">
    <h1 class="screen-title">Вход в рабочую область</h1>
    <form class="login-card" novalidate @submit.prevent="signIn">
      <h2>Учётные данные</h2>
      <label>Email
        <input v-model="credentials.email" type="email" autocomplete="username" placeholder="vladimir@chronos.test">
      </label>
      <label>Пароль
        <input v-model="credentials.password" type="password" autocomplete="current-password">
      </label>
      <button class="primary" :disabled="lockMinutes > 0">Войти</button>
      <p v-if="feedback?.place === 'login'" class="message error" role="alert" tabindex="-1">{{ feedback.text }}</p>
      <p v-if="lockMinutes" class="text-danger" role="status">До следующей попытки: {{ lockMinutes }} мин.</p>
      <p v-if="notice" class="message" role="status">{{ notice }}</p>
      <p class="muted login-help">Разделы откроются по роли учётной записи.<br>После пяти ошибок вход блокируется на 15 минут.</p>
    </form>
  </main>

  <div v-else class="workspace" :class="{ 'menu-open': menu }">
    <aside id="chronos-navigation" class="sidebar">
      <nav aria-label="Основная навигация">
        <button v-for="[screen, label] in navigation" :key="screen" :class="{ active: navRoute === screen }"
          :aria-current="navRoute === screen ? 'page' : undefined" @click="navigate(screen)">{{ label }}</button>
      </nav>
      <details class="demo-settings">
        <summary>Демо-настройки</summary>
        <label class="checkline"><input v-model="simulateTimeout" type="checkbox"> Тайм-аут ИИ</label>
        <label class="checkline"><input v-model="networkError" type="checkbox"> Сбой сохранения</label>
        <button @click="resetDemo">Сбросить демо</button>
      </details>
    </aside>

    <main class="main-area" :data-screen="route">
      <h1 class="screen-title">{{ route === 'task' && creatingTask ? 'Новая задача' : heading }}</h1>
      <div v-if="notice" class="message notice" role="status">
        <span>{{ notice }}</span>
        <button type="button" class="text-button" aria-label="Закрыть сообщение" @click="notice = ''">Закрыть</button>
      </div>
      <p v-if="feedback?.place === 'page'" class="message error" role="alert" tabindex="-1">{{ feedback.text }}</p>

      <template v-if="route === 'week'">
        <div class="week-head">
          <div>
            <strong>Выбранная неделя</strong>
            <span class="muted week-range">{{ weekLabel }}</span>
            <div class="week-switch">
              <button class="text-button" @click="moveWeek(-1)">Предыдущая неделя</button>
              <button class="text-button" @click="moveWeek(1)">Следующая неделя</button>
            </div>
          </div>
          <div class="summary-mobile">
            <h2>Итоги недели</h2>
            <p>
              Доступно {{ hours(summary.capacity) }} · план {{ hours(summary.plan) }}<br>
              Свободно {{ hours(summary.free) }} · дефицит {{ hours(summary.deficit) }}<br>
              Остаток недели {{ hours(summary.remaining) }}<br>
              Загрузка недели {{ loadLabel(summary) }}
            </p>
          </div>
          <button class="primary create-task" @click="openTask(null, 'week')">Создать задачу</button>
        </div>
        <section class="week-summary" aria-labelledby="week-summary-title">
          <h2 id="week-summary-title">Итоги недели</h2>
          <div class="stats">
            <div v-for="[label, value] in [['Доступно по графику', summary.capacity], ['План задач', summary.plan], ['Свободно', summary.free], ['Дефицит', summary.deficit]]" :key="label" class="stat">
              <span>{{ label }}</span><strong>{{ hours(value) }}</strong>
            </div>
          </div>
          <p class="week-load">
            <span>Остаток недели {{ hours(summary.remaining) }}</span>
            <span>Загрузка недели <span class="load-label" :class="summary.tone">{{ loadLabel(summary) }}</span></span>
          </p>
        </section>

        <DayLoadTable title="Загрузка по дням" :rows="weekRows" :selected="dayDetail" mobile-week @pick="showDay" @overload="showDay" />
        <div v-if="!selectedDayRow" class="actions gap-top">
          <button @click="openSchedule">Изменить доступные часы</button>
        </div>

        <section v-if="selectedDayRow" id="day-detail" class="inset gap-top">
          <div class="section-line">
            <h2>{{ selectedDayRow.load.deficit ? 'Причина перегрузки' : 'Загрузка дня' }} · {{ weekdays[weekday(dayDetail)] }}, {{ dateLabel(dayDetail) }}</h2>
            <button @click="openDateChange(dayDetail)">Изменить доступные часы</button>
          </div>
          <p class="gap-small">
            Доступно {{ hours(selectedDayRow.load.capacity) }} · план {{ hours(selectedDayRow.load.plan) }} · дефицит {{ hours(selectedDayRow.load.deficit) }}
          </p>
          <p v-if="!detailTasks.length" class="muted gap-small">На этот день ничего не запланировано.</p>
          <table v-else class="sheet responsive-sheet gap-small">
            <caption>Задачи, запланированные на этот день</caption>
            <thead><tr><th scope="col">Задача</th><th scope="col">План, ч</th></tr></thead>
            <tbody><tr v-for="task in detailTasks" :key="task.id">
              <th scope="row"><button class="text-button" @click="openTask(task, 'week')">{{ task.id.toUpperCase() }} · {{ task.title }}</button></th>
              <td data-label="План, ч">{{ format(task.plan[dayDetail]) }}</td>
            </tr></tbody>
          </table>
        </section>
      </template>

      <template v-else-if="route === 'schedule'">
        <div class="week-head">
          <div>
            <strong>Выбранная неделя</strong>
            <span class="muted week-range">{{ weekLabel }}</span>
            <div class="week-switch">
              <button class="text-button" @click="moveWeek(-1)">Предыдущая неделя</button>
              <button class="text-button" @click="moveWeek(1)">Следующая неделя</button>
            </div>
          </div>
          <button class="text-button" @click="openScheduleTemplate">Недельный шаблон</button>
        </div>

        <table class="sheet schedule-table gap-top">
          <caption>Доступность по дням</caption>
          <thead>
            <tr>
              <th scope="col">День и дата</th><th scope="col">Рабочие интервалы</th>
              <th scope="col">Доступно, ч</th><th scope="col">Действие</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in scheduleRows" :key="row.date" :class="{ selected: selectedScheduleDate === row.date }">
              <th scope="row" :aria-label="row.weekday + ', ' + dateLabel(row.date)">
                <span class="schedule-day-full">{{ row.weekday }}</span>
                <span class="schedule-day-short">{{ row.short }}</span>
                <time class="schedule-date muted" :datetime="row.date">{{ dateLabel(row.date) }}</time>
              </th>
              <td>
                <span v-if="!row.intervals.length" class="muted">Нет интервалов</span>
                <ul v-else class="schedule-ranges" role="list">
                  <li v-for="[start, end] in row.intervals" :key="start">{{ clock(start) }}–{{ clock(end) }}</li>
                </ul>
              </td>
              <td>{{ format(row.hours) }}</td>
              <td>
                <button :id="'schedule-edit-' + row.date" class="text-button"
                  :aria-label="'Изменить доступность · ' + row.weekday + ', ' + dateLabel(row.date)"
                  :aria-expanded="selectedScheduleDate === row.date" :aria-controls="selectedScheduleDate === row.date ? 'date-change' : undefined"
                  @click="openDateChange(row.date)">Изменить</button>
              </td>
            </tr>
          </tbody>
        </table>

        <section v-if="selectedScheduleRow" id="date-change" class="inset spaced-section" aria-labelledby="change-title">
          <div class="section-line">
            <h2 id="change-title" tabindex="-1">Разовое изменение доступности</h2>
            <button type="button" class="text-button" @click="closeDateChange">Закрыть правку</button>
          </div>
          <p>Дата изменения <strong><time :datetime="selectedScheduleDate">{{ selectedScheduleRow.weekday }}, {{ dateLabel(selectedScheduleDate) }}</time></strong></p>

          <table v-if="changesForDate.length" class="sheet responsive-sheet gap-top">
            <caption>Сохранённые изменения на эту дату</caption>
            <thead>
              <tr><th scope="col">Вид</th><th scope="col">Интервал</th><th scope="col">Связанная задача</th><th scope="col">Действия</th></tr>
            </thead>
            <tbody>
              <tr v-for="change in changesForDate" :key="change.id">
                <th scope="row">{{ change.kind === 'extra' ? 'Разовые часы' : 'Отсутствие' }}</th>
                <td data-label="Интервал">{{ changeInterval(change) }}</td>
                <td data-label="Связанная задача">{{ change.taskId || 'Без привязки' }}</td>
                <td data-label="Действия"><div class="actions row-actions">
                  <button class="text-button" :aria-label="'Редактировать запись за интервал ' + changeInterval(change)"
                    @click="editChange(change)">Редактировать</button>
                  <button class="text-button text-danger" :aria-label="'Удалить запись за интервал ' + changeInterval(change)"
                    @click="deleteChange(change.id)">Удалить</button>
                </div></td>
              </tr>
            </tbody>
          </table>
          <p v-else-if="!changeDraft" class="muted gap-small">На эту дату нет разовых изменений.</p>

          <form v-if="changeDraft" novalidate class="gap-top" @submit.prevent="previewChange">
            <h3 id="change-form-title" tabindex="-1">{{ changeDraft.id ? 'Правка записи' : 'Новое изменение' }}</h3>
            <div class="form-grid date-change-fields gap-small">
              <label>Вид изменения
                <select v-model="changeDraft.kind" aria-label="Вид изменения">
                  <option value="extra">Разовые часы</option><option value="absence">Отсутствие</option>
                </select>
              </label>
              <label>Связанная задача (необязательно)
                <select v-model="changeDraft.taskId" aria-label="Связанная задача (необязательно)">
                  <option value="">Без привязки</option>
                  <option v-if="changeDraft.taskId && !changeTasks.some(task => task.id === changeDraft.taskId)" :value="changeDraft.taskId">
                    {{ changeDraft.taskId }} · ранее связанная
                  </option>
                  <option v-for="task in changeTasks" :key="task.id" :value="task.id">{{ task.id }} · {{ task.title }}</option>
                </select>
              </label>
              <fieldset class="wide date-interval">
                <legend>{{ changeDraft.kind === 'absence' ? 'Интервал отсутствия' : 'Разовый рабочий интервал' }}</legend>
                <label v-if="changeDraft.kind === 'absence'" class="checkline whole-day"><input v-model="changeDraft.fullDay" type="checkbox"> Весь день</label>
                <div v-if="changeDraft.kind !== 'absence' || !changeDraft.fullDay" class="form-grid interval-fields">
                  <label>Начало<input v-model.trim="changeDraft.start" placeholder="ЧЧ:ММ" maxlength="5"></label>
                  <label>Конец<input v-model.trim="changeDraft.end" placeholder="ЧЧ:ММ" maxlength="5"></label>
                </div>
              </fieldset>
            </div>
            <CapacitySummary v-if="changeMetrics" title="Сводка изменения по дате и неделе" :rows="changeMetrics" class="gap-top" />
            <p v-if="feedback?.place === 'change'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
            <div class="actions gap-top">
              <button>Сводка изменения</button>
              <button type="button" class="primary" :disabled="!changePreview" @click="saveChange">Сохранить изменение на дату</button>
              <button type="button" @click="cancelChange">Отменить правку</button>
            </div>
          </form>
          <div v-else class="gap-top">
            <p v-if="feedback?.place === 'change'" class="message error gap-small" role="alert" tabindex="-1">{{ feedback.text }}</p>
            <button class="primary gap-small" @click="editChange()">Добавить изменение</button>
          </div>
        </section>
      </template>

      <template v-else-if="route === 'schedule-template'">
        <button class="text-button" @click="openSchedule">Вернуться к моему графику</button>
        <p class="muted gap-small">Интервалы шаблона повторяются каждую неделю.</p>
        <table class="sheet responsive-sheet gap-top">
          <caption>Рабочие интервалы по дням недели</caption>
          <thead>
            <tr>
              <th scope="col">День недели</th><th scope="col">Рабочие интервалы</th>
              <th scope="col">Часы, ч</th><th scope="col">Действие</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(intervals, index) in scheduleDraft" :key="index" :class="{ selected: editingDay === index }">
              <th scope="row">{{ weekdays[index] }}</th>
              <td data-label="Рабочие интервалы">{{ intervals.map(range => range.start + '–' + range.end).join(' · ') || 'Нет интервалов' }}</td>
              <td data-label="Часы, ч">{{ format(draftHours(intervals)) }}</td>
              <td data-label="Действие">
                <button class="text-button" :aria-label="'Изменить интервалы · ' + weekdays[index]"
                  :aria-expanded="editingDay === index" :aria-controls="editingDay === index ? 'template-intervals' : undefined"
                  @click="editTemplateDay(index)">Изменить интервалы</button>
              </td>
            </tr>
          </tbody>
        </table>
        <section v-if="editingDay !== -1" id="template-intervals" class="inset gap-top" aria-labelledby="template-day-title">
          <h2 id="template-day-title" tabindex="-1">Интервалы · {{ weekdays[editingDay] }}</h2>
          <div v-for="(interval, row) in scheduleDraft[editingDay]" :key="row" class="interval-row">
            <label>Начало интервала
              <input v-model.trim="interval.start" placeholder="ЧЧ:ММ" :aria-label="'Начало интервала ' + (row + 1)" maxlength="5">
            </label>
            <label>Конец интервала
              <input v-model.trim="interval.end" placeholder="ЧЧ:ММ" :aria-label="'Конец интервала ' + (row + 1)" maxlength="5">
            </label>
            <button class="text-button text-danger" :aria-label="'Удалить интервал ' + (row + 1)"
              @click="scheduleDraft[editingDay].splice(row, 1)">Удалить</button>
          </div>
          <button @click="addInterval(editingDay)">Добавить интервал</button>
          <p class="muted small gap-small">Указывайте время с шагом в 15 минут.</p>
        </section>
        <CapacitySummary v-if="scheduleTotals.length" title="Сводка недельного графика до и после" :rows="scheduleTotals" class="gap-top" />
        <p v-if="feedback?.place === 'schedule'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
        <div class="actions gap-top">
          <button @click="previewSchedule">Сводка графика</button>
          <button class="primary" :disabled="!schedulePreview" @click="saveSchedule">Сохранить недельный шаблон</button>
          <button v-if="schedulePreview || editingDay !== -1" @click="openSchedule">Отменить правку шаблона</button>
        </div>
      </template>

      <template v-else-if="route === 'tasks'">
        <div class="task-list-head">
          <button class="primary" @click="openTask()">Создать задачу</button>
          <button class="text-button" @click="filters = blankFilters()">Сбросить фильтры</button>
        </div>
        <h2 class="gap-top">Фильтры задач</h2>
        <div class="form-grid filters">
          <label>Статус
            <select v-model="filters.status" aria-label="Статус"><option value="">Все</option><option v-for="value in statuses" :key="value">{{ value }}</option></select>
          </label>
          <label>Приоритет
            <select v-model="filters.priority" aria-label="Приоритет"><option value="">Все</option><option v-for="value in priorities" :key="value">{{ value }}</option></select>
          </label>
          <label>Срок<input v-model="filters.due" type="date"></label>
          <label>Исполнитель
            <select v-model="filters.personId" aria-label="Исполнитель">
              <option value="">Все доступные</option>
              <option v-for="person in (isManager ? workingPeople : [actor])" :key="person.id" :value="person.id">{{ person.name }}</option>
            </select>
          </label>
        </div>
        <table class="sheet responsive-sheet gap-top">
          <caption>Доступные задачи</caption>
          <thead>
            <tr>
              <th scope="col">Задача</th><th scope="col">Исполнитель</th><th scope="col">Срок</th>
              <th scope="col">Оценка / факт</th><th scope="col">Приоритет</th><th scope="col">Статус</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="task in filteredTasks" :key="task.id">
              <th scope="row"><button class="text-button" @click="openTask(task)">{{ task.id.toUpperCase() }} · {{ task.title }}</button></th>
              <td data-label="Исполнитель">{{ who(task.personId) }}</td>
              <td data-label="Срок">{{ dateLabel(task.due) }}</td>
              <td data-label="Оценка / факт">{{ format(task.estimate) }} / {{ hours(facts(task)) }}</td>
              <td data-label="Приоритет">{{ task.priority || '—' }}</td>
              <td data-label="Статус">{{ task.status }}</td>
            </tr>
            <tr v-if="!filteredTasks.length"><td colspan="6">Задач по этим фильтрам нет.</td></tr>
          </tbody>
        </table>
      </template>

<template v-else-if="route === 'task' && taskDraft">
        <section>
          <h2>Основные сведения о задаче</h2>
          <div class="form-grid task-fields">
            <label class="wide">Название задачи<input v-model="taskDraft.title"></label>
            <label class="wide">Описание задачи<textarea v-model="taskDraft.description" rows="2"></textarea></label>
            <label>Срок выполнения<input v-model="taskDraft.due" type="date"></label>
            <label>Исполнитель
              <select v-model="taskDraft.personId" aria-label="Исполнитель" :disabled="!isManager">
                <option v-if="!workingPeople.some(item => item.id === taskDraft.personId)" :value="taskDraft.personId" disabled>{{ who(taskDraft.personId) }}</option>
                <option v-for="person in (isManager ? workingPeople : [actor])" :key="person.id" :value="person.id">{{ person.name }}</option>
              </select>
            </label>
            <label>Приоритет
              <select v-model="taskDraft.priority" aria-label="Приоритет"><option v-for="value in priorities" :key="value">{{ value }}</option></select>
            </label>
            <label>Статус задачи
              <select v-model="taskDraft.status" aria-label="Статус задачи"><option v-for="value in statuses" :key="value">{{ value }}</option></select>
            </label>
          </div>
        </section>

        <section class="spaced-section">
          <h2>Оценка трудоёмкости</h2>
          <div class="form-grid estimate-choice">
            <label>Оценка, ч<input v-model.number="taskDraft.estimate" type="number" min="0.25" step="0.25"></label>
            <button class="ai-button at-bottom" @click="showEstimate">Оценить с ИИ</button>
          </div>
          <p class="muted small gap-small">Укажите часы с шагом 0,25. Рекомендацию можно изменить перед сохранением.</p>
        </section>

        <section class="spaced-section">
          <h2 id="task-plan-title">Дневной план задачи</h2>
          <p class="muted small">Распределите всю оценку по датам до срока включительно.</p>
          <div class="task-plan gap-small" role="group" aria-labelledby="task-plan-title">
            <div class="task-plan-label"><strong>Дата</strong><span>Часы по плану</span></div>
            <label v-for="date in taskDays" :key="date" class="plan-cell">
              <span :title="dateLabel(date)">{{ days.includes(date) ? shortWeekdays[weekday(date)] : dateLabel(date) }}</span>
              <input v-model.number="taskDraft.plan[date]" type="number" min="0" step="0.25" :aria-label="'План на ' + dateLabel(date) + ', ч'">
            </label>
          </div>
          <p class="gap-small"><strong>Распределено {{ format(plannedHours) }} из {{ hours(taskDraft.estimate) }}</strong></p>
          <details class="plan-date-picker gap-small">
            <summary>Добавить дату в дневной план</summary>
            <div class="actions gap-small">
              <label>Дата планирования<input v-model="newPlanDate" type="date" :max="taskDraft.due"></label>
              <button class="at-bottom" @click="addPlanDate">Добавить дату</button>
            </div>
          </details>
        </section>

        <section v-if="liveTaskPlan" class="spaced-section task-metrics">
          <h2>Загрузка исполнителя с этой задачей</h2>
          <p>Доля задачи в неделе <span class="load-label" :class="liveTaskPlan.share.tone">{{ loadLabel(liveTaskPlan.share) }}</span></p>
          <p>Общая загрузка недели <span class="load-label" :class="liveTaskPlan.total.tone">{{ loadLabel(liveTaskPlan.total) }}</span></p>
          <p v-if="liveTaskPlan.toDeadline">
            Остаток до срока с начала выбранной недели
            <strong :class="{ 'text-danger': liveTaskPlan.toDeadline.remaining < 0 }">{{ hours(liveTaskPlan.toDeadline.remaining) }}</strong>
          </p>
          <p v-for="row in liveTaskPlan.overloads.slice(0, 1)" :key="row.date" class="text-danger">
            {{ weekdays[weekday(row.date)] }} · доступно {{ hours(row.load.capacity) }}, план {{ hours(row.load.plan) }}. Есть перегрузка.
          </p>
        </section>
        <section v-if="taskPreview" class="inset gap-top">
          <h2>Сводка дневного плана</h2>
          <PlanComparison title="Часы участников до и после изменения" :rows="comparison" :name-of="who" />
          <p v-if="comparison.some(row => row.after.deficit)" class="text-danger gap-small">Ручной план можно сохранить с предупреждением о перегрузке.</p>
        </section>
        <p v-if="feedback?.place === 'task'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
        <div class="actions task-actions gap-top">
          <button @click="previewTask">Сводка плана</button>
          <button class="primary" :disabled="!taskPreview" @click="saveTask">Сохранить задачу и план</button>
          <button @click="cancelTask">Отменить правку задачи</button>
        </div>
        <div v-if="existingTask" class="support-row gap-top">
          <span class="muted">Сохранённая оценка {{ hours(existingTask.estimate) }} · факт {{ hours(facts(existingTask)) }}</span>
          <button class="text-button" @click="openTime(existingTask.id)">Перейти к учёту времени</button>
        </div>
      </template>

      <template v-else-if="route === 'estimate' && taskDraft">
        <p class="section-intro">Задача {{ taskDraft.id.toUpperCase() }} · {{ taskDraft.title || 'Черновик задачи' }}</p>
        <div v-if="aiPending" class="inset" role="status">Идёт оценка задачи…</div>
        <template v-if="estimate">
          <section class="inset estimate-result">
            <h2>Рекомендация ИИ</h2>
            <p class="estimate-range">Предлагаемый диапазон {{ format(estimate.min) }}–{{ format(estimate.max) }} ч</p>
            <p>{{ estimate.history ? 'Демо-диапазон основан на учтённых часах доступных завершённых задач.' : 'Демо-диапазон учитывает реализацию и проверку. Истории завершённых задач с учтённым временем пока нет.' }}</p>
          </section>
          <section class="spaced-section">
            <h2>Оценка для черновика</h2>
            <div class="form-grid estimate-choice">
              <label>Выбранная оценка, ч
                <input v-model.number="estimate.chosen" type="number" min="0.25" step="0.25">
              </label>
              <button class="primary at-bottom" @click="takeEstimate">Перенести оценку в черновик</button>
            </div>
            <p class="muted gap-small">Шаг 0,25 ч. В карточке распределите оценку по датам и сохраните задачу вместе с планом.</p>
          </section>
        </template>
        <p v-if="feedback?.place === 'estimate'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
        <div class="actions gap-top">
          <button @click="closeEstimate">Вернуться в карточку задачи</button>
          <button v-if="!estimate && !aiPending" @click="requestEstimate">Повторить запрос оценки</button>
        </div>
      </template>

      <template v-else-if="route === 'team' && isManager">
        <div class="section-line">
          <p class="section-intro">Период · {{ weekLabel }}</p>
          <div class="week-switch">
            <button class="text-button" @click="moveWeek(-1)">Предыдущая неделя</button>
            <button class="text-button" @click="moveWeek(1)">Следующая неделя</button>
          </div>
        </div>
        <table class="sheet responsive-sheet">
          <caption>Сводка загрузки команды за неделю</caption>
          <thead>
            <tr><th scope="col">Участник</th><th scope="col">Доступно, ч</th><th scope="col">План, ч</th>
              <th scope="col">Остаток, ч</th><th scope="col">Дефицит, ч</th><th scope="col">Загрузка</th></tr>
          </thead>
          <tbody>
            <tr v-for="person in shownPeople" :key="person.id" :class="{ selected: person.id === teamPerson }">
              <th scope="row"><button class="text-button" @click="selectMember(person.id)">{{ person.name }}</button></th>
              <td data-label="Доступно, ч">{{ format(person.load.capacity) }}</td>
              <td data-label="План, ч">{{ format(person.load.plan) }}</td>
              <td data-label="Остаток, ч">{{ format(person.load.remaining) }}</td>
              <td data-label="Дефицит, ч">{{ format(person.load.deficit) }}</td>
              <td data-label="Загрузка"><span class="load-label" :class="person.load.tone">{{ loadLabel(person.load) }}</span></td>
            </tr>
          </tbody>
        </table>
        <button v-if="showAllMembers || shownPeople.length < teamRows.length" class="text-button gap-small"
          @click="showAllMembers = !showAllMembers">{{ showAllMembers ? 'Показать участников с задачами' : 'Показать всех участников' }}</button>
        <section class="spaced-section">
          <div class="section-line">
            <p class="section-intro">Участник · {{ who(teamPerson) }}</p>
            <button v-if="overloadedDays.length" class="text-button" @click="showAllDays = !showAllDays">
              {{ showAllDays ? 'Только перегруженные дни' : 'Показать все дни' }}
            </button>
          </div>
          <p v-if="!overloadedDays.length" class="muted gap-small">Перегруженных дней нет.</p>
          <DayLoadTable title="Загрузка участника по дням" :rows="shownTeamDays" :selected="teamDay"
            action-text="Разобрать перегрузку" @pick="teamDay = $event" @overload="openCorrection" />
          <table v-if="teamDayTasks.length" class="sheet responsive-sheet gap-top">
            <caption>Задачи за {{ dateLabel(teamDay) }}</caption>
            <thead><tr><th scope="col">Задача</th><th scope="col">План, ч</th></tr></thead>
            <tbody><tr v-for="task in teamDayTasks" :key="task.id">
              <th scope="row"><button class="text-button" @click="openTask(task, 'team')">{{ task.id }} · {{ task.title }}</button></th>
              <td data-label="План, ч">{{ format(task.plan[teamDay]) }}</td>
            </tr></tbody>
          </table>
          <p v-else class="muted gap-small">На выбранный день нет задач.</p>
        </section>
      </template>

      <template v-else-if="route === 'correction' && isManager">
        <section>
          <h2>Перегруженный день</h2>
          <div class="form-grid correction-fields">
            <div class="context-field"><strong>Исполнитель</strong><span>{{ who(teamPerson) }}</span></div>
            <div class="context-field"><strong>Дата перегрузки</strong><span>{{ weekdays[weekday(teamDay)] }}, {{ dateLabel(teamDay) }}</span></div>
            <label class="wide">Задача для корректировки
              <select v-model="proposalTaskId" aria-label="Задача для корректировки" :disabled="aiPending" @change="proposal = null; feedback = null">
                <option v-for="task in teamDayTasks" :key="task.id" :value="task.id">{{ task.id }} · {{ task.title }}</option>
              </select>
            </label>
          </div>
          <p v-if="proposalTask" class="muted gap-small">Срок задачи {{ dateLabel(proposalTask.due) }}. На этот день запланировано {{ hours(proposalTask.plan[teamDay]) }}.</p>
        </section>
        <section class="spaced-section">
          <h2>Варианты изменения плана</h2>
          <div class="actions even correction-options">
            <button :disabled="aiPending || !proposalTask" @click="makeProposal('assign')">Предложить исполнителя</button>
            <button class="primary" :disabled="aiPending || !proposalTask" @click="makeProposal('move')">Проверить перенос на следующий день</button>
          </div>
          <p v-if="aiPending" class="message gap-top" role="status">Рассчитываем вариант…</p>
          <section v-if="proposal" class="inset proposal-result gap-top">
            <h3>{{ proposal.title }}</h3>
            <PlanComparison v-if="proposalCheck.rows?.length" title="Загрузка до и после предлагаемого изменения"
              :rows="proposalCheck.rows.filter(row => row.before.plan !== row.after.plan)" :name-of="who" />
            <p v-if="largerDeficit" class="gap-small text-danger">
              Вариант отклонён. {{ weekdays[weekday(largerDeficit.date)] }} · дефицит увеличится с {{ format(largerDeficit.before.deficit) }} до {{ hours(largerDeficit.after.deficit) }}.
            </p>
            <p v-else class="gap-small" :class="proposalCheck.allowed ? 'text-success' : 'text-danger'">{{ proposalCheck.reason }}</p>
          </section>
          <p v-if="feedback?.place === 'correction'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
          <div class="actions gap-top">
            <button class="primary" :disabled="!proposalCheck?.allowed || proposal.revision !== state.revision" @click="confirmProposal">Сохранить выбранный вариант</button>
            <button :disabled="!proposalTask" @click="openTask(proposalTask, 'correction')">Редактировать задачу вручную</button>
            <button @click="proposal = null; go('team')">Вернуться к сводке команды</button>
          </div>
        </section>
      </template>

      <template v-else-if="route === 'time'">
        <label class="time-task-label">
          <span>Задача для учёта времени</span>
          <select v-model="timeTask" :disabled="!!activeTimer" @change="entryDraft = blankEntry(); feedback = null">
            <option v-if="!timeChoices.length" value="">Нет доступных задач</option>
            <option v-for="task in timeChoices" :key="task.id" :value="task.id">{{ task.id.toUpperCase() }} · {{ task.title }}</option>
          </select>
        </label>
        <section class="inset timer-card gap-small">
          <div class="timer-content">
            <div>
              <h2>Таймер задачи</h2>
              <p>{{ activeTimer ? 'Идёт запись' : 'Таймер остановлен' }} · <strong class="timer-value">{{ elapsedText }}</strong></p>
            </div>
            <button v-if="activeTimer" class="primary" @click="endTimer">Остановить и записать</button>
            <button v-else class="primary" :disabled="!canRecord" @click="beginTimer">Запустить таймер</button>
          </div>
          <p v-if="feedback?.place === 'timer'" class="message error gap-small" role="alert" tabindex="-1">{{ feedback.text }}</p>
        </section>
        <section v-if="currentTimeTask" class="gap-top">
          <h2>Сводка времени по задаче</h2>
          <dl class="time-metrics">
            <div><dt>Оценка</dt><dd>{{ hours(currentTimeTask.estimate) }}</dd></div>
            <div><dt>Учтено</dt><dd>{{ hours(currentFact) }}</dd></div>
            <div>
              <dt>Отклонение от оценки</dt>
              <dd>
                {{ hours(currentFact - currentTimeTask.estimate) }}
                <span v-if="currentTimeTask.estimate > 0">({{ format((currentFact - currentTimeTask.estimate) / currentTimeTask.estimate * 100) }}%)</span>
              </dd>
            </div>
          </dl>
        </section>
        <table class="sheet responsive-sheet gap-top">
          <caption>Мои записи времени</caption>
          <thead><tr><th scope="col">Дата</th><th scope="col">Начало и конец</th><th scope="col">Учтено, ч</th><th scope="col">Действия</th></tr></thead>
          <tbody>
            <tr v-for="entry in timeRows" :key="entry.id">
              <th scope="row">{{ dateLabel(localDate(entry.start)) }}</th>
              <td data-label="Начало и конец">
                {{ localTime(entry.start) }}–{{ localTime(entry.end) }}
                <span v-if="localDate(entry.end) !== localDate(entry.start)" class="muted"> · до {{ dateLabel(localDate(entry.end)) }}</span>
              </td>
              <td data-label="Учтено, ч">{{ format((entry.end - entry.start) / 3600000) }}</td>
              <td data-label="Действия"><div class="actions row-actions">
                <button class="text-button" @click="editEntry(entry)">Изменить</button>
                <button class="text-button text-danger" @click="deleteEntry(entry.id)">Удалить</button>
              </div></td>
            </tr>
            <tr v-if="!timeRows.length"><td colspan="4">Сохранённых записей пока нет.</td></tr>
          </tbody>
        </table>
        <form id="manual-entry" novalidate class="spaced-section" @submit.prevent="saveEntry">
          <h2>{{ entryDraft.id ? 'Редактирование записи времени' : 'Ручная запись времени' }}</h2>
          <div class="form-grid time-fields">
            <label>Дата<input v-model="entryDraft.date" type="date"></label>
            <label>Начало<input v-model="entryDraft.start" type="time"></label>
            <label>Конец<input v-model="entryDraft.end" type="time"></label>
            <label v-if="entryDraft.endDate" class="wide">Дата окончания<input v-model="entryDraft.endDate" type="date"></label>
          </div>
          <p v-if="feedback?.place === 'entry'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
          <div class="actions even gap-top">
            <button class="primary" :disabled="!canRecord && !entryDraft.id">{{ entryDraft.id ? 'Сохранить запись' : 'Добавить ручную запись' }}</button>
            <button type="button" @click="entryDraft = blankEntry(); feedback = null">Отменить ввод</button>
          </div>
        </form>
        <p class="muted gap-top">Сохранённые записи входят в фактическое время задачи.</p>
      </template>

      <template v-else-if="route === 'members' && isAdmin">
        <table class="sheet responsive-sheet">
          <caption>Участники команды</caption>
          <thead><tr><th scope="col">Участник</th><th scope="col">Email</th><th scope="col">Роль</th><th scope="col">Действие</th></tr></thead>
          <tbody>
            <tr v-for="person in roleRows" :key="person.id">
              <th scope="row">{{ person.name }}</th>
              <td data-label="Email" class="email-cell">{{ person.email || '—' }}</td>
              <td data-label="Роль">
                <select v-if="editingPerson === person.id" v-model="editedRole" :aria-label="'Роль участника ' + person.name">
                  <option v-for="(label, key) in roles" :key="key" :value="key">{{ label }}</option>
                </select>
                <template v-else>{{ roles[person.role] }}</template>
              </td>
              <td data-label="Действие"><div class="actions row-actions">
                <template v-if="editingPerson === person.id">
                  <button class="text-button" @click="saveRole(person.id)">Сохранить роль</button>
                  <button class="text-button" @click="editingPerson = ''; feedback = null">Отменить смену роли</button>
                </template>
                <button v-else class="text-button" @click="editingPerson = person.id; editedRole = person.role">Изменить роль</button>
              </div></td>
            </tr>
          </tbody>
        </table>
        <button v-if="state.people.length > 2" class="text-button gap-small" @click="showAllRoles = !showAllRoles">
          {{ showAllRoles ? 'Свернуть список' : 'Показать всех участников' }}
        </button>
        <p v-if="feedback?.place === 'members'" class="message error gap-small" role="alert" tabindex="-1">{{ feedback.text }}</p>
        <form class="spaced-section invite-form" novalidate @submit.prevent="addInvite">
          <h2 class="wide">Новое приглашение</h2>
          <label class="wide">Email приглашённого<input v-model="invite.email" type="email" placeholder="new@example.test"></label>
          <label>Роль приглашённого
            <select v-model="invite.role" aria-label="Роль приглашённого">
              <option v-for="(label, key) in roles" :key="key" :value="key">{{ label }}</option>
            </select>
          </label>
          <button class="primary at-bottom">Создать приглашение</button>
          <p v-if="feedback?.place === 'invite'" class="message error wide" role="alert" tabindex="-1">{{ feedback.text }}</p>
        </form>
        <table class="sheet responsive-sheet gap-top">
          <caption>Приглашения</caption>
          <thead><tr><th scope="col">Email</th><th scope="col">Роль</th><th scope="col">Статус</th><th scope="col">Действие</th></tr></thead>
          <tbody>
            <tr v-for="item in state.invitations" :key="item.id">
              <th scope="row" class="email-cell">{{ item.email }}</th>
              <td data-label="Роль">{{ roles[item.role] }}</td>
              <td data-label="Статус">{{ item.status }}</td>
              <td data-label="Действие"><button v-if="item.status === 'Ожидает принятия'" class="text-button" @click="acceptInvite(item.id)">Принять в демо</button><span v-else>—</span></td>
            </tr>
            <tr v-if="!state.invitations.length"><td colspan="4">Приглашений пока нет.</td></tr>
          </tbody>
        </table>
        <p class="muted gap-small">В демо принятие приглашения добавляет участника в список.</p>
      </template>
    </main>
  </div>
</template>
