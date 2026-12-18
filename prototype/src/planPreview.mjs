import { ref, watch } from 'vue';

export function usePlanPreview(draft, revision) {
  const preview = ref(null);
  watch([draft, revision], () => { preview.value = null; }, { deep: true, flush: 'sync' });
  return preview;
}
