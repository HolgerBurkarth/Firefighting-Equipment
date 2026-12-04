<script setup lang="ts">
import { computed, reactive, ref, shallowRef, useId, watch } from 'vue';
import type { ApiError } from '../api/client';
import { conflictDeviceDetail, type DeviceDetail } from '../api/devices';
import { allows } from '../api/permissions';
import { currentPermissions } from '../auth/session';
import { deviceTypeStore, saveDeviceFields, userStore } from '../data';
import { MAX_COMMENT_LENGTH } from '../data/booking';
import {
    commentPart,
    DATE_MAX,
    DATE_MIN,
    editFormChanges,
    editFormFromDevice,
    editFormProblems,
    rebaseEditForm,
    type DeviceEditForm,
    type EditField,
} from '../data/deviceForm';
import { compareNames } from '../data/masterData';
import { useUnsavedInput } from '../runtime/unsavedInput';
import AppSelect, { type SelectOption } from './AppSelect.vue';
import FormDialog from './FormDialog.vue';

/**
 * „Bearbeiten“ der Gerätedetails (Admin): Stammdaten ohne Scan-Code (dafür „Code zuordnen“), mit
 * Prüfung beim Tippen. Gesendet werden nur geänderte Felder (POST devices/{id}/fields); je Feld
 * entsteht ein Eintrag im Verlauf mit dem gemeinsamen Kommentar.
 */
