<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import type { ApiError } from '../api/client';
import { SWAP_RULE_LABELS, SWAP_RULES, type DeviceType } from '../api/deviceTypes';
import { allows } from '../api/permissions';
import { currentPermissions } from '../auth/session';
import AppSelect, { type SelectOption } from '../components/AppSelect.vue';
import ConfirmDialog from '../components/ConfirmDialog.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import FormDialog from '../components/FormDialog.vue';
import { vRowLink } from '../components/rowLink';
import {
    addDeviceType,
    deviceTypeStore,
    renameDeviceType,
    setDeviceTypeActive,
    saveDeviceSpecs,
    setDeviceTypeSingleUse,
    setDeviceTypePersonal,
} from '../data';
import {
    newSpecDraft,
    specDraftsOf,
    specListText,
    specOperations,
    specProblems,
    type SpecDraft,
} from '../data/deviceSpecs';
import { deviceCountText } from '../data/locationSearch';
import {
    DEVICE_TYPE_NAME_MAX_LENGTH,
    deviceTypeRows,
    nameProblem,
    sameName,
    type DeviceTypeSortKey,
    type SortDir,
} from '../data/masterData';
import { useUnsavedInput } from '../runtime/unsavedInput';

/** Ändern nur mit „Gerätetypen: Ändern“; der Name führt nur mit Recht zur Geräteliste (1.7b). */
const canWrite = computed(() => allows(currentPermissions.value, 'device_types', 'write'));
const canListDevices = computed(() => allows(currentPermissions.value, 'devices'));

/**
 * Gerätetypen der Stadt (KONZEPT.md, "Bereiche des Admins"): Liste mit Name und Gerätezahl,
 * sortierbar wie im Explorer (am Handy Karten mit Sortier-Knöpfen), Anlegen, Umbenennen, Deaktivieren
 * und Aktivieren. Deaktivierte nur auf Wunsch. Der Name führt zur Geräteliste mit diesem Typ.
 */
const state = computed(() => deviceTypeStore.state);
const types = computed(() => state.value.types ?? []);
const query = ref('');
const showInactive = ref(false);
const sort = ref<DeviceTypeSortKey>('name');
const dir = ref<SortDir>('asc');
const rows = computed(() =>
    deviceTypeRows(types.value, query.value, showInactive.value, sort.value, dir.value),
);
const inactive = computed(() => types.value.filter((type) => !type.active).length);

const COLUMNS: readonly { key: DeviceTypeSortKey; label: string }[] = [
    { key: 'name', label: 'Name' },
    { key: 'devices', label: 'Ausrüstungen' },
];

/** Klick auf den Spaltenkopf: aufsteigend, zweiter Klick absteigend (KONZEPT.md, "Listen"). */
function sortBy(key: DeviceTypeSortKey): void {
    if (sort.value === key) {
        dir.value = dir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sort.value = key;
        dir.value = 'asc';
    }
}

function ariaSort(key: DeviceTypeSortKey): 'ascending' | 'descending' | 'none' {
    if (sort.value !== key) {
        return 'none';
    }
    return dir.value === 'asc' ? 'ascending' : 'descending';
}

const editing = ref<DeviceType | null>(null);
const dialogOpen = ref(false);
const name = ref('');
/** Einmalgerät (Phase 2, P2.3): wird nach dem Einsatz ersetzt statt gewartet. */
const singleUse = ref(false);
/** Persönlich zuordenbar („Mir zuordnen“, Maskenverwaltung M3). */
const personal = ref(false);
/** Spezifikationen des Typs (Maskenverwaltung, M1), z. B. Standard, Maskenbrille. */
const specs = ref<SpecDraft[]>([]);
const specsTouched = ref(false);
const touched = ref(false);
const busy = ref(false);
const nameError = ref<string | null>(null);
const dialogError = ref<ApiError | null>(null);
const success = ref<string | null>(null);
const pageError = ref<ApiError | null>(null);

const deactivateTarget = ref<DeviceType | null>(null);
const confirmOpen = ref(false);

const initialName = computed(() => editing.value?.name ?? '');
const pendingSpecs = computed(() => specOperations(editing.value?.specs ?? [], specs.value));
const specErrors = computed(() => specProblems(specs.value));

