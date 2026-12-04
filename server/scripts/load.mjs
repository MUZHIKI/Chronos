import { setTimeout as wait } from 'node:timers/promises';
import { Session } from './http.mjs';

const origin = process.env.CHRONOS_URL || 'https://localhost:8443';
const password = process.env.CHRONOS_DEMO_PASSWORD;
const vus = Number(process.env.CHRONOS_VUS ?? 100);
const seconds = Number(process.env.CHRONOS_SECONDS ?? 600);
if (!password || !Number.isInteger(vus) || vus < 1 || !Number.isInteger(seconds) || seconds < 1) {
  throw new Error('Задайте CHRONOS_DEMO_PASSWORD, целые CHRONOS_VUS и CHRONOS_SECONDS.');
}

const taskId = 'c0000000-0000-4000-8000-000000000001';
const sessions = [];
for (let offset = 0; offset < vus; offset += 10) {
  const batch = await Promise.all(Array.from({ length: Math.min(10, vus - offset) }, async (_, index) => {
    const session = new Session(origin);
    const manager = (index + offset) % 4 === 0;
    await session.signIn((manager ? 'elmir' : 'vladimir') + '@chronos.test', password);
    return { session, manager };
  }));
  sessions.push(...batch);
}

const fixture = await sessions[0].session.expect('/tasks/' + taskId, 200);
const from = fixture.days[0].date;
const to = new Date(Date.parse(from) + 6 * 86400000).toISOString().slice(0, 10);
const range = `?from=${from}&to=${to}`;
const schedule = await sessions[0].session.expect('/me/schedule', 200);
const revision = schedule.revision;

const groups = {};
const failures = {};
let completed = 0;
async function measure(name, action) {
  const start = performance.now();
  try {
    return await action();
  } catch (error) {
    const key = name + ':' + (error.status || error.cause?.code || error.name);
    failures[key] = (failures[key] ?? 0) + 1;
    return null;
  } finally {
    (groups[name] ??= []).push(performance.now() - start);
    completed++;
  }
}

const actions = [
  worker => measure('capacity', () => worker.session.expect('/capacity' + range, 200)),
  worker => measure('tasks', () => worker.session.expect('/tasks?priority_code=high', 200)),
  worker => measure('schedule', () => worker.session.expect('/me/schedule', 200)),
  worker => measure('date-changes', () => worker.session.expect('/me/date-changes' + range, 200)),
  worker => measure('task', () => worker.session.expect('/tasks/' + taskId, 200)),
  worker => measure('plan-preview', () => worker.session.expect('/plan/preview', 200, {
    method: 'POST',
    body: { task_id: taskId, expected_revision: revision, from },
  })),
  worker => measure('timers-active', () => worker.session.expect('/timers/active', 200)),
  worker => measure('time-entries', () => worker.session.expect('/time-entries' + range, 200)),
  worker => worker.manager
    ? measure('team-capacity', () => worker.session.expect('/team/capacity' + range, 200))
    : measure('session', () => worker.session.expect('/session', 200)),
  async worker => {
    const entry = await measure('time-create', () => worker.session.expect('/time-entries', 201, {
      method: 'POST',
      body: { task_id: taskId, start_at: `${from}T09:00:00+04:00`, end_at: `${from}T09:15:00+04:00` },
    }));
    if (entry) {
      await measure('time-update', () => worker.session.expect('/time-entries/' + entry.id, 200, {
        method: 'PATCH', body: { end_at: `${from}T09:16:00+04:00` },
      }));
      await measure('time-delete', () => worker.session.expect('/time-entries/' + entry.id, 204, { method: 'DELETE' }));
    }
  },
];

const startDate = new Date().toISOString();
const start = performance.now();
const deadline = start + seconds * 1000;
const progress = setInterval(() => {
  console.error(`${Math.floor((performance.now() - start) / 1000)} с, ${completed} запросов, ${Object.values(failures).reduce((a, b) => a + b, 0)} ошибок`);
}, 60000);
console.error(`Старт: ${vus} VU, ${seconds} с, ${origin}`);
await Promise.all(sessions.map(async (worker, index) => {
  await wait(index * 9 % 900);
  let i = index % actions.length;
  while (performance.now() < deadline) {
    await actions[i](worker);
    i = (i + 1) % actions.length;
    const remaining = deadline - performance.now();
    if (remaining > 0) {
      await wait(Math.min(remaining, 850 + Math.random() * 650));
    }
  }
}));
clearInterval(progress);

function summarize(durations) {
  const sorted = durations.sort((a, b) => a - b);
  return { requests: sorted.length, p95_ms: Number(sorted[Math.ceil(sorted.length * 0.95) - 1].toFixed(2)),
    max_ms: Number(sorted.at(-1).toFixed(2)) };
}
const overall = summarize(Object.values(groups).flat());
const errors = Object.values(failures).reduce((a, b) => a + b, 0);
const errorRate = errors * 100 / overall.requests;
const passed = overall.p95_ms <= 500 && errorRate < 1;
const result = {
  start_utc: startDate,
  duration_seconds: seconds,
  elapsed_seconds: Number(((performance.now() - start) / 1000).toFixed(3)),
  virtual_users: vus,
  think_time_ms: [850, 1500],
  ...overall, errors, error_rate_percent: Number(errorRate.toFixed(5)),
  failures,
  endpoints: Object.fromEntries(Object.entries(groups).sort().map(([name, durations]) => [name, summarize(durations)])),
  thresholds_passed: passed,
};
console.log(JSON.stringify(result, null, 2));
process.exitCode = passed ? 0 : 1;
