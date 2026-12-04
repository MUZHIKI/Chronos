import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { setTimeout as wait } from 'node:timers/promises';

const { chromium } = await import(process.env.CHRONOS_PLAYWRIGHT_MODULE || 'playwright');
const origin = process.env.CHRONOS_URL || 'https://localhost:8443';
const password = process.env.CHRONOS_DEMO_PASSWORD;
const videoDir = process.env.CHRONOS_VIDEO_DIR;
const screenshots = process.env.CHRONOS_SCREENSHOTS;
const checkOnly = process.argv.includes('--layout');
const checkFailure = process.argv.includes('--failure');
if (!password) throw new Error('Задайте CHRONOS_DEMO_PASSWORD для чистой учебной базы.');
const browser = await chromium.launch({ executablePath: process.env.CHRONOS_CHROME });
const accounts = { employee: 'vladimir', manager: 'elmir', admin: 'admin' };
const report = { layouts: [], milestones: [] };
let videoStart;
let finished = false;

const button = (page, name) => page.getByRole('button', { name, exact: typeof name === 'string' });
const heading = (page, name) => page.getByRole('heading', { name, exact: true }).waitFor();
const feedback = (page, phrase) => page.getByRole('status').filter({ hasText: phrase }).first().waitFor();
const dateSelector = day => new RegExp('Изменить доступность · ' + day);

async function nav(page, name) {
  const menu = button(page, 'Меню');
  if (await menu.isVisible() && (await menu.getAttribute('aria-expanded')) === 'false') await menu.click();
  await button(page, name).click();
  await page.waitForFunction(() => document.querySelector('.main-area')?.getAttribute('aria-busy') !== 'true');
}
async function signIn(page, role) {
  await page.getByLabel('Email', { exact: true }).fill(accounts[role] + '@chronos.test');
  await page.getByLabel('Пароль', { exact: true }).fill(password);
  if (videoDir && !checkOnly && !checkFailure) await wait(900);
  await button(page, 'Войти').click();
  const roleLabel = { employee: 'Сотрудник', manager: 'Руководитель', admin: 'Администратор' }[role];
  await page.locator('.session > span:not(.session-person)').filter({ hasText: roleLabel }).waitFor();
  await page.waitForFunction(() => document.querySelector('.main-area')?.getAttribute('aria-busy') === 'false');
}
async function signOut(page) {
  await button(page, 'Выход').click();
  await heading(page, 'Вход в рабочую область');
}
async function atWidth(page, width, title) {
  await heading(page, title);
  const dimensions = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth, document: document.documentElement.scrollWidth,
  }));
  assert.ok(dimensions.document <= dimensions.viewport + 1, `${width} px: ${title}, ${JSON.stringify(dimensions)}`);
  report.layouts.push({ width, screen: title });
  if (screenshots && (title === 'Мой график' || title === 'Сводка дневного плана')) {
    await mkdir(screenshots, { recursive: true });
    await page.screenshot({ path: join(screenshots, `schedule-${width}.png`) });
  }
}
async function reveal(locator) {
  await locator.evaluate(element => element.scrollIntoView({ block: 'center', inline: 'nearest' }));
}
async function showCaption(page, title, text, delay = 3200) {
  if (!videoDir || checkOnly) return;
  await page.evaluate(({ title, text }) => {
    let box = document.getElementById('chronos-caption');
    if (!box) {
      box = document.createElement('aside');
      box.id = 'chronos-caption';
      box.style.cssText = 'position:fixed;z-index:9999;right:28px;bottom:24px;width:min(670px,calc(100% - 56px));'
        + 'padding:13px 20px;color:#fff;background:#182630ee;border-left:5px solid #68d5ac;border-radius:4px;'
        + 'font:17px/1.35 Arial,sans-serif;pointer-events:none;box-shadow:0 6px 24px #0003;';
      box.append(document.createElement('strong'), document.createElement('div'));
      document.body.append(box);
      document.body.style.paddingBottom = '105px';
    }
    box.firstChild.style.cssText = 'display:block;font-size:20px;margin-bottom:3px';
    box.firstChild.textContent = title;
    box.lastChild.textContent = text;
  }, { title, text });
  report.milestones.push({ second: Number(((Date.now() - videoStart) / 1000).toFixed(2)), title, caption: text });
  await wait(Math.max(delay, text.split(/\s+/).length * 330 + 800));
}
async function newPage(width, record = false) {
  const size = { width, height: width <= 768 ? 900 : 1000 };
  const context = await browser.newContext({ viewport: size, ignoreHTTPSErrors: true,
    ...(record ? { recordVideo: { dir: videoDir, size } } : {}) });
  const page = await context.newPage();
  const exceptions = [];
  page.on('pageerror', error => exceptions.push(error.message));
  return { page, context, exceptions };
}

