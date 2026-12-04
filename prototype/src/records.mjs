import { dates, minute } from './domain.mjs';

export const priority = { high: 'Высокий', medium: 'Средний', low: 'Низкий' };
export const status = { planned: 'Запланирована', active: 'В работе', done: 'Завершена' };
export const codeOf = (options, label) => Object.keys(options).find(code => options[code] === label);
export const taskRef = id => id ? id.slice(-8).toUpperCase() : '';

export function range(week) {
  return { from: week, to: dates(week).at(-1) };
}

export function hoursFromLoad(row) {
  return {
    capacity: row.available_minutes / 60,
    plan: row.planned_minutes / 60,
    remaining: row.remaining_minutes / 60,
    free: row.free_minutes / 60,
    deficit: row.deficit_minutes / 60,
    percent: row.percent,
    tone: row.tone,
  };
}

export function compareRows(rows) {
  return rows.map(row => ({ personId: row.member_id, date: row.date,
    before: hoursFromLoad(row.before), after: hoursFromLoad(row.after) }));
}

export function fromTask(task) {
  return {
    id: task.id, title: task.title, description: task.description, personId: task.assignee_id, due: task.due_date,
    estimate: task.estimate_minutes / 60, actualHours: task.actual_hours,
    deviation: task.deviation_hours, deviationPercent: task.deviation_percent,
    priority: priority[task.priority_code], status: status[task.status_code],
    plan: Object.fromEntries(task.days.map(row => [row.date, row.planned_minutes / 60])),
  };
}

export function taskPayload(task) {
  return {
    title: task.title, description: task.description, assignee_id: task.personId, due_date: task.due,
    estimate_minutes: Number(task.estimate) * 60, priority_code: codeOf(priority, task.priority), status_code: codeOf(status, task.status),
    days: Object.entries(task.plan).map(([date, value]) => ({ date, planned_minutes: Number(value) * 60 }))
      .filter(row => row.planned_minutes !== 0),
  };
}

export function scheduleFrom(intervals) {
  const week = Array.from({ length: 7 }, () => []);
  for (const { weekday, start_minute, end_minute } of intervals) week[weekday].push([start_minute, end_minute]);
  return week;
}

export function schedulePayload(week) {
  return week.flatMap((rows, weekday) => rows.map(row => ({
    weekday, start_minute: minute(row.start), end_minute: minute(row.end),
  })));
}

export function fromChange(row) {
  return {
    id: row.id, personId: row.member_id, date: row.date, kind: row.kind, fullDay: row.full_day,
    start: row.start_minute, end: row.end_minute, taskId: row.task_id,
  };
}

export function changePayload(draft, date) {
  const full_day = draft.kind === 'absence' && draft.fullDay;
  return { date, kind: draft.kind, full_day, start_minute: full_day ? null : minute(draft.start),
    end_minute: full_day ? null : minute(draft.end), task_id: draft.taskId || null };
}

export function calendarDate(value, timeZone) {
  return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(value);
}

export function wallClock(value, timeZone, seconds = false) {
  return new Intl.DateTimeFormat('ru-RU', { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    ...seconds && { second: '2-digit' } }).format(value);
}

export function toInstant(date, time, timeZone) {
  const wall = Date.parse(date + 'T' + time + ':00Z');
  if (!Number.isFinite(wall)) throw new Error('Укажите дату и время записи.');
  let instant = wall;
  for (let attempt = 0; attempt < 3; attempt++) {
    const d = calendarDate(instant, timeZone);
    const t = wallClock(instant, timeZone);
    if (d === date && t === time) return new Date(instant).toISOString().replace('.000Z', 'Z');
    instant += wall - Date.parse(d + 'T' + t + ':00Z');
  }
  throw new Error('Укажите время, которое существует в часовом поясе команды.');
}

export const fromEntry = row => ({ id: row.id, taskId: row.task_id, timerId: row.timer_id, start: Date.parse(row.start_at),
  end: Date.parse(row.end_at), hours: row.duration_seconds / 3600 });
