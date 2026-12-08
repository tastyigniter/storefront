<script setup lang="ts">
import { ref } from 'vue';
import FloorPlanPicker from '../../components/FloorPlanPicker.vue';
import type { TableSelection } from '../../../../../../resources/js/src/types';

defineProps<{ schedule: unknown; tableSelection?: TableSelection }>();

const tableId = ref<number | null>(null);
</script>

<template>
    <div>
        <FloorPlanPicker
            v-if="tableSelection?.enabled"
            :floor-plan="tableSelection.floorPlan"
            :model-value="tableId"
            @choose="(id) => (tableId = id)"
            @skip="tableId = null"
        />
    </div>
</template>
