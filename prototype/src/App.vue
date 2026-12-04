<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import CapacitySummary from './CapacitySummary.vue';
import DayLoadTable from './DayLoadTable.vue';
import PlanComparison from './PlanComparison.vue';
import { allPages, api, endpoint } from './api.mjs';
import { clock, clone, dates, metrics, minute, shift, uid, validDate, weekday, weekOf } from './domain.mjs';
import { dateLabel, format, hours, loadLabel, priorities, roles, shortWeekdays, statuses, weekdays } from './presentation.mjs';
import { calendarDate, changePayload, codeOf, compareRows, fromChange, fromEntry, fromTask, hoursFromLoad, priority,
  range, scheduleFrom, schedulePayload, status, taskPayload, taskRef, toInstant, wallClock } from './records.mjs';

const emptyWorkspace = () => ({ people: [], tasks: [], invitations: [], changes: [], schedule: scheduleFrom([]),
  capacities: {}, entries: [], timer: null, revision: 0 });
const state = ref(emptyWorkspace());
const session = ref(null);
const actorId = computed(() => session.value?.member_id ?? '');
const isManager = computed(() => session.value?.role_codes.includes('manager'));
const isAdmin = computed(() => session.value?.role_codes.includes('admin'));
const canWork = computed(() => isManager.value || session.value?.role_codes.includes('employee'));
const role = computed(() => session.value?.role_codes.map(code => roles[code]).join(', ') || '');
const timeZone = computed(() => session.value?.team?.timezone || 'Europe/Samara');
const actor = computed(() => session.value ? { ...session.value.user, id: actorId.value } : null);
const workingPeople = computed(() => state.value.people.filter(person => person.role_codes.some(code => code !== 'admin')));
const who = id => state.value.people.find(person => person.id === id)?.name || 'Участник';
const route = ref('week');
const week = ref(weekOf(calendarDate(Date.now(), timeZone.value)));
const days = computed(() => dates(week.value));
const weekLabel = computed(() => dateLabel(days.value[0]) + ' — ' + dateLabel(days.value[6]));
const menu = ref(false);
const busy = ref(false);
const loadingSession = ref(true);
const feedback = ref(null);
const notice = ref('');
const now = ref(Date.now());
const clockTimer = setInterval(() => { now.value = Date.now(); }, 1000);
onUnmounted(() => clearInterval(clockTimer));

const navigation = computed(() => {
  const links = canWork.value ? [['week', 'План недели'], ['schedule', 'Мой график'], ['tasks', 'Задачи'], ['time', 'Учёт времени']] : [];
  if (isManager.value) links.push(['team', 'Команда']);
  if (isAdmin.value) links.push(['members', 'Участники']);
  return links;
});
const navRoute = computed(() => ({ 'schedule-template': 'schedule', task: 'tasks', estimate: 'tasks', correction: 'team' })[route.value] || route.value);
const heading = computed(() => ({
  week: 'Мой план недели', schedule: 'Мой график', 'schedule-template': 'Недельный шаблон', tasks: 'Задачи',
  task: creatingTask.value ? 'Новая задача' : 'Задача ' + taskRef(taskDraft.value?.id),
  estimate: 'Оценка трудоёмкости с ИИ', team: 'Загрузка команды', correction: 'Корректировка плана',
  time: 'Учёт времени', members: 'Участники и роли',
})[route.value]);

function go(screen) {
  feedback.value = null;
  route.value = screen;
  menu.value = false;
}

async function run(action, place = 'page') {
  if (busy.value) return;
  busy.value = true;
  feedback.value = null;
  notice.value = '';
  try {
    await action();
  } catch (error) {
    if (error.status === 401 && session.value) {
      session.value = null;
      state.value = emptyWorkspace();
      place = 'login';
    }
    if (error.status === 429) lockUntil.value = Date.now() + error.retryAfter * 1000;
    if (error.code === 'stale_plan') {
      schedulePreview.value = changePreview.value = taskPreview.value = proposal.value = null;
      await refresh().catch(() => {});
    }
    feedback.value = { place, text: error.message };
  } finally {
    busy.value = false;
  }
}
watch(feedback, async error => {
  if (error) {
    await nextTick();
    document.querySelector('[role="alert"]')?.focus();
  }
});

const credentials = ref({ email: '', password: '' });
const lockUntil = ref(0);
const lockMinutes = computed(() => Math.max(0, Math.ceil((lockUntil.value - now.value) / 60000)));
watch(() => credentials.value.email, () => { lockUntil.value = 0; });
const inviteToken = ref(new URLSearchParams(location.hash.slice(1)).get('invite') || '');
const activeInvite = computed(() => !!inviteToken.value);

async function applySession(profile) {
  session.value = profile;
  state.value = emptyWorkspace();
  taskDraft.value = taskPreview.value = estimate.value = proposal.value = null;
  week.value = weekOf(calendarDate(Date.now(), timeZone.value));
  dayDetail.value = '';
  clearDateChange();
  timeTask.value = '';
  timerKeys.start = timerKeys.stop = null;
  filters.value = blankFilters();
  filteredTasks.value = [];
  ++filterRequest;
  go(canWork.value ? 'week' : 'members');
  if (profile.team) {
    try {
      await refresh();
      const overloaded = teamRows.value.find(person => person.load.dailyDeficit > 0);
      selectMember(overloaded?.id || actorId.value);
    } catch (error) {
      feedback.value = { place: 'page', text: error.message };
    }
  }
}

function signIn() {
  return run(async () => {
    const email = credentials.value.email.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !credentials.value.password) {
      throw new Error('Укажите email и пароль.');
    }
    const profile = await api('/session', { method: 'POST', body: { email, password: credentials.value.password } });
    credentials.value.password = '';
    await applySession(profile);
  }, 'login');
}

