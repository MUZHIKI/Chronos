const timeZone = 'Europe/Samara';
const dateZone = { timeZone: 'UTC' };
const number = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 });
const shortDate = new Intl.DateTimeFormat('ru-RU', { ...dateZone, day: 'numeric', month: 'short' });
const isoDate = new Intl.DateTimeFormat('en-CA', {
  timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
});
const clock = new Intl.DateTimeFormat('ru-RU', { timeZone, hour: '2-digit', minute: '2-digit' });

export const weekdays = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
export const shortWeekdays = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
export const roles = { employee: 'Сотрудник', manager: 'Руководитель', admin: 'Администратор' };
export const statuses = ['Запланирована', 'В работе', 'Завершена'];
export const priorities = ['Высокий', 'Средний', 'Низкий'];

export const format = value => number.format(value);
export const hours = value => format(value) + ' ч';
export const dateLabel = value => value ? shortDate.format(new Date(value + 'T12:00:00Z')) : '—';
export const localDate = value => isoDate.format(value);
export const localTime = value => clock.format(value);
const loadStatus = { green: 'есть запас', yellow: 'в пределах', red: 'перегрузка' };

export function loadLabel(load) {
  if (load.tone === 'none') return 'Нет рабочих часов';
  if (load.percent === null) return 'Перегрузка';
  return format(load.percent) + '% · ' + loadStatus[load.tone];
}
