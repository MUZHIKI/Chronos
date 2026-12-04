import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { Session } from './http.mjs';

const origin = process.env.CHRONOS_URL;
const password = process.env.CHRONOS_DEMO_PASSWORD;
if (!origin || !password) throw new Error('Укажите CHRONOS_URL отдельного учебного стенда и CHRONOS_DEMO_PASSWORD.');

const taskId = 'c0000000-0000-4000-8000-000000000001';
const first = new Session(origin);
const second = new Session(origin);
const manager = new Session(origin);
await Promise.all([
  first.signIn('vladimir@chronos.test', password),
  second.signIn('vladimir@chronos.test', password),
  manager.signIn('elmir@chronos.test', password),
]);

const profile = await first.call('/session');
assert.equal(profile.status, 200);
const sessionCookie = profile.headers.getSetCookie().find(cookie => cookie.startsWith('chronos_session='));
assert.ok(sessionCookie);
const flags = { secure: /;\s*secure(?=;|$)/i.test(sessionCookie), httpOnly: /;\s*httponly(?=;|$)/i.test(sessionCookie),
  sameSiteLax: /;\s*samesite=lax(?=;|$)/i.test(sessionCookie) };
assert.deepEqual(flags, { secure: true, httpOnly: true, sameSiteLax: true });

const csrf = await first.call('/timers', { method: 'POST', body: { task_id: taskId },
  headers: { 'X-CSRF-TOKEN': 'invalid', 'Idempotency-Key': randomUUID() } });
assert.equal(csrf.status, 419);
assert.equal((await first.expect('/timers/active', 200)).timer, null);

const starts = await Promise.all([first, second].map(session => session.call('/timers', {
  method: 'POST', body: { task_id: taskId }, headers: { 'Idempotency-Key': randomUUID() },
})));
const startStatuses = starts.map(result => result.status).sort();
assert.deepEqual(startStatuses, [201, 409]);
assert.equal(starts.find(result => result.status === 409).data.error.code, 'active_timer');
const timer = starts.find(result => result.status === 201).data;
const stops = await Promise.all([first, second].map(session => session.call('/timers/' + timer.id + '/stop', {
  method: 'POST', headers: { 'Idempotency-Key': randomUUID() },
})));
assert.deepEqual(stops.map(result => result.status), [200, 200]);
assert.deepEqual(stops[0].data, stops[1].data);
const entries = await first.expect('/time-entries?task_id=' + taskId, 200);
const timerEntries = entries.data.filter(entry => entry.timer_id === timer.id);
assert.equal(timerEntries.length, 1);

const endpoint = '/tasks/' + taskId;
const originalTask = await first.expect(endpoint, 200);
const revision = (await first.expect('/me/schedule', 200)).revision;
const contenders = await Promise.all([first, manager].map((session, index) => session.call(endpoint, {
  method: 'PATCH', body: { title: `Параллельная правка ${index + 1}`, expected_revision: revision },
})));
const saveStatuses = contenders.map(result => result.status).sort();
assert.deepEqual(saveStatuses, [200, 409]);
assert.equal(contenders.find(result => result.status === 409).data.error.code, 'stale_plan');
const winner = contenders.find(result => result.status === 200).data;
assert.equal(winner.revision, revision + 1);
assert.equal((await first.expect(endpoint, 200)).title, winner.task.title);
await manager.expect(endpoint, 200, { method: 'PATCH', body: { title: originalTask.title, expected_revision: winner.revision } });

console.log(JSON.stringify({ csrf_status: csrf.status, cookie_flags: flags, parallel_start_statuses: startStatuses,
  parallel_stop_statuses: stops.map(result => result.status), same_entry_id: stops[0].data.id === stops[1].data.id,
  persisted_timer_entries: timerEntries.length, parallel_plan_save_statuses: saveStatuses }, null, 2));
