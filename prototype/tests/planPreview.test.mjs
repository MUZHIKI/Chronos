import assert from 'node:assert/strict';
import test from 'node:test';
import { effectScope, ref } from 'vue';
import { usePlanPreview } from '../src/planPreview.mjs';

test('a draft edit clears its preview and a new plan revision clears every preview', () => {
  const scope = effectScope();
  try {
    scope.run(() => {
      const revision = ref(3);
      const task = ref({ days: { '2026-12-18': 2 } });
      const taskPreview = usePlanPreview(task, revision);
      const schedulePreview = usePlanPreview(ref([]), revision);
      const changePreview = usePlanPreview(ref(null), revision);
      taskPreview.value = schedulePreview.value = changePreview.value = { allowed: true };

      task.value.days['2026-12-18'] = 3;
      assert.equal(taskPreview.value, null);
      assert.equal(schedulePreview.value.allowed, true);
      assert.equal(changePreview.value.allowed, true);

      taskPreview.value = { allowed: true };
      revision.value++;
      assert.equal(taskPreview.value, null);
      assert.equal(schedulePreview.value, null);
      assert.equal(changePreview.value, null);
    });
  } finally {
    scope.stop();
  }
});
