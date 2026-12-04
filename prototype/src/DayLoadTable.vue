<script setup>
import { format, hours, loadLabel } from './presentation.mjs';

defineProps({
  title: { type: String, required: true },
  rows: { type: Array, required: true },
  selected: { type: String, default: '' },
  actionText: { type: String, default: 'Открыть перегрузку' },
  mobileWeek: Boolean,
});
defineEmits(['pick', 'overload']);
</script>

<template>
  <table class="sheet responsive-sheet day-sheet" :class="{ 'desktop-week': mobileWeek }">
    <caption>{{ title }}</caption>
    <thead>
      <tr>
        <th scope="col">День</th><th scope="col">Доступно, ч</th><th scope="col">План, ч</th>
        <th scope="col">Остаток, ч</th><th scope="col">Дефицит, ч</th><th scope="col">Загрузка</th><th scope="col">Действие</th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="row in rows" :key="row.date" :class="{ selected: row.date === selected }">
        <th scope="row">
          <button class="text-button day-button" :aria-label="'Задачи за ' + row.label" @click="$emit('pick', row.date)">{{ row.short }}</button>
        </th>
        <td data-label="Доступно, ч">{{ format(row.load.capacity) }}</td>
        <td data-label="План, ч">{{ format(row.load.plan) }}</td>
        <td data-label="Остаток, ч">{{ format(row.load.remaining) }}</td>
        <td data-label="Дефицит, ч">{{ format(row.load.deficit) }}</td>
        <td data-label="Загрузка"><span class="load-label" :class="row.load.tone">{{ loadLabel(row.load) }}</span></td>
        <td data-label="Действие">
          <button v-if="row.load.deficit > 0" class="text-button" :aria-label="actionText + ' за ' + row.label" @click="$emit('overload', row.date)">
            {{ actionText }}
          </button>
          <span v-else class="muted">—</span>
        </td>
      </tr>
    </tbody>
  </table>
  <section v-if="mobileWeek" class="mobile-week">
    <h2>{{ title }}</h2>
    <article v-for="row in rows" :key="row.date" class="day-card" :class="{ selected: row.date === selected }">
      <h3>{{ row.short }} <span v-if="row.load.deficit > 0">· перегрузка</span></h3>
      <p>Доступно {{ hours(row.load.capacity) }} · план {{ hours(row.load.plan) }} · остаток {{ hours(row.load.remaining) }}</p>
      <span class="load-label" :class="row.load.tone">{{ loadLabel(row.load) }}<template v-if="row.load.deficit"> · дефицит {{ hours(row.load.deficit) }}</template></span>
      <button class="text-button" :aria-label="(row.load.deficit ? actionText : 'Задачи') + ' за ' + row.label"
        @click="$emit(row.load.deficit ? 'overload' : 'pick', row.date)">{{ row.load.deficit ? actionText : 'Показать задачи дня' }}</button>
    </article>
  </section>
</template>