/** Tauschregeln zur Auswahl je Merkmal (docs/PLAN-MERKMALE.md). */
const SWAP_RULE_OPTIONS: readonly SelectOption[] = SWAP_RULES.map((rule) => ({
    value: rule,
    label: SWAP_RULE_LABELS[rule],
}));

function ruleLabel(spec: SpecDraft, index: number): string {
    const label = spec.name.trim() === '' ? `Merkmal ${String(index + 1)}` : spec.name.trim();
    return `Beim Tausch – ${label}`;
}

function addSpecRow(): void {
    specs.value.push(newSpecDraft());
}

/** Ungespeicherte Eingaben im Fenster (auch für FormDialog: Klick daneben, Escape). */
const unsaved = computed(
    () =>
        dialogOpen.value &&
        (name.value !== initialName.value ||
            singleUse.value !== (editing.value?.singleUse === true) ||
            personal.value !== (editing.value?.personal === true) ||
            pendingSpecs.value.length > 0),
);
useUnsavedInput(() => unsaved.value);

const liveProblem = computed(() => {
    const problem = nameProblem(name.value, DEVICE_TYPE_NAME_MAX_LENGTH);
    if (problem !== null) {
        return problem;
    }
    const taken = types.value.some(
        (type) => type.id !== editing.value?.id && sameName(type.name, name.value),
    );
    return taken ? 'Diesen Ausrüstungstyp gibt es schon.' : null;
});

const shownNameError = computed(
    () => nameError.value ?? (touched.value ? liveProblem.value : null),
);

/** Knopf, der das Fenster geöffnet hat (bekommt den Fokus zurück). */
const opener = ref<HTMLElement | null>(null);

function openDialog(type: DeviceType | null, event: Event): void {
    opener.value = event.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    editing.value = type;
    name.value = type?.name ?? '';
    singleUse.value = type?.singleUse === true;
    personal.value = type?.personal === true;
    specs.value = specDraftsOf(type);
    specsTouched.value = false;
    touched.value = false;
    nameError.value = null;
    dialogError.value = null;
    success.value = null;
    pageError.value = null;
    dialogOpen.value = true;
}

function onNameInput(): void {
    touched.value = true;
    nameError.value = null;
}

async function submit(): Promise<void> {
    const current = editing.value;
    touched.value = true;
    nameError.value = null;
    dialogError.value = null;
    specsTouched.value = true;
    if (liveProblem.value !== null || Object.keys(specErrors.value).length > 0 || busy.value) {
        return;
    }
    const nameChanged = name.value !== current?.name;
    const singleUseChanged = singleUse.value !== (current?.singleUse === true);
    const personalChanged = personal.value !== (current?.personal === true);
    const specChanges = pendingSpecs.value;
    if (!nameChanged && !singleUseChanged && !personalChanged && specChanges.length === 0) {
        dialogOpen.value = false;
        return;
    }
    busy.value = true;
    let saved: DeviceType | null = current;
    if (nameChanged) {
        const result =
            current === null
                ? await addDeviceType(name.value)
                : await renameDeviceType(current.id, name.value);
        if (!result.ok) {
            busy.value = false;
            if (result.error.code === 'name_taken') {
                nameError.value = result.error.message;
            } else {
                dialogError.value = result.error;
            }
            return;
        }
        saved = result.data;
    }
    if (singleUseChanged && saved !== null) {
        const result = await setDeviceTypeSingleUse(saved.id, singleUse.value);
        if (!result.ok) {
            busy.value = false;
            dialogError.value = result.error;
            return;
        }
        saved = result.data;
    }
    if (personalChanged && saved !== null) {
        const result = await setDeviceTypePersonal(saved.id, personal.value);
        if (!result.ok) {
            busy.value = false;
            dialogError.value = result.error;
            return;
        }
        saved = result.data;
    }
    if (specChanges.length > 0 && saved !== null) {
        const result = await saveDeviceSpecs(saved.id, specChanges);
        if (result !== null && !result.ok) {
            busy.value = false;
            // Neu geladener Stand: schon gespeicherte Spezifikationen erscheinen als gespeichert.
            const reloaded = deviceTypeStore.state.types?.find((type) => type.id === saved?.id);
            if (reloaded !== undefined) {
                editing.value = reloaded;
                specs.value = specDraftsOf(reloaded);
            }
            dialogError.value = result.error;
            return;
        }
        if (result !== null) {
            saved = result.data;
        }
    }
    busy.value = false;
    if (saved === null) {
        return;
    }
    const specText = specChanges.length > 0 ? ` Merkmale von „${saved.name}“ gespeichert.` : '';
    const flag =
        (singleUseChanged
            ? ` „${saved.name}“ ist ${singleUse.value ? 'jetzt ein Einmalgerät' : 'kein Einmalgerät mehr'}.`
            : '') +
        (personalChanged
            ? ` „${saved.name}“ ist ${personal.value ? 'jetzt persönlich zuordenbar' : 'nicht mehr persönlich zuordenbar'}.`
            : '');
    success.value = !nameChanged
        ? `${flag}${specText}`.trim()
        : `${
              current === null
                  ? `„${saved.name}“ wurde angelegt.`
                  : `„${current.name}“ heißt jetzt „${saved.name}“.`
          }${flag}${specText}`;
    dialogOpen.value = false;
}