try {
  if (checkFailure) {
    const { page, context, exceptions } = await newPage(1440);
    await page.goto(origin);
    await signIn(page, 'employee');
    await nav(page, 'Учёт времени');
    const before = await page.getByText('Запись таймера', { exact: true }).count();
    await button(page, 'Запустить таймер').click();
    await page.getByText(/Идёт запись/).waitFor();
    const stopRequest = '**/api/v1/timers/*/stop';
    await page.route(stopRequest, request => request.abort('connectionreset'));
    await button(page, 'Остановить и записать').click();
    await page.getByRole('alert').filter({ hasText: 'Сервер не ответил' }).waitFor();
    await page.getByText(/Идёт запись/).waitFor();
    assert.equal(await page.getByText('Запись таймера', { exact: true }).count(), before);
    assert.equal(await page.getByRole('status').filter({ hasText: 'Таймер остановлен' }).count(), 0);
    await page.unroute(stopRequest);
    await button(page, 'Остановить и записать').click();
    await feedback(page, 'Таймер остановлен');
    await page.getByText('Запись таймера', { exact: true }).nth(before).waitFor();
    assert.equal(await page.getByText('Запись таймера', { exact: true }).count(), before + 1);
    assert.deepEqual(exceptions, []);
    report.network_failure = { kept_timer_running: true, fake_success: false, new_entries_after_retry: 1 };
    await context.close();
  } else if (checkOnly) {
    for (const width of [360, 768, 1440]) {
      const { page, context, exceptions } = await newPage(width);
      await page.goto(origin);
      await atWidth(page, width, 'Вход в рабочую область');
      await signIn(page, 'employee');
      await atWidth(page, width, 'Мой план недели');
      await nav(page, 'Мой график');
      assert.equal(await page.locator('.schedule-table tbody tr').count(), 7);
      await atWidth(page, width, 'Мой график');
      await button(page, dateSelector('Среда')).click();
      await heading(page, 'Разовое изменение доступности');
      await atWidth(page, width, 'Мой график');
      await button(page, 'Недельный шаблон').click();
      await atWidth(page, width, 'Недельный шаблон');
      await nav(page, 'Задачи');
      await atWidth(page, width, 'Задачи');
      assert.ok(await page.getByRole('columnheader', { name: 'Приоритет', exact: true }).isVisible() || width <= 540);
      await button(page, 'Создать задачу').click();
      await atWidth(page, width, 'Новая задача');
      await nav(page, 'Учёт времени');
      await atWidth(page, width, 'Учёт времени');
      await signOut(page);
      await signIn(page, 'manager');
      await nav(page, 'Команда');
      await atWidth(page, width, 'Загрузка команды');
      await signOut(page);
      await signIn(page, 'admin');
      await atWidth(page, width, 'Участники и роли');
      assert.equal(await button(page, 'Задачи').count(), 0);
      assert.deepEqual(exceptions, []);
      await context.close();
    }
  } else {
    if (videoDir) await mkdir(videoDir, { recursive: true });
    const { page, context, exceptions } = await newPage(1440, !!videoDir);
    videoStart = Date.now();
    const available = amount => page.locator('.stat').filter({ hasText: 'Доступно по графику' }).getByText(amount + ' ч', { exact: true }).waitFor();
    const deficit = amount => page.locator('.stat').filter({ hasText: 'Дефицит' }).getByText(amount + ' ч', { exact: true }).waitFor();
    await page.goto(origin);
    await heading(page, 'Вход в рабочую область');
    await showCaption(page, 'Chronos · лабораторная работа 3', 'Владимир Душкин и Эльмир Нуруллин. Проверка рабочего проекта с Laravel и PostgreSQL.', 4800);
    await signIn(page, 'employee');
    await available(16);
    await deficit(4);
    await showCaption(page, 'План сотрудника', 'В выбранной неделе доступны 16 ч при плане 20 ч. Дефицит недели 4 ч.');
    await button(page, /Открыть перегрузку за/).first().click();
    await page.getByText(/Причина перегрузки/).waitFor();
    await showCaption(page, 'Причина перегрузки', 'В выбранный понедельник доступно 4 ч, запланировано 5 ч. Видна задача, которая занимает это время.');
    await nav(page, 'Мой график');
    await button(page, 'Недельный шаблон').click();
    await heading(page, 'Недельный шаблон');
    await showCaption(page, 'Недельный шаблон', 'Постоянные интервалы редактируются отдельно. У сотрудника четыре рабочих дня по 4 ч.');
    await nav(page, 'Мой график');
    await button(page, dateSelector('Среда')).click();
    await page.getByLabel('Связанная задача (необязательно)', { exact: true }).selectOption({ label: '00000001 · Рабочая область' });
    await page.getByLabel('Начало', { exact: true }).fill('09:00');
    await page.getByLabel('Конец', { exact: true }).fill('12:00');
    await button(page, 'Сводка изменения').click();
    await page.getByText('Сводка изменения по дате и неделе', { exact: true }).waitFor();
    await reveal(page.getByText('Сводка изменения по дате и неделе', { exact: true }));
    await showCaption(page, 'Разовые часы на выбранную среду', 'Сервер посчитал неделю до и после. Доступность 16 → 19 ч, дефицит 4 → 1 ч.', 5400);
    const startChange = performance.now();
    await button(page, 'Сохранить изменение на дату').click();
    await page.locator('.schedule-table tbody tr').nth(2).getByText('09:00–12:00', { exact: true }).waitFor();
    report.recalculate_ms = Number((performance.now() - startChange).toFixed(1));
    assert.ok(report.recalculate_ms < 1000, 'Изменение графика и обновление таблицы заняло 1 с или больше');
    await feedback(page, 'Изменение на дату сохранено');
    await showCaption(page, 'Изменение сохранено', 'В строке среды виден новый интервал. Связь с задачей сохранилась в истории графика.');
    await nav(page, 'План недели');
    await available(19);
    await deficit(1);
    await showCaption(page, 'Пересчитанная неделя', 'Недельный дефицит стал 1 ч. Перегруженные дни всё ещё видны отдельными строками.');
    await button(page, 'Следующая неделя').click();
    await available(16);
    await showCaption(page, 'Следующая неделя', 'В следующую среду снова действует недельный шаблон. Разовые часы остались на исходной дате.');
    await button(page, 'Предыдущая неделя').click();
    await available(19);
    await nav(page, 'Мой график');
    await button(page, dateSelector('Понедельник')).click();
    await page.getByLabel('Вид изменения', { exact: true }).selectOption('absence');
    await page.getByLabel('Весь день', { exact: true }).check();
    await button(page, 'Сводка изменения').click();
    await page.getByText('Сводка изменения по дате и неделе', { exact: true }).waitFor();
    await reveal(page.getByText('Сводка изменения по дате и неделе', { exact: true }));
    await showCaption(page, 'Отсутствие на дату', 'Предпросмотр полного отсутствия обнуляет часы понедельника. Отмена сохраняет исходный график.');
    await button(page, 'Отменить правку').click();
    await nav(page, 'Задачи');
    await page.getByRole('columnheader', { name: 'Приоритет', exact: true }).waitFor();
    await button(page, /Рабочая область/).click();
    await page.getByText('Остаток до срока с начала выбранной недели').waitFor();
    await reveal(page.getByRole('heading', { name: 'Загрузка исполнителя с этой задачей' }));
    await showCaption(page, 'Карточка задачи', 'Видны оценка, дневные часы, доля задачи и общая нагрузка. Остаток до срока показан рядом.', 4200);
    await page.getByLabel('Оценка, ч', { exact: true }).fill('21');
    await button(page, 'Сводка плана').click();
    await page.getByRole('alert').filter({ hasText: 'Сумма дневного плана должна совпадать с оценкой.' }).waitFor();
    await showCaption(page, 'Проверка суммы', 'Сервер отклонил 21 ч оценки при 20 ч дневного плана.');
    await page.getByLabel('Оценка, ч', { exact: true }).fill('20');
    await button(page, 'Оценить с ИИ').click();
    await heading(page, 'Оценка трудоёмкости с ИИ');
    await page.getByRole('alert').filter({ hasText: /Помощник недоступен/ }).waitFor();
    await showCaption(page, 'Отказ шлюза ИИ', 'Внешняя модель на этом стенде не настроена. Ручная оценка и план остаются доступны.');
    await button(page, 'Вернуться в карточку задачи').click();
    await button(page, 'Отменить правку задачи').click();
    await button(page, 'Создать задачу').click();
    await page.getByLabel('Название задачи', { exact: true }).fill('Проверить рабочую форму');
    await page.getByLabel('Описание задачи', { exact: true }).fill('Проверить сохранение и показ времени.');
    await page.getByLabel('Оценка, ч', { exact: true }).fill('1');
    const cells = page.locator('.task-plan input[type=number]');
    for (const cell of await cells.all()) await cell.fill('0');
    await cells.nth(2).fill('1');
    await button(page, 'Сводка плана').click();
    await heading(page, 'Сводка дневного плана');
    await reveal(page.locator('.compare-sheet'));
    await showCaption(page, 'Создание задачи', 'Оценка 1 ч распределена на среду. Сводка показывает влияние на текущую загрузку.');
    await button(page, 'Сохранить задачу и план').click();
    await feedback(page, 'Задача сохранена');
    await button(page, /Проверить рабочую форму/).click();
    await button(page, 'Перейти к учёту времени').click();
    await button(page, 'Запустить таймер').click();
    await page.getByText(/Идёт запись/).waitFor();
    await showCaption(page, 'Таймер задачи', 'Таймер сохраняет время начала на сервере и продолжает идти после перезагрузки.', 4500);
    await page.reload();
    await heading(page, 'Мой план недели');
    await nav(page, 'Учёт времени');
    await page.getByText(/Идёт запись/).waitFor();
    await showCaption(page, 'Восстановление активного таймера', 'После перезагрузки сервер вернул тот же активный таймер. Остановим его после 20 секунд работы.', 15700);
    await button(page, 'Остановить и записать').click();
    await feedback(page, 'Таймер остановлен');
    await page.getByText('Запись таймера', { exact: true }).waitFor();
    await page.getByLabel('Начало', { exact: true }).fill('13:00');
    await page.getByLabel('Конец', { exact: true }).fill('13:45');
    await button(page, 'Добавить ручную запись').click();
    await feedback(page, 'Запись сохранена');
    await page.getByRole('heading', { name: 'Сводка времени по задаче' }).scrollIntoViewIfNeeded();
    await showCaption(page, 'План и факт раздельны', 'Учтено время из таймера и ручной записи на 45 мин. Оценка 1 ч и дневной план сохранились.', 4900);
    await signOut(page);
    await signIn(page, 'manager');
    await nav(page, 'Команда');
    await showCaption(page, 'Рабочая область руководителя', 'Видна нагрузка работников команды и задачи перегруженного дня.');
    await button(page, /Рабочая область/).click();
    await page.getByLabel('Исполнитель', { exact: true }).selectOption({ label: 'Эльмир Нуруллин' });
    await page.getByText('Остаток до срока с начала выбранной недели').waitFor();
    await button(page, 'Сводка плана').click();
    await heading(page, 'Сводка дневного плана');
    await reveal(page.locator('.compare-sheet'));
    await showCaption(page, 'Смена исполнителя', 'Сводка сравнивает затронутые дни у обоих участников до сохранения.', 5000);
    await button(page, 'Сохранить задачу и план').click();
    await feedback(page, 'Задача сохранена');
    await showCaption(page, 'Командная загрузка обновилась', 'Дневные часы переданы новому исполнителю. У сотрудника осталась созданная задача.');
    await signOut(page);
    await signIn(page, 'admin');
    await heading(page, 'Участники и роли');
    assert.equal(await button(page, 'Задачи').count(), 0);
    await button(page, 'Показать всех участников').click();
    await showCaption(page, 'Рабочая область администратора', 'Администратору доступны участники, назначение ролей и приглашения.', 5000);
    assert.deepEqual(exceptions, []);
    const video = page.video();
    await context.close();
    if (video) {
      await video.saveAs(join(videoDir, 'chronos.webm'));
      await video.delete();
      await writeFile(join(videoDir, 'chapters.json'), JSON.stringify(report, null, 2) + '\n');
    }
    finished = true;
  }
  console.log(JSON.stringify(report, null, 2));
} finally {
  await browser.close();
  if (videoDir && !finished && !checkOnly && !checkFailure) console.error('Сценарий прерван. Промежуточный захват сохранён для диагностики.');
}