function signOut() {
  return run(async () => {
    await api('/session', { method: 'DELETE' });
    session.value = null;
    state.value = emptyWorkspace();
    taskDraft.value = taskPreview.value = estimate.value = proposal.value = null;
    inviteLink.value = '';
    go('week');
  });
}

function switchTeam(event) {
  const team_id = event.target.value;
  return run(async () => {
    const profile = await api('/session', { method: 'PATCH', body: { team_id } });
    await applySession(profile);
  });
}

function dismissInvitation() {
  inviteToken.value = '';
  history.replaceState(null, '', location.pathname + location.search);
}

function acceptInvitation() {
  return run(async () => {
    const profile = await api('/invitations/accept', { method: 'POST', body: { token: inviteToken.value } });
    dismissInvitation();
    await applySession(profile);
    notice.value = 'Приглашение принято.';
  });
}

onMounted(async () => {
  try {
    await applySession(await api('/session'));
  } catch (error) {
    if (error.status !== 401) feedback.value = { place: 'login', text: error.message };
  } finally {
    loadingSession.value = false;
  }
});

async function fetchWorkspace(selectedWeek) {
  const lookup = range(selectedWeek);
  const scope = session.value;
  const [members, tasks, schedule, changes, capacity, active, invites] = await Promise.all([
    api('/members'),
    canWork.value ? allPages('/tasks') : null,
    canWork.value ? api('/me/schedule') : null,
    canWork.value ? api(endpoint('/me/date-changes', lookup)) : null,
    canWork.value ? api(endpoint(isManager.value ? '/team/capacity' : '/capacity', lookup)) : null,
    canWork.value ? api('/timers/active') : null,
    isAdmin.value ? allPages('/invitations') : null,
  ]);
  if (scope !== session.value) return null;
  if (capacity && ![tasks.revision, schedule.revision, changes.revision].every(revision => revision === capacity.revision)) return null;
  const values = capacity ? capacity.members ?? [capacity] : [];
  return {
    ...state.value, people: members.data, tasks: tasks?.data.map(fromTask) || [],
    schedule: scheduleFrom(schedule?.intervals || []), changes: changes?.changes.map(fromChange) || [],
    capacities: Object.fromEntries(values.map(member => [member.member_id, member])),
    timer: active?.timer ? { id: active.timer.id, taskId: active.timer.task_id, startedAt: Date.parse(active.timer.started_at) } : null,
    invitations: invites?.data.map(item => ({ ...item, status: item.accepted_at ? 'Принято'
      : Date.parse(item.expires_at) < Date.now() ? 'Истекло' : 'Ожидает принятия' })) || [],
    revision: capacity?.revision ?? 0,
  };
}

async function refresh(selectedWeek = week.value) {
  const data = await fetchWorkspace(selectedWeek) || await fetchWorkspace(selectedWeek);
  if (!data) throw new Error('План меняется. Обновите сводку и повторите действие.');
  state.value = data;
  week.value = selectedWeek;
  if (route.value === 'time') await refreshTime();
  if (route.value === 'tasks') await loadFiltered();
}

async function afterWrite(message) {
  notice.value = message;
  try {
    await refresh();
  } catch {
    feedback.value = { place: 'page', text: 'Изменение принято сервером. Обновите данные для просмотра результата.' };
  }
}

const daily = (member, date) => state.value.capacities[member]?.days.find(row => row.date === date);
const summaryOf = member => {
  const value = state.value.capacities[member]?.total;
  return value ? { ...hoursFromLoad(value), dailyDeficit: value.daily_deficit_minutes / 60 } : { ...metrics(0, 0), dailyDeficit: 0 };
};
const summary = computed(() => summaryOf(actorId.value));
const dayDetail = ref('');
const weekRows = computed(() => makeDayRows(actorId.value));
const detailTasks = computed(() => tasksFor(actorId.value, dayDetail.value));
const selectedDayRow = computed(() => weekRows.value.find(row => row.date === dayDetail.value));

function makeDayRows(personId) {
  return days.value.map((date, index) => {
    const value = daily(personId, date);
    return { date, short: shortWeekdays[index], label: dateLabel(date), load: value ? hoursFromLoad(value) : metrics(0, 0) };
  });
}
function tasksFor(personId, date) {
  return state.value.tasks.filter(task => task.personId === personId && task.plan[date] > 0);
}
function moveWeek(increment) {
  return run(async () => {
    await refresh(shift(week.value, increment * 7));
    dayDetail.value = '';
    teamDay.value = overloadedDays.value[0]?.date || week.value;
    clearDateChange();
    entryDraft.value = blankEntry();
  });
}
function showDay(date) {
  dayDetail.value = date;
  nextTick(() => document.querySelector('#day-detail')?.scrollIntoView({ block: 'nearest' }));
}

const scheduleDraft = ref([]);
const editingDay = ref(-1);
const schedulePreview = ref(null);
const scheduleRows = computed(() => days.value.map((date, index) => {
  const row = daily(actorId.value, date);
  return { date, weekday: weekdays[index], short: shortWeekdays[index],
    intervals: row?.intervals || [], hours: (row?.available_minutes || 0) / 60 };
}));
const selectedScheduleDate = ref('');
const changePreview = ref(null);
const changeDraft = ref(null);
const selectedScheduleRow = computed(() => scheduleRows.value.find(row => row.date === selectedScheduleDate.value));
const changesForDate = computed(() => state.value.changes.filter(change => change.date === selectedScheduleDate.value));
const changeTasks = computed(() => state.value.tasks.filter(task => task.personId === actorId.value));
const scheduleTotals = computed(() => schedulePreview.value ? [schedulePair(schedulePreview.value, 'Неделя')] : []);
const changeMetrics = computed(() => {
  const preview = changePreview.value;
  if (!preview) return null;
  const date = selectedScheduleDate.value;
  const before = preview.before.days.find(row => row.date === date);
  const after = preview.after.days.find(row => row.date === date);
  return [{ label: dateLabel(date), before: hoursFromLoad(before), after: hoursFromLoad(after) },
    schedulePair(preview, 'Неделя выбранной даты')];
});