async function changeActive(type: DeviceType, active: boolean): Promise<void> {
    busy.value = true;
    success.value = null;
    pageError.value = null;
    const result = await setDeviceTypeActive(type.id, active);
    busy.value = false;
    if (!result.ok) {
        if (active) {
            dialogError.value = result.error;
        } else {
            pageError.value = result.error;
        }
        return;
    }
    success.value = active ? `„${type.name}“ ist wieder aktiv.` : `„${type.name}“ ist deaktiviert.`;
    dialogOpen.value = false;
}

function askDeactivate(): void {
    deactivateTarget.value = editing.value;
    dialogOpen.value = false;
    confirmOpen.value = true;
}

const deactivateDescription = computed(() => {
    const type = deactivateTarget.value;
    if (type === null) {
        return '';
    }
    const kept =
        type.deviceCount === 0
            ? ''
            : type.deviceCount === 1
              ? ' Die Ausrüstung dieses Typs behält ihn.'
              : ` Die ${deviceCountText(type.deviceCount)} dieses Typs behalten ihn.`;
    return `Neue Ausrüstung kann „${type.name}“ dann nicht mehr bekommen.${kept} Sie können den Typ jederzeit wieder aktivieren.`;
});

function confirmDeactivate(): void {
    if (deactivateTarget.value !== null) {
        void changeActive(deactivateTarget.value, false);
    }
}

function activateEdited(): void {
    if (editing.value !== null) {
        void changeActive(editing.value, true);
    }
}

function retry(): void {
    void deviceTypeStore.refresh('changed');
}

onMounted(() => {
    void deviceTypeStore.refresh('open');
});
</script>

