<script setup>
import { computed } from 'vue';
import { dateLabel, format, loadLabel, weekdays } from './presentation.mjs';
import { weekday, weekOf } from './domain.mjs';

const props = defineProps({
  title: { type: String, required: true },
  rows: { type: Array, required: true },
  nameOf: { type: Function, required: true },
});
const showNames = computed(() => new Set(props.rows.map(row => row.personId)).size > 1);
const spansWeeks = computed(() => new Set(props.rows.map(row => weekOf(row.date))).size > 1);
const pair = (before, after) => format(before) + ' → ' + format(after);
</script>

<template>
  <table class="sheet responsive-sheet compare-sheet">
    <caption>{{ title }}</caption>
    <thead>
      <tr>
        <th v-if="showNames" scope="col">Участник</th>
        <th scope="col">День</th><th scope="col">Доступно, ч</th><th scope="col">План, ч</th><th scope="col">Дефицит, ч</th>
        <th scope="col">Загрузка до</th><th scope="col">Загрузка после</th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="row in rows" :key="row.personId + row.date">
        <td v-if="showNames" data-label="Участник">{{ nameOf(row.personId) }}</td>
        <th scope="row" :title="dateLabel(row.date)">
          {{ weekdays[weekday(row.date)] }}<span v-if="spansWeeks" class="muted"> · {{ dateLabel(row.date) }}</span>
        </th>
        <td data-label="Доступно, ч">{{ format(row.after.capacity) }}</td>
        <td data-label="План, ч">{{ pair(row.before.plan, row.after.plan) }}</td>
        <td data-label="Дефицит, ч" :class="{ 'text-danger': row.after.deficit > row.before.deficit }">
          {{ pair(row.before.deficit, row.after.deficit) }}
        </td>
        <td data-label="Загрузка до"><span class="load-label" :class="row.before.tone">{{ loadLabel(row.before) }}</span></td>
        <td data-label="Загрузка после"><span class="load-label" :class="row.after.tone">{{ loadLabel(row.after) }}</span></td>
      </tr>
    </tbody>
  </table>
</template>