function schedulePair(preview, label) {
  return { label, before: hoursFromLoad(preview.before.total), after: hoursFromLoad(preview.after.total) };
}
function openScheduleTemplate() {
  clearDateChange();
  scheduleDraft.value = state.value.schedule.map(rows => rows.map(([start, end]) => ({ start: clock(start), end: clock(end) })));
  schedulePreview.value = null;
  editingDay.value = -1;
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
  return intervals.reduce((total, row) => total + Math.max(0, minute(row.end) - minute(row.start) || 0) / 60, 0);
}

watch(scheduleDraft, () => { schedulePreview.value = null; }, { deep: true });
watch(changeDraft, () => { changePreview.value = null; }, { deep: true });
function previewSchedule() {
  return run(async () => {
    const intervals = schedulePayload(scheduleDraft.value);
    const preview = await api('/me/schedule/preview', { method: 'POST', body: {
      operation: 'template', intervals, expected_revision: state.value.revision, ...range(week.value),
    } });
    if (JSON.stringify(intervals) === JSON.stringify(schedulePayload(scheduleDraft.value))) schedulePreview.value = preview;
  }, 'schedule');
}
function saveSchedule() {
  return run(async () => {
    if (!schedulePreview.value) return;
    await api('/me/schedule', { method: 'PUT', body: { intervals: schedulePayload(scheduleDraft.value),
      expected_revision: schedulePreview.value.revision } });
    schedulePreview.value = null;
    openSchedule();
    await afterWrite('Недельный шаблон сохранён.');
  }, 'schedule');
}
function previewChange() {
  return run(async () => {
    const id = changeDraft.value.id;
    const date = selectedScheduleDate.value;
    const change = changePayload(changeDraft.value, date);
    const preview = await api('/me/schedule/preview', { method: 'POST', body: {
      operation: id ? 'update' : 'create', ...(id ? { change_id: id } : {}),
      change, expected_revision: state.value.revision, ...range(weekOf(date)),
    } });
    if (id === changeDraft.value?.id && date === selectedScheduleDate.value
      && JSON.stringify(changePayload(changeDraft.value, date)) === JSON.stringify(change)) changePreview.value = preview;
  }, 'change');
}
function saveChange() {
  return run(async () => {
    if (!changePreview.value) return;
    const id = changeDraft.value.id;
    const change = changePayload(changeDraft.value, selectedScheduleDate.value);
    await api('/me/date-changes' + (id ? '/' + id : ''), { method: id ? 'PATCH' : 'POST',
      body: { ...change, expected_revision: changePreview.value.revision } });
    closeDateChange();
    await afterWrite('Изменение на дату сохранено. Загрузка пересчитана.');
  }, 'change');
}
function cancelChange() {
  if (!changesForDate.value.length) return closeDateChange();
  changeDraft.value = null;
  changePreview.value = null;
  feedback.value = null;
  nextTick(() => document.getElementById('change-title')?.focus());
}
function editChange(change) {
  changeDraft.value = change ? { id: change.id, kind: change.kind, taskId: change.taskId || '', fullDay: change.fullDay,
    start: clock(change.start ?? 0), end: clock(change.end ?? 1440) } : blankChange();
  feedback.value = null;
  nextTick(() => document.getElementById('change-form-title')?.focus());
}
function changeInterval(change) {
  return change.kind === 'absence' && change.fullDay ? 'Весь день' : clock(change.start) + '–' + clock(change.end);
}
function deleteChange(id) {
  return run(async () => {
    await api('/me/date-changes/' + id, { method: 'DELETE', body: { expected_revision: state.value.revision } });
    if (changeDraft.value?.id === id) changeDraft.value = null;
    changePreview.value = null;
    await afterWrite('Изменение на дату удалено. Загрузка пересчитана.');
  }, 'change');
}

const visibleTasks = computed(() => state.value.tasks);
const blankFilters = () => ({ status: '', priority: '', due: '', personId: '' });
const filters = ref(blankFilters());
const filteredTasks = ref([]);
const tasksPage = ref(1);
const tasksLastPage = ref(1);
let filterRequest = 0;
async function loadFiltered(page = tasksPage.value) {
  const request = ++filterRequest;
  const filter = filters.value;
  const listing = await api(endpoint('/tasks', {
    status_code: codeOf(status, filter.status), priority_code: codeOf(priority, filter.priority),
    due_date: filter.due, assignee_id: filter.personId, page,
  }));
  if (request === filterRequest && route.value === 'tasks') {
    filteredTasks.value = listing.data.map(fromTask);
    tasksPage.value = listing.current_page;
    tasksLastPage.value = listing.last_page;
  }
}
watch(filters, () => {
  if (route.value === 'tasks') loadFiltered(1).catch(error => { feedback.value = { place: 'page', text: error.message }; });
}, { deep: true });
function changeTasksPage(increment) {
  return run(() => loadFiltered(tasksPage.value + increment));
}

const taskDraft = ref(null);
const taskReturn = ref('tasks');
const newPlanDate = ref('');
const creatingTask = ref(false);
const taskPreview = ref(null);
const estimate = ref(null);
const aiPending = ref(false);
const existingTask = computed(() => state.value.tasks.find(task => task.id === taskDraft.value?.id));
const taskDays = computed(() => {
  const task = taskDraft.value;
  if (!task) return [];
  return [...new Set([...days.value.filter(date => date <= task.due), ...Object.keys(task.plan)])].sort();
});
const plannedHours = computed(() => Object.values(taskDraft.value?.plan || {}).reduce((sum, value) => sum + (Number(value) || 0), 0));