<template>
    <div class="page-head">
        <h1>Ausrüstungstypen</h1>
        <button
            v-if="canWrite"
            class="btn btn-accent"
            type="button"
            @click="openDialog(null, $event)"
        >
            Neuer Ausrüstungstyp
        </button>
    </div>

    <p
        v-if="success !== null"
        class="notice notice-success"
        role="status"
        data-testid="success-notice"
    >
        {{ success }}
    </p>
    <ErrorNotice v-if="pageError !== null" :error="pageError" />

    <div class="toolbar">
        <label class="filter-field">
            <svg
                width="20"
                height="20"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="11" cy="11" r="7" />
                <path d="M20 20l-4-4" />
            </svg>
            <span class="visually-hidden">Ausrüstungstypen filtern</span>
            <input v-model="query" type="search" placeholder="Filtern, z. B. Funk" />
        </label>
        <label v-if="inactive > 0" class="check">
            <input v-model="showInactive" type="checkbox" />
            Deaktivierte anzeigen ({{ inactive }})
        </label>
        <div class="sort-buttons" role="group" aria-label="Sortieren">
            <span class="sort-label" aria-hidden="true">Sortieren:</span>
            <button
                v-for="column in COLUMNS"
                :key="column.key"
                class="btn sort-button"
                type="button"
                :aria-pressed="sort === column.key"
                @click="sortBy(column.key)"
            >
                {{ column.label }}
                <span class="th-arrow" aria-hidden="true">{{
                    sort === column.key ? (dir === 'asc' ? '▲' : '▼') : ''
                }}</span>
            </button>
        </div>
    </div>

    <ErrorNotice v-if="state.error !== null" :error="state.error">
        <button class="btn retry" type="button" :disabled="state.loading" @click="retry">
            Erneut versuchen
        </button>
    </ErrorNotice>

    <p v-if="state.types === null && state.error === null" class="hint" role="status">
        Wird geladen …
    </p>
    <p v-else-if="state.types !== null && types.length === 0" class="hint">
        Noch keine Ausrüstungstypen. Legen Sie mit „Neuer Ausrüstungstyp“ den ersten an.
    </p>
    <p v-else-if="state.types !== null && rows.length === 0" class="hint">
        Kein Ausrüstungstyp passt zu „{{ query.trim() }}“.
    </p>

    <div v-if="rows.length > 0" class="table-card">
        <table class="list-table" data-testid="device-type-table">
            <thead>
                <tr>
                    <th
                        v-for="column in COLUMNS"
                        :key="column.key"
                        scope="col"
                        :aria-sort="ariaSort(column.key)"
                        :class="{ 'col-count': column.key === 'devices' }"
                    >
                        <button class="th" type="button" @click="sortBy(column.key)">
                            {{ column.label }}
                            <span class="th-arrow" aria-hidden="true">{{
                                sort === column.key ? (dir === 'asc' ? '▲' : '▼') : ''
                            }}</span>
                        </button>
                    </th>
                    <th scope="col" class="col-actions">
                        <span class="visually-hidden">Aktionen</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="type in rows"
                    :key="type.id"
                    v-row-link
                    :class="{ 'row-inactive': !type.active }"
                    :data-testid="`device-type-${String(type.id)}`"
                >
                    <td>
                        <div class="cell-name">
                            <RouterLink
                                v-if="canListDevices"
                                class="type-name"
                                data-row-link
                                :to="{ name: 'devices', query: { typ: String(type.id) } }"
                                :title="`Ausrüstung vom Typ ${type.name}`"
                                >{{ type.name }}</RouterLink
                            ><span v-else class="type-name">{{ type.name }}</span>
                            <span v-if="type.singleUse === true" class="badge badge-used">
                                Einmalgerät
                            </span>
                            <span
                                v-if="type.personal === true"
                                class="badge badge-ready"
                                :data-testid="`personal-${String(type.id)}`"
                            >
                                persönlich
                            </span>
                            <span v-if="!type.active" class="badge badge-retired">
                                deaktiviert
                            </span>
                        </div>
                        <p
                            v-if="specListText(type) !== ''"
                            class="spec-list"
                            :data-testid="`specs-${String(type.id)}`"
                        >
                            Merkmale: {{ specListText(type) }}
                        </p>
                    </td>
                    <td class="col-count">{{ deviceCountText(type.deviceCount) }}</td>
                    <td class="col-actions">
                        <button
                            v-if="canWrite"
                            class="icon-btn"
                            type="button"
                            :aria-label="`${type.name} bearbeiten`"
                            :title="`${type.name} bearbeiten`"
                            @click="openDialog(type, $event)"
                        >
                            <svg
                                width="18"
                                height="18"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                aria-hidden="true"
                            >
                                <path d="M4 20h4L19 9l-4-4L4 16z" />
                                <path d="M13.5 6.5l4 4" />
                            </svg>
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <FormDialog
        v-model:open="dialogOpen"
        :unsaved="unsaved"
        :title="editing === null ? 'Neuer Ausrüstungstyp' : `${editing.name} bearbeiten`"
        :submit-label="editing === null ? 'Anlegen' : 'Speichern'"
        :busy="busy"
        :can-submit="
            (!touched || liveProblem === null) &&
            (!specsTouched || Object.keys(specErrors).length === 0)
        "
        :error="dialogError"
        :return-focus="opener"
        @submit="submit"
    >
        <label class="field">
            <span class="field-label">Name</span>
            <input
                v-model="name"
                class="input"
                type="text"
                autocomplete="off"
                :aria-invalid="shownNameError !== null"
                :aria-describedby="shownNameError !== null ? 'device-type-name-error' : undefined"
                @input="onNameInput"
            />
            <p v-if="shownNameError !== null" id="device-type-name-error" class="field-error">
                {{ shownNameError }}
            </p>
        </label>
        <label class="check">
            <input v-model="singleUse" type="checkbox" data-testid="single-use" />
            Einmalgerät
        </label>
        <p class="extra-text">
            Einmalgeräte werden nach dem Einsatz ersetzt statt gewartet. Rollen mit der
            Einschränkung „Bei Einmalgeräten nur „Benutzt melden““ dürfen sie nur als benutzt
            melden.
        </p>
        <label class="check">
            <input v-model="personal" type="checkbox" data-testid="personal" />
            Persönlich zuordenbar
        </label>
        <p class="extra-text">
            Jede Person hat höchstens eine Ausrüstung dieses Typs, z. B. ihre Atemschutzmaske.
            Rollen mit „Mir zuordnen“ ordnen sie sich selbst zu; die bisherige wird dabei als
            benutzt gemeldet.
        </p>
        <fieldset class="spec-fields" data-testid="spec-fields">
            <legend class="field-label">Merkmale (optional)</legend>
            <p class="extra-text">
                Zum Unterscheiden innerhalb des Typs, z. B. gelb, Maskenbrille; eine Ausrüstung kann
                mehrere haben. „Nur mit Freigabe“: Personen ordnen sich diese nur zu, wenn ihre
                Freigabe es erlaubt. Die Tauschregel sagt, welcher Ersatz beim Tausch passt.
            </p>
            <div v-for="(spec, index) in specs" :key="spec.key" class="spec-row">
                <label class="field spec-name">
                    <span class="visually-hidden">Name des Merkmals {{ index + 1 }}</span>
                    <input
                        v-model="spec.name"
                        class="input"
                        type="text"
                        autocomplete="off"
                        placeholder="Name, z. B. Maskenbrille"
                        :aria-invalid="specsTouched && specErrors[spec.key] !== undefined"
                        @input="specsTouched = true"
                    />
                    <span
                        v-if="specsTouched && specErrors[spec.key] !== undefined"
                        class="field-error"
                    >
                        {{ specErrors[spec.key] }}
                    </span>
                </label>
                <label class="check">
                    <input v-model="spec.requiresRelease" type="checkbox" />
                    Nur mit Freigabe
                </label>
                <label v-if="spec.id !== null" class="check">
                    <input v-model="spec.active" type="checkbox" />
                    Aktiv
                </label>
                <div class="spec-rule" :data-testid="`spec-rule-${String(index)}`">
                    <AppSelect
                        v-model="spec.swapRule"
                        :label="ruleLabel(spec, index)"
                        :options="SWAP_RULE_OPTIONS"
                    />
                </div>
            </div>
            <button class="btn" type="button" data-testid="spec-add" @click="addSpecRow">
                Merkmal hinzufügen
            </button>
        </fieldset>
        <template v-if="editing !== null" #extra>
            <template v-if="editing.active">
                <p class="extra-text">
                    Deaktivierte Typen lassen sich keiner neuen Ausrüstung zuordnen; vorhandene
                    behält ihn.
                </p>
                <button
                    class="btn btn-danger"
                    type="button"
                    :disabled="busy"
                    @click="askDeactivate"
                >
                    {{ editing.name }} deaktivieren
                </button>
            </template>
            <button v-else class="btn" type="button" :disabled="busy" @click="activateEdited">
                {{ editing.name }} aktivieren
            </button>
        </template>
    </FormDialog>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="`${deactivateTarget?.name ?? ''} deaktivieren?`"
        :description="deactivateDescription"
        confirm-label="Deaktivieren"
        @confirm="confirmDeactivate"
    />
