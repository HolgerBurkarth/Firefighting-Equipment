<script setup lang="ts">
import { computed, ref, shallowRef, useId } from 'vue';
import type { ApiError } from '../api/client';
import { createLoanReason, updateLoanReason, type LoanReason } from '../api/loans';
import { REASON_MAX_LENGTH, reasonProblem } from '../data/loans';
import { useUnsavedInput } from '../runtime/unsavedInput';
import ErrorNotice from './ErrorNotice.vue';
import FormDialog from './FormDialog.vue';

/**
 * Gründe für den Verleih außer Haus pflegen (Wunsch Phil, 04.12.2026; POST loan-reasons): neue Vorschläge
 * anlegen, umbenennen, deaktivieren und wieder aktivieren. Gelöscht wird nie; deaktivierte erscheinen im Fenster
 * „Verleihen“ nicht mehr, frei getippte Gründe gehen immer.
 */
const props = defineProps<{ reasons: readonly LoanReason[]; canEdit: boolean }>();
const emit = defineEmits<{ changed: [message: string] }>();

const id = useId();
const name = ref('');
const touched = ref(false);
const busy = ref(false);
const error = shallowRef<ApiError | null>(null);
const nameError = computed(() =>
    touched.value ? reasonProblem(name.value, true) : reasonProblem(name.value, false),
);
useUnsavedInput(() => name.value.trim() !== '');

async function add(): Promise<void> {
    touched.value = true;
    if (reasonProblem(name.value, true) !== null || busy.value) {
        return;
    }
    busy.value = true;
    error.value = null;
    const result = await createLoanReason(name.value.trim().replace(/\s+/g, ' '));
    busy.value = false;
    if (result.ok) {
        name.value = '';
        touched.value = false;
        emit('changed', `Grund „${result.data.name}“ angelegt.`);
    } else {
        error.value = result.error;
    }
}

async function setActive(reason: LoanReason, active: boolean): Promise<void> {
    busy.value = true;
    error.value = null;
    const result = await updateLoanReason(reason.id, { active });
    busy.value = false;
    if (result.ok) {
        emit(
            'changed',
            active
                ? `Grund „${reason.name}“ wieder aktiviert.`
                : `Grund „${reason.name}“ deaktiviert.`,
        );
    } else {
        error.value = result.error;
    }
}

// --- Umbenennen ---
const renameOpen = ref(false);
const renaming = shallowRef<LoanReason | null>(null);
const renameName = ref('');
const renameTouched = ref(false);
const renameBusy = ref(false);
const renameError = shallowRef<ApiError | null>(null);
const renameButton = ref<HTMLElement | null>(null);
const renameProblem = computed(() => reasonProblem(renameName.value, true));
const renameUnsaved = computed(
    () => renameOpen.value && renameName.value.trim() !== (renaming.value?.name ?? ''),
);
useUnsavedInput(() => renameUnsaved.value);

function openRename(reason: LoanReason, event: Event): void {
    renaming.value = reason;
    renameName.value = reason.name;
    renameTouched.value = false;
    renameError.value = null;
    renameButton.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    renameOpen.value = true;
}

async function rename(): Promise<void> {
    renameTouched.value = true;
    const reason = renaming.value;
    if (reason === null || renameProblem.value !== null || renameBusy.value) {
        return;
    }
    const text = renameName.value.trim().replace(/\s+/g, ' ');
    if (text === reason.name) {
        renameOpen.value = false;
        return;
    }
    renameBusy.value = true;
    renameError.value = null;
    const result = await updateLoanReason(reason.id, { name: text });
    renameBusy.value = false;
    if (result.ok) {
        renameOpen.value = false;
        emit('changed', `Grund „${reason.name}“ heißt jetzt „${result.data.name}“.`);
    } else {
        renameError.value = result.error;
    }
}

const sorted = computed(() => props.reasons);
</script>

<template>
    <p class="hint">
        Vorschläge für den Grund beim Verleih außer Haus. Beim Verleihen kann man auch einen anderen
        Grund eintippen.
    </p>
    <ErrorNotice v-if="error !== null" :error="error" />
    <p v-if="sorted.length === 0" class="hint" data-testid="no-reasons">
        Noch keine Vorschläge angelegt.
    </p>
    <ul v-else class="reasons" data-testid="reason-list">
        <li v-for="reason in sorted" :key="reason.id" class="reason" data-testid="reason-row">
            <span class="name">{{ reason.name }}</span>
            <span v-if="!reason.active" class="badge" data-testid="reason-inactive"
                >deaktiviert</span
            >
            <template v-if="canEdit">
                <button
                    class="btn btn-small"
                    type="button"
                    :disabled="busy"
                    :aria-label="`${reason.name} umbenennen`"
                    @click="openRename(reason, $event)"
                >
                    Umbenennen …
                </button>
                <button
                    class="btn btn-small"
                    type="button"
                    :disabled="busy"
                    data-testid="reason-toggle"
                    @click="setActive(reason, !reason.active)"
                >
                    {{ reason.active ? 'Deaktivieren' : 'Aktivieren' }}
                </button>
            </template>
        </li>
    </ul>
    <form v-if="canEdit" class="add" @submit.prevent="add">
        <label class="field-label" :for="`${id}-new`">Neuer Grund</label>
        <div class="add-row">
            <input
                :id="`${id}-new`"
                v-model="name"
                class="input"
                type="text"
                autocomplete="off"
                :maxlength="REASON_MAX_LENGTH"
                :disabled="busy"
                :aria-invalid="nameError !== null"
                data-testid="reason-new"
            />
            <button class="btn" type="submit" :disabled="busy" data-testid="reason-add">
                Hinzufügen
            </button>
        </div>
        <p v-if="nameError !== null" class="field-error">{{ nameError }}</p>
    </form>

    <FormDialog
        v-model:open="renameOpen"
        :unsaved="renameUnsaved"
        :title="`Grund „${renaming?.name ?? ''}“ umbenennen`"
        submit-label="Speichern"
        :busy="renameBusy"
        :can-submit="!renameTouched || renameProblem === null"
        :error="renameError"
        :return-focus="renameButton"
        @submit="rename"
    >
        <label class="field">
            <span class="field-label">Name</span>
            <input
                v-model="renameName"
                class="input"
                type="text"
                autocomplete="off"
                :maxlength="REASON_MAX_LENGTH"
                :disabled="renameBusy"
                :aria-invalid="renameTouched && renameProblem !== null"
                data-testid="reason-rename"
            />
            <p v-if="renameTouched && renameProblem !== null" class="field-error">
                {{ renameProblem }}
            </p>
        </label>
    </FormDialog>
</template>

<style scoped>
.hint {
    margin: 0;
    color: var(--muted);
}

.reasons {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
}

.reason {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 12px;
    min-height: var(--touch-min);
    padding: 4px;
    border-top: 1px solid var(--border-subtle);
}

.name {
    flex: 1 1 10em;
    min-width: 0;
    font-weight: var(--font-weight-semibold);
    overflow-wrap: anywhere;
}

.add {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.add-row {
    display: flex;
    gap: 8px;
}

.add-row .input {
    flex: 1 1 auto;
    min-width: 0;
}

.add-row .btn {
    flex: none;
}
</style>
