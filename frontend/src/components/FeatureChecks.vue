<script setup lang="ts">
/**
 * Auswahl der Merkmale einer Ausrüstung als Kästchen (docs/PLAN-MERKMALE.md), in „Bearbeiten“ und „Neue Ausrüstung“.
 * `options`: Merkmale des Typs (Bezeichnung z. B. mit „(deaktiviert)“); `v-model`: gewählte IDs.
 */
export interface FeatureOption {
    readonly id: number;
    readonly label: string;
}

defineProps<{ options: readonly FeatureOption[] }>();
const model = defineModel<number[]>({ required: true });

function toggle(id: number, checked: boolean): void {
    const rest = model.value.filter((entry) => entry !== id);
    model.value = (checked ? [...rest, id] : rest).sort((a, b) => a - b);
}
</script>

<template>
    <fieldset class="feature-checks" data-testid="feature-checks">
        <legend class="field-label">Merkmale (optional)</legend>
        <label v-for="option in options" :key="option.id" class="check">
            <input
                type="checkbox"
                :checked="model.includes(option.id)"
                :data-testid="`feature-${String(option.id)}`"
                @change="toggle(option.id, ($event.target as HTMLInputElement).checked)"
            />
            {{ option.label }}
        </label>
    </fieldset>
</template>

<style scoped>
.feature-checks {
    display: flex;
    flex-wrap: wrap;
    gap: 0 16px;
    margin: 0;
    padding: 0;
    border: 0;
}
.feature-checks legend {
    width: 100%;
}
</style>