</template>

<style scoped>
.spec-list {
    margin: 4px 0 0;
    font-size: 0.875rem;
    color: var(--muted);
}
.spec-fields {
    display: grid;
    gap: 8px;
    margin: 0;
    padding: 0;
    border: 0;
}
.spec-row {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 4px 12px;
}
.spec-name {
    flex: 1 1 200px;
    margin: 0;
}
.spec-rule {
    flex: 1 1 100%;
}
.hint {
    margin: 0;
    color: var(--muted);
}

.retry {
    align-self: flex-start;
}

.table-card {
    overflow: hidden;
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    background: var(--surface);
}

.list-table {
    width: 100%;
    border-collapse: collapse;
}

.list-table th {
    padding: 0;
    background: var(--surface-hover);
    text-align: left;
}

.th {
    display: flex;
    align-items: center;
    gap: 6px;
    width: 100%;
    min-height: var(--touch-min);
    padding: 12px 14px;
    border: 0;
    background: none;
    color: var(--text-secondary);
    font: inherit;
    font-size: var(--font-size-md);
    font-weight: var(--font-weight-bold);
    text-align: left;
    cursor: pointer;
}

.th:hover {
    background: var(--nav-hover);
    color: var(--text);
}

.th-arrow {
    font-size: 12px;
    color: var(--line);
}

