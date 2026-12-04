<script setup>
import { format } from './presentation.mjs';

defineProps({
  title: { type: String, required: true },
  rows: { type: Array, required: true },
});
const pair = (before, after) => format(before) + ' → ' + format(after);
</script>

<template>
  <table class="sheet responsive-sheet capacity-summary">
    <caption>{{ title }}</caption>
    <thead>
      <tr><th scope="col">Период</th><th scope="col">Доступно, ч</th><th scope="col">План, ч</th><th scope="col">Дефицит, ч</th></tr>
    </thead>
    <tbody>
      <tr v-for="{ label, before, after } in rows" :key="label">
        <th scope="row">{{ label }}</th>
        <td data-label="Доступно, ч">{{ pair(before.capacity, after.capacity) }}</td>
        <td data-label="План, ч">{{ format(after.plan) }}</td>
        <td data-label="Дефицит, ч">{{ pair(before.deficit, after.deficit) }}</td>
      </tr>
    </tbody>
  </table>
</template>