const props = defineProps<{
    device: DeviceDetail;
    returnFocus: HTMLElement | null;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{
    saved: [device: DeviceDetail, message: string];
    conflict: [device: DeviceDetail];
}>();

const id = useId();
const form = ref<DeviceEditForm>(editFormFromDevice(props.device));
/** Stand beim Öffnen bzw. nach einem Konflikt: Grundlage für „geändert“. */
const base = shallowRef<DeviceDetail>(props.device);
const comment = ref('');
const touched = reactive(new Set<EditField>());
const submitted = ref(false);
const busy = ref(false);
const identifierTaken = ref<string | null>(null);
const error = ref<ApiError | null>(null);
const conflict = ref(false);

watch(open, (value) => {
    if (value) {
        form.value = editFormFromDevice(props.device);
        base.value = props.device;
        comment.value = '';
        touched.clear();
        submitted.value = false;
        identifierTaken.value = null;
        error.value = null;
        conflict.value = false;
    }
});

const problems = computed(() => editFormProblems(form.value));
const changes = computed(() => editFormChanges(base.value, form.value));

/** Ungespeicherte Eingaben im Fenster (auch für FormDialog: Klick daneben, Escape). */
const unsaved = computed(
    () => open.value && (Object.keys(changes.value).length > 0 || comment.value.trim() !== ''),
);
useUnsavedInput(() => unsaved.value);

function shownProblem(field: EditField): string | null {
    if (field === 'identifier' && identifierTaken.value !== null) {
        return identifierTaken.value;
    }
    return touched.has(field) || submitted.value ? (problems.value[field] ?? null) : null;
}

function onInput(field: EditField): void {
    touched.add(field);
    if (field === 'identifier') {
        identifierTaken.value = null;
    }
}

/** Aktive Gerätetypen und der bisherige (auch deaktiviert: Er darf bleiben). */
const typeOptions = computed((): SelectOption[] => {
    const current = base.value.deviceType;
    const types = (deviceTypeStore.state.types ?? []).filter(
        (type) => type.active || type.id === current.id,
    );
    if (!types.some((type) => type.id === current.id)) {
        types.push({ id: current.id, name: current.name, active: true, deviceCount: 0 });
    }
    return types
        .sort((a, b) => compareNames(a.name, b.name))
        .map((type) => ({
            value: String(type.id),
            label: type.active ? type.name : `${type.name} (deaktiviert)`,
        }));
});

const typeValue = computed({
    get: () => String(form.value.deviceTypeId),
    set: (value: string) => {
        if (Number(value) !== form.value.deviceTypeId) {
            form.value.specId = null;
            form.value.assignedToId = null;
        }
        form.value.deviceTypeId = Number(value);
    },
});

/** Wert der Auswahl „keine“ (Reka UI erlaubt keinen leeren Wert). */
const NO_SPEC = 'none';

/** Spezifikationen des gewählten Typs: aktive und die bisherige (auch deaktiviert: sie darf bleiben). */
const specOptions = computed((): SelectOption[] => {
    const type = (deviceTypeStore.state.types ?? []).find(
        (entry) => entry.id === form.value.deviceTypeId,
    );
    const current = base.value.spec;
    const specs = (type?.specs ?? []).filter((spec) => spec.active || spec.id === current?.id);
    if (
        current !== undefined &&
        form.value.deviceTypeId === base.value.deviceType.id &&
        !specs.some((spec) => spec.id === current.id)
    ) {
        specs.push({ id: current.id, name: current.name, requiresRelease: false, active: true });
    }
    if (specs.length === 0) {
        return [];
    }
    return [
        { value: NO_SPEC, label: 'keine' },
        ...specs
            .sort((a, b) => compareNames(a.name, b.name))
            .map((spec) => ({
                value: String(spec.id),
                label: spec.active ? spec.name : `${spec.name} (deaktiviert)`,
            })),
    ];
});

const specValue = computed({
    get: () => (form.value.specId === null ? NO_SPEC : String(form.value.specId)),
    set: (value: string) => {
        form.value.specId = value === NO_SPEC ? null : Number(value);
    },
});

/** „Zugeordnet an“ nur mit Ansehen der Benutzer (Liste der Konten) und bei persönlichen Typen. */
const canAssign = computed(() => allows(currentPermissions.value, 'users', 'read'));
const NOBODY = 'none';
const showsAssignment = computed(
    () =>
        canAssign.value &&
        (deviceTypeStore.state.types ?? []).some(
            (type) => type.id === form.value.deviceTypeId && type.personal === true,
        ),
);

/** Aktive, nicht gesperrte Konten und die bisherige Person (auch gesperrt bzw. gelöscht). */
const assignOptions = computed((): SelectOption[] => {
    const current = base.value.assignedTo;
    const users = (userStore.state.users ?? []).filter(
        (user) => (user.status === 'active' && !user.locked) || user.id === current?.id,
    );
    const options = users
        .map((user) => ({ value: String(user.id), label: user.label }))
        .sort((a, b) => compareNames(a.label, b.label));
    if (current !== undefined && !users.some((user) => user.id === current.id)) {
        options.push({ value: String(current.id), label: current.name });
    }
    return [{ value: NOBODY, label: 'niemand' }, ...options];
});

// Die Konten erst laden, wenn „Zugeordnet an“ zu sehen ist (nur bei persönlichen Typen).
watch([open, showsAssignment], ([isOpen, shows]) => {
    if (isOpen && shows) {
        void userStore.refresh('open');
    }
});

const assignValue = computed({
    get: () => (form.value.assignedToId === null ? NOBODY : String(form.value.assignedToId)),
    set: (value: string) => {
        form.value.assignedToId = value === NOBODY ? null : Number(value);
    },
});

const TEXT_FIELDS: readonly { key: 'serialNumber' | 'manufacturer' | 'model'; label: string }[] = [
    { key: 'serialNumber', label: 'Seriennummer' },
    { key: 'manufacturer', label: 'Hersteller' },
    { key: 'model', label: 'Modell' },
];

async function submit(): Promise<void> {
    submitted.value = true;
    error.value = null;
    if (Object.keys(problems.value).length > 0 || busy.value) {
        return;
    }
    if (Object.keys(changes.value).length === 0) {
        open.value = false;
        return;
    }
    busy.value = true;
    const before = base.value;
    const result = await saveDeviceFields(before.id, {
        version: before.version,
        changes: changes.value,
        ...commentPart(comment.value),
    });
    busy.value = false;
    if (result.ok) {
        open.value = false;
        emit('saved', result.data, `Stammdaten von ${result.data.identifier} gespeichert.`);
        return;
    }
    const latest =
        result.error.code === 'version_conflict'
            ? conflictDeviceDetail(result.error.details)
            : null;
    if (latest !== null) {
        form.value = rebaseEditForm(form.value, before, latest);
        base.value = latest;
        conflict.value = true;
        emit('conflict', latest);
    } else if (result.error.code === 'identifier_taken') {
        identifierTaken.value = result.error.message;
    } else {
        error.value = result.error;
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :unsaved="unsaved"
        :title="`${base.identifier} bearbeiten`"
        submit-label="Speichern"
        :busy="busy"
        :can-submit="Object.keys(problems).length === 0"
        :error="error"
        :return-focus="returnFocus"
        @submit="submit"
    >
        <p v-if="conflict" class="notice notice-info" role="alert" data-testid="edit-conflict">
            Die Ausrüstung wurde inzwischen geändert. Felder, die Sie nicht geändert haben, zeigen
            jetzt den aktuellen Stand. Bitte prüfen und erneut speichern.
        </p>
        <label class="field">
            <span class="field-label">Nummer</span>
            <input
                v-model="form.identifier"
                class="input"
                type="text"
                autocomplete="off"
                :aria-invalid="shownProblem('identifier') !== null"
                :aria-describedby="
                    shownProblem('identifier') !== null ? `${id}-identifier` : undefined
                "
                @input="onInput('identifier')"
            />
            <p
                v-if="shownProblem('identifier') !== null"
                :id="`${id}-identifier`"
                class="field-error"
            >
                {{ shownProblem('identifier') }}
            </p>
        </label>
        <AppSelect v-model="typeValue" label="Ausrüstungstyp" :options="typeOptions" />
        <AppSelect
            v-if="specOptions.length > 0"
            v-model="specValue"
            label="Spezifikation"
            :options="specOptions"
        />
        <template v-if="showsAssignment">
            <AppSelect v-model="assignValue" label="Zugeordnet an" :options="assignOptions" />
            <p class="field-hint" data-testid="assign-hint">
                Ohne Freigabe-Prüfung. Hat die Person schon eine Ausrüstung dieses Typs, verliert
                diese die Zuordnung (der Status bleibt).
            </p>
        </template>
        <label v-for="field in TEXT_FIELDS" :key="field.key" class="field">
            <span class="field-label">{{ field.label }} (optional)</span>
            <input
                v-model="form[field.key]"
                class="input"
                type="text"
                autocomplete="off"
                :aria-invalid="shownProblem(field.key) !== null"
                :aria-describedby="
                    shownProblem(field.key) !== null ? `${id}-${field.key}` : undefined
                "
                @input="onInput(field.key)"
            />
            <p
                v-if="shownProblem(field.key) !== null"
                :id="`${id}-${field.key}`"
                class="field-error"
            >
                {{ shownProblem(field.key) }}
            </p>
        </label>
        <label class="field">
            <span class="field-label">Beschaffungsdatum (optional)</span>
            <input
                v-model="form.procuredOn"
                class="input"
                type="date"
                :min="DATE_MIN"
                :max="DATE_MAX"
                :aria-invalid="shownProblem('procuredOn') !== null"
                :aria-describedby="
                    shownProblem('procuredOn') !== null ? `${id}-procuredOn` : undefined
                "
                @input="onInput('procuredOn')"
            />
            <p
                v-if="shownProblem('procuredOn') !== null"
                :id="`${id}-procuredOn`"
                class="field-error"
            >
                {{ shownProblem('procuredOn') }}
            </p>
        </label>
        <label class="field">
            <span class="field-label">Notiz (optional)</span>
            <textarea
                v-model="form.note"
                class="input textarea"
                rows="3"
                :aria-invalid="shownProblem('note') !== null"
                :aria-describedby="shownProblem('note') !== null ? `${id}-note` : undefined"
                @input="onInput('note')"
            />
            <p v-if="shownProblem('note') !== null" :id="`${id}-note`" class="field-error">
                {{ shownProblem('note') }}
            </p>
        </label>
        <label class="field">
            <span class="field-label">Kommentar für den Verlauf (optional)</span>
            <input
                v-model="comment"
                class="input"
                type="text"
                autocomplete="off"
                :maxlength="MAX_COMMENT_LENGTH"
            />
        </label>
    </FormDialog>
</template>

<style scoped>
.textarea {
    min-height: 96px;
    padding: 10px 14px;
    resize: vertical;
}
</style>
