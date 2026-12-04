<script setup lang="ts">
import type { DeviceStatus } from '../api/devices';

/** `onLoan`: zusätzlich „verliehen“ (kein eigener Status, 04.12.2026). */
defineProps<{ status: DeviceStatus; label: string; onLoan?: boolean }>();

/** Statusfarben fest und immer mit Symbol und Wort (KONZEPT.md, "Oberfläche: Grundsätze"). */
const SYMBOLS: Readonly<Record<DeviceStatus, string>> = {
    ready: '✓',
    maintenance: '◐',
    defective: '✕',
    used: '●',
    retired: '–',
};
</script>

<template>
    <span class="badge" :class="`badge-${status}`">
        <span aria-hidden="true">{{ SYMBOLS[status] }}</span>
        {{ label }}
        <span v-if="onLoan === true" data-testid="on-loan">· verliehen</span>
    </span>
</template>
