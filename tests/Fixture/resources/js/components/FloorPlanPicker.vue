<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FloorPlan, FloorPlanShape, FloorPlanTable } from '../../../../../resources/js/src/types';

// A plain table picker for the fixture theme: a floor plan per dining area plus the same tables
// as radio buttons, filtered by attribute. Themes style their own; this shows the props in use.
const props = defineProps<{ floorPlan: FloorPlan | null; modelValue: number | null; error?: string }>();
const emit = defineEmits<{ choose: [tableId: number]; skip: [] }>();

const view = ref<'map' | 'list'>('map');
const filters = ref<number[]>([]);
const listChoice = ref<number | null>(props.modelValue);
const selectedId = computed(() => props.modelValue ?? props.floorPlan?.selectedTableId ?? null);

const matches = (table: FloorPlanTable): boolean =>
    filters.value.every((id) => table.attributes.some((attribute) => attribute.id === id));
const transform = (shape: FloorPlanShape): string => `translate(${shape.x} ${shape.y}) rotate(${shape.rotation})`;
const label = (table: FloorPlanTable): string =>
    [
        `Table ${table.name}`,
        `seats ${table.minCapacity}–${table.maxCapacity}`,
        ...table.attributes.map((attribute) => attribute.name),
        table.id === selectedId.value ? 'selected' : table.available ? 'available' : 'unavailable',
    ].join(', ');

function choose(table: FloorPlanTable): void {
    if (table.available) {
        emit('choose', table.id);
    }
}
</script>

<template>
    <div class="floor-plan-picker">
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="!floorPlan">Loading the floor plan…</p>
        <template v-else>
            <fieldset v-if="floorPlan.attributes.length">
                <legend>Show tables that are</legend>
                <label v-for="attribute in floorPlan.attributes" :key="attribute.id">
                    <input v-model="filters" type="checkbox" :value="attribute.id" /> {{ attribute.name }}
                </label>
            </fieldset>
            <div role="group" aria-label="Show tables as">
                <button type="button" :aria-pressed="view === 'map'" @click="view = 'map'">Floor plan</button>
                <button type="button" :aria-pressed="view === 'list'" @click="view = 'list'">List</button>
            </div>

            <section v-for="area in floorPlan.areas" v-show="view === 'map'" :key="`map-${area.id}`">
                <h3>{{ area.name }}</h3>
                <svg
                    :viewBox="`${area.viewBox.x} ${area.viewBox.y} ${area.viewBox.width} ${area.viewBox.height}`"
                    role="group"
                    :aria-label="`Floor plan for ${area.name}`"
                >
                    <g v-for="item in area.items" :key="`item-${item.id}`" :transform="transform(item)" aria-hidden="true">
                        <rect :width="item.width" :height="item.height" fill="#eee" stroke="#999" stroke-dasharray="6 4" />
                        <text :x="item.width / 2" :y="item.height / 2" text-anchor="middle">{{ item.name }}</text>
                    </g>
                    <g
                        v-for="table in area.tables"
                        :key="`table-${table.id}`"
                        :transform="transform(table)"
                        :opacity="matches(table) ? 1 : 0.3"
                        :role="table.available ? 'button' : 'img'"
                        :tabindex="table.available ? 0 : undefined"
                        :aria-label="label(table)"
                        @click="choose(table)"
                        @keydown.enter.prevent="choose(table)"
                        @keydown.space.prevent="choose(table)"
                    >
                        <circle
                            v-if="table.shape === 'round'"
                            :cx="table.offsetX + table.width / 2"
                            :cy="table.offsetY + table.height / 2"
                            :r="table.width / 2"
                            :fill="table.available ? '#d1f0dc' : '#ddd'"
                        />
                        <rect
                            v-else
                            :x="table.offsetX"
                            :y="table.offsetY"
                            :width="table.width"
                            :height="table.height"
                            :fill="table.available ? '#d1f0dc' : '#ddd'"
                        />
                        <text
                            :x="table.offsetX + table.width / 2"
                            :y="table.offsetY + table.height / 2"
                            text-anchor="middle"
                            aria-hidden="true"
                        >
                            {{ table.name }}
                        </text>
                    </g>
                </svg>
            </section>

            <div v-show="view === 'list'">
                <fieldset v-for="area in floorPlan.areas" :key="`list-${area.id}`">
                    <legend>{{ area.name }}</legend>
                    <label v-for="table in area.tables" v-show="matches(table)" :key="table.id">
                        <input v-model="listChoice" type="radio" name="table_id" :value="table.id" :disabled="!table.available" />
                        {{ label(table) }}
                    </label>
                </fieldset>
                <button type="button" :disabled="listChoice === null" @click="listChoice !== null && emit('choose', listChoice)">
                    Continue with this table
                </button>
            </div>
        </template>
        <button type="button" @click="emit('skip')">No preference, choose for me</button>
    </div>
</template>