.list-table td {
    padding: 8px 14px;
    border-top: 1px solid var(--border-subtle);
}

/* Zeilen am PC kräftig hinterlegt mit Randbalken links (KONZEPT.md, "Oberfläche: Grundsätze"). */
.list-table tbody tr:hover td {
    background: var(--surface-hover);
}

.list-table tbody tr:hover td:first-child {
    box-shadow: inset 4px 0 0 var(--line);
}

.cell-name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    min-height: 44px;
}

.type-name {
    color: var(--text);
    font-weight: var(--font-weight-bold);
    text-decoration: none;
    overflow-wrap: anywhere;
}

/* Klick auf den Namen zeigt die Geräte dieses Typs (Geräteliste mit Filter). */
.type-name:hover {
    color: var(--line);
    text-decoration: underline;
}

.row-inactive .type-name {
    color: var(--muted);
}

.col-count {
    width: 140px;
    white-space: nowrap;
}

.col-actions {
    width: 72px;
    text-align: right;
}

.extra-text {
    margin: 0;
    font-size: var(--font-size-sm);
    color: var(--muted);
}

/*
 * Am PC sortieren die Spaltenköpfe, am Handy zwei Knöpfe (wie die Spaltenköpfe: erneut tippen
 * kehrt die Richtung um). Kein <select>: Playwright-WebKit meldet dafür eine CSP-Verletzung
 * (style-src), obwohl die Seite keinen Inline-Stil setzt.
 */
.sort-buttons {
    display: none;
    align-items: center;
    gap: 8px;
}

.sort-label {
    color: var(--muted);
    font-size: var(--font-size-md);
}

.sort-button[aria-pressed='true'] {
    border-color: var(--line);
    background: var(--selected-bg);
}

/* Am Handy werden die Zeilen zu Karten, sortiert über die Knöpfe oben (KONZEPT.md, "Listen"). */
@media (max-width: 767.98px) {
    .sort-buttons {
        display: flex;
    }

    .table-card {
        overflow: visible;
        border: 0;
        background: none;
    }

    .list-table thead {
        display: none;
    }

    .list-table,
    .list-table tbody {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .list-table tbody tr {
        display: grid;
        grid-template-columns: 1fr auto;
        align-items: center;
        gap: 2px 12px;
        padding: 10px 12px 10px 16px;
        border: 1px solid var(--border);
        border-radius: var(--radius-lg);
        background: var(--surface);
    }

    .list-table td {
        padding: 0;
        border: 0;
    }

    .list-table tbody tr:hover td,
    .list-table tbody tr:hover td:first-child {
        background: none;
        box-shadow: none;
    }

    .cell-name {
        min-height: 0;
    }

    .col-count {
        grid-row: 2;
        width: auto;
        color: var(--muted);
    }

    .col-actions {
        grid-row: 1 / span 2;
        grid-column: 2;
        width: auto;
    }
}
</style>