const deadlineCapacity = ref(null);
const deadlineError = ref('');
const deadlineBusy = ref(false);
let deadlineRequest = 0;
const deadlineLimit = computed(() => taskDraft.value?.due && validDate(taskDraft.value.due)
  && taskDraft.value.due > shift(week.value, 366));
const comparison = computed(() => taskPreview.value ? compareRows(taskPreview.value.affected) : []);
const liveTaskPlan = computed(() => {
  const task = taskDraft.value;
  if (!task) return null;
  const prior = existingTask.value?.personId === task.personId ? existingTask.value.plan : {};
  const person = state.value.capacities[task.personId];
  if (!person) return null;
  const desired = date => Number(task.plan[date]) || 0;
  const after = row => metrics(row.available_minutes / 60, row.planned_minutes / 60 - (prior[row.date] || 0) + desired(row.date));
  const baseline = hoursFromLoad(person.total);
  const oldWeek = days.value.reduce((sum, date) => sum + (prior[date] || 0), 0);
  const newWeek = days.value.reduce((sum, date) => sum + desired(date), 0);
  const total = metrics(baseline.capacity, baseline.plan - oldWeek + newWeek);
  const share = metrics(total.capacity, newWeek);
  const byDate = deadlineCapacity.value?.days || person.days;
  const planDays = byDate.map(row => ({ date: row.date, before: hoursFromLoad(row), load: after(row),
    share: metrics(row.available_minutes / 60, desired(row.date)) }));
  const throughDeadline = planDays.filter(row => row.date >= week.value && row.date <= task.due);
  const toDeadline = deadlineCapacity.value && throughDeadline.length ? {
    before: throughDeadline.reduce((sum, row) => sum + row.before.remaining, 0),
    after: throughDeadline.reduce((sum, row) => sum + row.load.remaining, 0),
  } : null;
  return { total, share, toDeadline, planDays };
});

watch(() => [taskDraft.value?.personId, taskDraft.value?.due, week.value, state.value.revision], async ([person, due, from]) => {
  const request = ++deadlineRequest;
  deadlineCapacity.value = null;
  deadlineError.value = '';
  deadlineBusy.value = false;
  if (!person || !validDate(due) || due < from || deadlineLimit.value) return;
  deadlineBusy.value = true;
  try {
    const data = await api(endpoint('/capacity', { member_id: person, from, to: due }));
    if (request === deadlineRequest) deadlineCapacity.value = data;
  } catch (error) {
    if (request === deadlineRequest) deadlineError.value = error.message;
  } finally {
    if (request === deadlineRequest) deadlineBusy.value = false;
  }
});
watch(taskDraft, () => { taskPreview.value = null; }, { deep: true });

function openTask(task = null, returnTo = 'tasks') {
  return run(async () => {
    const latest = task ? fromTask(await api('/tasks/' + task.id)) : null;
    if (latest) state.value.tasks = state.value.tasks.map(item => item.id === latest.id ? latest : item);
    taskReturn.value = returnTo;
    creatingTask.value = !latest;
    taskDraft.value = latest ? clone(latest) : {
      id: '', title: '', description: '', estimate: 5, due: days.value[4], priority: 'Средний',
      status: 'Запланирована', personId: actorId.value, plan: Object.fromEntries(days.value.slice(0, 5).map(date => [date, 1])),
    };
    taskPreview.value = estimate.value = null;
    newPlanDate.value = '';
    go('task');
  });
}
function cancelTask() {
  taskDraft.value = taskPreview.value = estimate.value = null;
  go(taskReturn.value);
}
function addPlanDate() {
  return run(() => {
    if (!validDate(newPlanDate.value)) throw new Error('Выберите день для планирования.');
    if (newPlanDate.value > taskDraft.value.due) throw new Error('Выберите день не позже срока задачи.');
    taskDraft.value.plan[newPlanDate.value] ??= 0;
    newPlanDate.value = '';
  }, 'task');
}
function previewTask() {
  return run(async () => {
    const payload = taskPayload(taskDraft.value);
    const id = taskDraft.value.id;
    const preview = await api('/plan/preview', { method: 'POST', body: {
      ...payload, ...(id ? { task_id: id } : {}), ...!deadlineLimit.value && { from: week.value },
      expected_revision: state.value.revision,
    } });
    if (taskDraft.value?.id === id && JSON.stringify(payload) === JSON.stringify(taskPayload(taskDraft.value))) {
      taskPreview.value = preview;
    }
  }, 'task');
}
function saveTask() {
  return run(async () => {
    if (!taskPreview.value?.allowed) return;
    const id = taskDraft.value.id;
    await api('/tasks' + (id ? '/' + id : ''), { method: id ? 'PATCH' : 'POST',
      body: { ...taskPayload(taskDraft.value), expected_revision: taskPreview.value.base_revision } });
    if (taskReturn.value === 'correction') {
      proposal.value = null;
      taskReturn.value = 'team';
    }
    cancelTask();
    await afterWrite('Задача сохранена. Загрузка пересчитана.');
  }, 'task');
}
function showEstimate() {
  if (!taskDraft.value.description.trim()) {
    feedback.value = { place: 'task', text: 'Добавьте описание задачи для расчёта оценки.' };
    return;
  }
  go('estimate');
  requestEstimate();
}
async function requestEstimate() {
  if (aiPending.value) return;
  const draft = taskDraft.value;
  estimate.value = null;
  feedback.value = null;
  aiPending.value = true;
  try {
    const result = await api('/ai/estimates', { method: 'POST',
      body: { description: draft.description, ...(draft.id ? { task_id: draft.id } : {}) } });
    if (route.value === 'estimate' && taskDraft.value === draft) {
      estimate.value = { min: result.min_minutes / 60, max: result.max_minutes / 60,
        chosen: Math.round((result.min_minutes + result.max_minutes) / 30) / 4,
        history: result.history_used, explanation: result.explanation };
    }
  } catch (error) {
    if (route.value === 'estimate' && taskDraft.value === draft) feedback.value = { place: 'estimate', text: error.message };
  } finally {
    aiPending.value = false;
  }
}
function takeEstimate() {
  return run(() => {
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

const teamPerson = ref('');
const teamDay = ref(week.value);
const showAllMembers = ref(false);
const showAllDays = ref(false);
const teamRows = computed(() => workingPeople.value.map(person => ({ ...person, load: summaryOf(person.id) })));
const shownPeople = computed(() => showAllMembers.value ? teamRows.value
  : teamRows.value.filter(person => person.load.plan > 0 || person.id === teamPerson.value));
const teamDays = computed(() => makeDayRows(teamPerson.value));
const overloadedDays = computed(() => teamDays.value.filter(row => row.load.deficit > 0));
const shownTeamDays = computed(() => showAllDays.value || !overloadedDays.value.length ? teamDays.value : overloadedDays.value);
const teamDayTasks = computed(() => tasksFor(teamPerson.value, teamDay.value));
const proposalTaskId = ref('');
const proposal = ref(null);
const proposalTask = computed(() => teamDayTasks.value.find(item => item.id === proposalTaskId.value));
const proposalCheck = computed(() => {
  const result = proposal.value?.validation;
  if (!result) return null;
  return { allowed: result.allowed, rows: compareRows(result.affected), reason: result.reason ||
    (result.allowed ? 'Изменение не увеличивает дефицит затронутых дней.' : 'Вариант отклонён.') };
});
const largerDeficit = computed(() => proposalCheck.value?.rows.find(row => row.after.deficit > row.before.deficit));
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
  return run(async () => {
    proposal.value = null;
    aiPending.value = true;
    try {
      proposal.value = await api('/ai/plans', { method: 'POST', body: { kind,
        task_id: proposalTaskId.value, date: teamDay.value, expected_revision: state.value.revision } });
    } finally {
      aiPending.value = false;
    }
  }, 'correction');
}
function confirmProposal() {
  return run(async () => {
    if (!proposalCheck.value?.allowed) return;
    await api('/ai/proposals/' + proposal.value.id + '/confirm', {
      method: 'POST', body: { expected_revision: proposal.value.base_revision, confirmed: true },
    });
    proposal.value = null;
    go('team');
    await afterWrite('Изменение подтверждено. Загрузка участников пересчитана.');
  }, 'correction');
}

const timeTask = ref('');
const activeTimer = computed(() => state.value.timer);
const timeChoices = computed(() => {
  const known = new Map(visibleTasks.value.map(task => [task.id, task]));
  const recorded = [activeTimer.value?.taskId, ...state.value.entries.map(entry => entry.taskId)];
  for (const id of recorded.filter(Boolean)) {
    if (!known.has(id)) known.set(id, { id, title: 'История учёта времени' });
  }
  return [...known.values()];
});
const currentTimeTask = computed(() => visibleTasks.value.find(task => task.id === timeTask.value));
const canRecord = computed(() => !!currentTimeTask.value);
const entryDraft = ref(blankEntry());
const timeRows = computed(() => state.value.entries.filter(entry => entry.taskId === timeTask.value)
  .sort((a, b) => a.start - b.start));
const elapsed = computed(() => activeTimer.value ? Math.max(0, Math.floor((now.value - activeTimer.value.startedAt) / 1000)) : 0);
const elapsedText = computed(() => [Math.floor(elapsed.value / 3600), Math.floor(elapsed.value / 60) % 60, elapsed.value % 60]
  .map(unit => String(unit).padStart(2, '0')).join(':'));
const timerKeys = { start: null, stop: null };
const localDate = value => calendarDate(value, timeZone.value);
const localTime = value => wallClock(value, timeZone.value, true);
const facts = task => task.actualHours;
function blankEntry() {
  return { id: '', date: shift(week.value, 4), start: '13:00', end: '14:00', endDate: '' };
}
async function refreshTime(taskId = timeTask.value) {
  state.value.entries = (await allPages('/time-entries')).data.map(fromEntry);
  timeTask.value = activeTimer.value?.taskId || (timeChoices.value.some(task => task.id === taskId) && taskId)
    || timeChoices.value.find(task => task.personId === actorId.value)?.id || timeChoices.value[0]?.id || '';
}
function openTime(taskId) {
  return run(async () => {
    entryDraft.value = blankEntry();
    go('time');
    await refreshTime(taskId);
  });
}
function beginTimer() {
  return run(async () => {
    if (!canRecord.value || activeTimer.value) return;
    if (timerKeys.start?.id !== timeTask.value) timerKeys.start = { id: timeTask.value, key: uid() };
    const timer = await api('/timers', { method: 'POST', body: { task_id: timeTask.value }, key: timerKeys.start.key });
    timerKeys.start = null;
    const startedAt = Date.parse(timer.started_at);
    state.value.timer = { id: timer.id, taskId: timer.task_id, startedAt };
    now.value = Date.now();
  }, 'timer');
}
function endTimer() {
  return run(async () => {
    const id = activeTimer.value?.id;
    if (!id) return;
    if (timerKeys.stop?.id !== id) timerKeys.stop = { id, key: uid() };
    await api('/timers/' + id + '/stop', { method: 'POST', key: timerKeys.stop.key });
    state.value.timer = timerKeys.stop = null;
    await afterWrite('Таймер остановлен. Запись сохранена.');
  }, 'timer');
}
function saveEntry() {
  return run(async () => {
    const form = entryDraft.value;
    const endDate = form.endDate || form.date;
    const start_at = toInstant(form.date, form.start, timeZone.value);
    const end_at = toInstant(endDate, form.end, timeZone.value);
    await api('/time-entries' + (form.id ? '/' + form.id : ''), { method: form.id ? 'PATCH' : 'POST',
      body: { start_at, end_at, ...(!form.id ? { task_id: timeTask.value } : {}) } });
    entryDraft.value = blankEntry();
    await afterWrite('Запись сохранена. Факт пересчитан.');
  }, 'entry');
}
function editEntry(entry) {
  const date = localDate(entry.start);
  const endDate = localDate(entry.end);
  entryDraft.value = { id: entry.id, date, start: wallClock(entry.start, timeZone.value), end: wallClock(entry.end, timeZone.value),
    endDate: date === endDate ? '' : endDate };
  nextTick(() => document.querySelector('#manual-entry')?.scrollIntoView({ block: 'nearest' }));
}
function deleteEntry(id) {
  return run(async () => {
    await api('/time-entries/' + id, { method: 'DELETE' });
    if (entryDraft.value.id === id) entryDraft.value = blankEntry();
    await afterWrite('Запись удалена. Факт пересчитан.');
  }, 'entry');
}

const invite = ref({ email: '', role: 'employee' });
const inviteLink = ref('');
const showAllRoles = ref(false);
const roleRows = computed(() => showAllRoles.value ? state.value.people : state.value.people.slice(0, 2));
const editingPerson = ref('');
const editedRoles = ref([]);
function addInvite() {
  return run(async () => {
    const item = await api('/invitations', { method: 'POST', body: { email: invite.value.email.trim(), role_codes: [invite.value.role] } });
    inviteLink.value = location.origin + '/#invite=' + item.token;
    invite.value.email = '';
    await afterWrite('Приглашение создано.');
  }, 'invite');
}
function saveRole(id) {
  return run(async () => {
    await api('/members/' + id + '/roles', { method: 'PATCH', body: { role_codes: editedRoles.value } });
    editingPerson.value = '';
    if (id === actorId.value) {
      await applySession(await api('/session'));
      notice.value = 'Роли участника обновлены.';
    } else {
      await afterWrite('Роли участника обновлены.');
    }
  }, 'members');
}

function navigate(screen) {
  if (busy.value) return;
  notice.value = '';
  if (screen === 'schedule') return openSchedule();
  if (screen === 'time') return openTime();
  if (screen === 'team') {
    const selected = workingPeople.value.some(person => person.id === teamPerson.value);
    selectMember(selected ? teamPerson.value : actorId.value);
    showAllDays.value = false;
  }
  go(screen);
  if (screen === 'tasks') return run(() => loadFiltered(1));
}
function reload() {
  return run(async () => {
    const profile = await api('/session');
    if (profile.member_id !== session.value.member_id || profile.role_codes.slice().sort().join() !== session.value.role_codes.slice().sort().join()) {
      await applySession(profile);
    } else {
      await refresh();
    }
  });
}
</script>
<template>
  <header class="topbar">
    <div class="brand-group">
      <button v-if="role && !activeInvite" type="button" class="menu-button" aria-label="Меню" aria-controls="chronos-navigation" :aria-expanded="menu" @click="menu = !menu">
        <span aria-hidden="true">☰</span>
      </button>
      <span class="brand">Chronos</span>
    </div>
    <div v-if="session" class="session">
      <span v-if="actor.name !== role" class="session-person">{{ actor.name }}</span>
      <span v-if="role">{{ role }}</span>
      <select v-if="session.teams.length > 1" :value="session.team?.id" aria-label="Текущая команда" :disabled="busy" @change="switchTeam">
        <option v-for="team in session.teams" :key="team.id" :value="team.id">{{ team.name }}</option>
      </select>
      <button class="text-button logout" aria-label="Выход" @click="signOut">Выход</button>
    </div>
    <span v-else class="header-note">Доступ по email</span>
  </header>

  <main v-if="loadingSession" class="login-layout"><p role="status">Проверяем сессию…</p></main>
  <main v-else-if="!session" class="login-layout">
    <h1 class="screen-title">Вход в рабочую область</h1>
    <form class="login-card" novalidate @submit.prevent="signIn">
      <h2>Учётные данные</h2>
      <label>Email
        <input v-model="credentials.email" type="email" autocomplete="username" placeholder="vladimir@chronos.test">
      </label>
      <label>Пароль
        <input v-model="credentials.password" type="password" autocomplete="current-password">
      </label>
      <button class="primary" :disabled="lockMinutes > 0 || busy">Войти</button>
      <p v-if="feedback?.place === 'login'" class="message error" role="alert" tabindex="-1">{{ feedback.text }}</p>
      <p v-if="lockMinutes" class="text-danger" role="status">До следующей попытки: {{ lockMinutes }} мин.</p>
      <p v-if="notice" class="message" role="status">{{ notice }}</p>
      <p class="muted login-help">Разделы откроются по роли учётной записи.<br>После пяти ошибок вход блокируется на 15 минут.</p>
    </form>
  </main>

  <main v-else-if="activeInvite || !role" class="login-layout">
    <h1 class="screen-title">{{ activeInvite ? 'Приглашение в команду' : 'Рабочая область' }}</h1>
    <div class="login-card">
      <template v-if="activeInvite">
        <p>Приглашение можно принять с учётной записи, указанной администратором.</p>
        <button class="primary" :disabled="busy" @click="acceptInvitation">Принять приглашение</button>
        <button v-if="role" :disabled="busy" @click="dismissInvitation">Вернуться к рабочей области</button>
      </template>
      <p v-else>Для работы в Chronos нужна ссылка-приглашение от администратора команды.</p>
      <p v-if="feedback" class="message error" role="alert" tabindex="-1">{{ feedback.text }}</p>
    </div>
  </main>

  <div v-else class="workspace" :class="{ 'menu-open': menu }">
    <aside id="chronos-navigation" class="sidebar">
      <nav aria-label="Основная навигация">
        <button v-for="[screen, label] in navigation" :key="screen" :class="{ active: navRoute === screen }"
          :aria-current="navRoute === screen ? 'page' : undefined" @click="navigate(screen)">{{ label }}</button>
      </nav>
      <button type="button" class="text-button reload-link" :disabled="busy" @click="reload">Обновить данные</button>
    </aside>

    <main class="main-area" :data-screen="route" :aria-busy="busy">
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
              <th scope="row"><button class="text-button" @click="openTask(task, 'week')">{{ taskRef(task.id) }} · {{ task.title }}</button></th>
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
                <td data-label="Связанная задача">{{ change.taskId ? taskRef(change.taskId) : 'Без привязки' }}</td>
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
                    {{ taskRef(changeDraft.taskId) }} · ранее связанная
                  </option>
                  <option v-for="task in changeTasks" :key="task.id" :value="task.id">{{ taskRef(task.id) }} · {{ task.title }}</option>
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
              <th scope="row"><button class="text-button" @click="openTask(task)">{{ taskRef(task.id) }} · {{ task.title }}</button></th>
              <td data-label="Исполнитель">{{ who(task.personId) }}</td>
              <td data-label="Срок">{{ dateLabel(task.due) }}</td>
              <td data-label="Оценка / факт">{{ format(task.estimate) }} / {{ hours(facts(task)) }}</td>
              <td data-label="Приоритет">{{ task.priority || '—' }}</td>
              <td data-label="Статус">{{ task.status }}</td>
            </tr>
            <tr v-if="!filteredTasks.length"><td colspan="6">Задач по этим фильтрам нет.</td></tr>
          </tbody>
        </table>
        <div v-if="tasksLastPage > 1" class="actions gap-top">
          <button :disabled="tasksPage <= 1 || busy" @click="changeTasksPage(-1)">Предыдущая страница</button>
          <span>Страница {{ tasksPage }} из {{ tasksLastPage }}</span>
          <button :disabled="tasksPage >= tasksLastPage || busy" @click="changeTasksPage(1)">Следующая страница</button>
        </div>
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
          <p v-if="liveTaskPlan.toDeadline" class="gap-small">
            Остаток до срока с начала выбранной недели
            <strong :class="{ 'text-danger': liveTaskPlan.toDeadline.after < 0 }">{{ hours(liveTaskPlan.toDeadline.before) }} → {{ hours(liveTaskPlan.toDeadline.after) }}</strong>
          </p>
          <p v-else-if="deadlineBusy" class="muted gap-small" role="status">Загружаем остаток до срока…</p>
          <p v-else-if="deadlineLimit" class="muted gap-small">Для расчёта остатка выберите неделю ближе к сроку задачи.</p>
          <p v-else-if="deadlineError" class="message error gap-small" role="alert">{{ deadlineError }}</p>
          <details class="gap-small" open>
            <summary>Загрузка и доля задачи по дням</summary>
            <table class="sheet responsive-sheet gap-small">
              <caption>Занятость с начала выбранной недели</caption>
              <thead><tr><th scope="col">Дата</th><th scope="col">Доступно, ч</th><th scope="col">План до → после, ч</th><th scope="col">Доля задачи</th><th scope="col">Общая загрузка</th></tr></thead>
              <tbody>
                <tr v-for="row in liveTaskPlan.planDays" :key="row.date">
                  <th scope="row">{{ dateLabel(row.date) }}</th>
                  <td data-label="Доступно, ч">{{ format(row.load.capacity) }}</td>
                  <td data-label="План до → после, ч">{{ format(row.before.plan) }} → {{ format(row.load.plan) }}</td>
                  <td data-label="Доля задачи"><span class="load-label" :class="row.share.tone">{{ loadLabel(row.share) }}</span></td>
                  <td data-label="Общая загрузка"><span class="load-label" :class="row.load.tone">{{ loadLabel(row.load) }}</span></td>
                </tr>
              </tbody>
            </table>
          </details>
        </section>
        <section v-if="taskPreview" class="inset gap-top">
          <h2>Сводка дневного плана</h2>
          <PlanComparison v-if="comparison.length" title="Часы участников до и после изменения" :rows="comparison" :name-of="who" />
          <p v-else>Дневные часы и исполнитель останутся прежними.</p>
          <p v-if="taskPreview.warnings.length" class="text-danger gap-small">Есть перегрузка. Ручной план можно сохранить.</p>
        </section>
        <p v-if="feedback?.place === 'task'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
        <div class="actions task-actions gap-top">
          <button @click="previewTask">Сводка плана</button>
          <button class="primary" :disabled="!taskPreview" @click="saveTask">Сохранить задачу и план</button>
          <button @click="cancelTask">Отменить правку задачи</button>
        </div>
        <div v-if="existingTask" class="support-row gap-top">
          <span class="muted">Сохранённая оценка {{ hours(existingTask.estimate) }} · факт {{ hours(facts(existingTask)) }} · отклонение {{ hours(existingTask.deviation) }} ({{ format(existingTask.deviationPercent) }}%)</span>
          <button class="text-button" @click="openTime(existingTask.id)">Перейти к учёту времени</button>
        </div>
      </template>

      <template v-else-if="route === 'estimate' && taskDraft">
        <p class="section-intro">{{ taskDraft.title || 'Черновик задачи' }}</p>
        <div v-if="aiPending" class="inset" role="status">Идёт оценка задачи…</div>
        <template v-if="estimate">
          <section class="inset estimate-result">
            <h2>Рекомендация ИИ</h2>
            <p class="estimate-range">Предлагаемый диапазон {{ format(estimate.min) }}–{{ format(estimate.max) }} ч</p>
            <p>{{ estimate.explanation }}</p>
            <p class="muted">{{ estimate.history ? 'Учтена доступная история завершённых задач.' : 'Доступной истории завершённых задач нет.' }}</p>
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
              <th scope="row"><button class="text-button" @click="openTask(task, 'team')">{{ taskRef(task.id) }} · {{ task.title }}</button></th>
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
                <option v-for="task in teamDayTasks" :key="task.id" :value="task.id">{{ taskRef(task.id) }} · {{ task.title }}</option>
              </select>
            </label>
          </div>
          <p v-if="proposalTask" class="muted gap-small">Срок задачи {{ dateLabel(proposalTask.due) }}. На этот день запланировано {{ hours(proposalTask.plan[teamDay]) }}.</p>
        </section>
        <section class="spaced-section">
          <h2>Варианты изменения плана</h2>
          <div class="actions even correction-options">
            <button :disabled="aiPending || !proposalTask" @click="makeProposal('reassign')">Предложить исполнителя</button>
            <button class="primary" :disabled="aiPending || !proposalTask" @click="makeProposal('move')">Предложить перенос</button>
          </div>
          <p v-if="aiPending" class="message gap-top" role="status">Рассчитываем вариант…</p>
          <section v-if="proposal" class="inset proposal-result gap-top">
            <h3>Предложение ИИ</h3>
            <p class="gap-small">{{ proposal.explanation }}</p>
            <PlanComparison v-if="proposalCheck.rows?.length" title="Загрузка до и после предлагаемого изменения"
              :rows="proposalCheck.rows.filter(row => row.before.plan !== row.after.plan)" :name-of="who" />
            <p v-if="largerDeficit" class="gap-small text-danger">
              Вариант отклонён. {{ weekdays[weekday(largerDeficit.date)] }} · дефицит увеличится с {{ format(largerDeficit.before.deficit) }} до {{ hours(largerDeficit.after.deficit) }}.
            </p>
            <p v-else class="gap-small" :class="proposalCheck.allowed ? 'text-success' : 'text-danger'">{{ proposalCheck.reason }}</p>
          </section>
          <p v-if="feedback?.place === 'correction'" class="message error gap-top" role="alert" tabindex="-1">{{ feedback.text }}</p>
          <div class="actions gap-top">
            <button class="primary" :disabled="!proposalCheck?.allowed || proposal.base_revision !== state.revision" @click="confirmProposal">Сохранить выбранный вариант</button>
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
            <option v-for="task in timeChoices" :key="task.id" :value="task.id">{{ taskRef(task.id) }} · {{ task.title }}</option>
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
            <div><dt>Учтено</dt><dd>{{ hours(currentTimeTask.actualHours) }}</dd></div>
            <div>
              <dt>Отклонение от оценки</dt>
              <dd>
                {{ hours(currentTimeTask.deviation) }}
                <span>({{ format(currentTimeTask.deviationPercent) }}%)</span>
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
              <td data-label="Учтено, ч">{{ format(entry.hours) }}</td>
              <td data-label="Действия">
                <span v-if="entry.timerId" class="muted">Запись таймера</span>
                <div v-else class="actions row-actions">
                  <button class="text-button" @click="editEntry(entry)">Изменить</button>
                  <button class="text-button text-danger" @click="deleteEntry(entry.id)">Удалить</button>
                </div>
              </td>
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
            <label class="wide">Дата окончания (для записи через полночь)<input v-model="entryDraft.endDate" type="date"></label>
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
                <fieldset v-if="editingPerson === person.id">
                  <legend class="sr-only">Роли участника {{ person.name }}</legend>
                  <label v-for="(label, key) in roles" :key="key" class="checkline">
                    <input v-model="editedRoles" type="checkbox" :value="key"> {{ label }}
                  </label>
                </fieldset>
                <template v-else>{{ person.role_codes.map(code => roles[code]).join(', ') }}</template>
              </td>
              <td data-label="Действие"><div class="actions row-actions">
                <template v-if="editingPerson === person.id">
                  <button class="text-button" @click="saveRole(person.id)">Сохранить роль</button>
                  <button class="text-button" @click="editingPerson = ''; feedback = null">Отменить смену роли</button>
                </template>
                <button v-else class="text-button" @click="editingPerson = person.id; editedRoles = [...person.role_codes]">Изменить роль</button>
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
        <label v-if="inviteLink" class="gap-small">Ссылка приглашения<input :value="inviteLink" readonly @focus="$event.target.select()"></label>
        <table class="sheet responsive-sheet gap-top">
          <caption>Приглашения</caption>
          <thead><tr><th scope="col">Email</th><th scope="col">Роль</th><th scope="col">Статус</th></tr></thead>
          <tbody>
            <tr v-for="item in state.invitations" :key="item.id">
              <th scope="row" class="email-cell">{{ item.email }}</th>
              <td data-label="Роль">{{ item.role_codes.map(code => roles[code]).join(', ') }}</td>
              <td data-label="Статус">{{ item.status }}</td>
            </tr>
            <tr v-if="!state.invitations.length"><td colspan="3">Приглашений пока нет.</td></tr>
          </tbody>
        </table>
      </template>
    </main>
  </div>
</template>
