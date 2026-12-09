<script setup lang="ts">
import { featureText } from '../data/features';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { ApiError } from '../api/client';
import { downloadDeviceExport, type DeviceListItem, type DeviceSort } from '../api/devices';
import { allows, can } from '../api/permissions';
import { currentPermissions } from '../auth/session';
import AppSelect, { type SelectOption } from '../components/AppSelect.vue';
import BookingNoticeMessage from '../components/BookingNoticeMessage.vue';
import DeviceBulkDueDialog from '../components/DeviceBulkDueDialog.vue';
import DeviceBulkStateDialog from '../components/DeviceBulkStateDialog.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import { vRowLink } from '../components/rowLink';
import StatusBadge from '../components/StatusBadge.vue';
import { adminDeviceList, adminLocationStore, deviceTypeStore } from '../data';
import { takeBookingNotice } from '../data/booking';
import { germanDate, localDateKey } from '../data/changeTime';
import {
    bulkCounts,
    bulkErrorText,
    bulkResultText,
    type BulkAction,
    type BulkRun,
} from '../data/deviceBulk';
import {
    ACTIVE_STATUSES,
    DEFAULT_DEVICE_FILTER,
    DEVICE_QUERY_MAX_LENGTH,
    deviceCountLabel,
    deviceListParams,
    dueState,
    filterFromQuery,
    filterKey,
    filterToQuery,
    hasFilters,
    type ActiveStatus,
    type DeviceListFilter,
} from '../data/deviceList';
import { MAX_LOCAL_DEVICES } from '../data/deviceStore';
import { compareNames } from '../data/masterData';
import { saveDownload } from '../runtime/download';
import { useNow } from '../runtime/now';

/**
 * Geräteliste der Admin-Konsole (Mockups „Geraete“ und „AdminHandy“): Suche, Filter nach Typ,
 * Standort (mit Fächern) und Status, „Ausgesonderte anzeigen“, Sortierung wie im Explorer, Export
 * der gefilterten Liste als CSV, „Import (CSV)“ (Seite `geraete/import`). Die Filter stehen in der Adresse (`geraete?status=defective`), so
 * führen Kacheln und Links direkt zur gefilterten Liste; der Server filtert und sortiert.
 * Mehrfachauswahl (auch alle Geräte der gefilterten Liste) mit den Sammelaktionen „Prüfdatum setzen“
 * und „Umbuchen / Status ändern“ (KONZEPT.md Entscheidung 31); ausgesonderte sind nicht wählbar.
 */
const route = useRoute();
const router = useRouter();
const now = useNow();
const today = computed(() => localDateKey(now.value));

const state = computed(() => adminDeviceList.state);

/** Auswahl für die Sammelaktionen: ID → zuletzt bekannter Stand (die Version wird mitgesendet). */
const selected = shallowRef<ReadonlyMap<number, DeviceListItem>>(new Map());
/** Alle Geräte des Filters gewählt („Alle N … auswählen“); jede andere Änderung hebt es auf. */
const allChosen = ref(false);

function setSelection(next: ReadonlyMap<number, DeviceListItem>, all = false): void {
    selected.value = next;
    allChosen.value = all;
}

interface BulkResultView {
    readonly action: BulkAction;
    readonly run: BulkRun;
    /** Kennungen beim Absenden (auch für Geräte, die es nicht mehr gibt). */
    readonly identifiers: ReadonlyMap<number, string>;
}

const bulkResult = shallowRef<BulkResultView | null>(null);
const filter = computed(() => filterFromQuery(route.query));
const bookingNotice = takeBookingNotice();

/** Neuer Filter: in die Adresse (ersetzt den Eintrag, damit „Zurück“ die Seite verlässt). */
function setFilter(change: Partial<DeviceListFilter>): void {
    void router.replace({ query: filterToQuery({ ...filter.value, ...change }) });
}

watch(
    () => filterKey(filter.value),
    () => {
        setSelection(new Map());
        bulkResult.value = null;
        void adminDeviceList.show(filter.value);
    },
    { immediate: true },
);

/** Suche erst 300 ms nach dem letzten Tastendruck (wie „Suchen“ im Modus `server`). */
const SEARCH_DELAY_MS = 300;
const queryInput = ref(filter.value.q);
let searchTimer: ReturnType<typeof setTimeout> | undefined;

function onSearchInput(): void {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        setFilter({ q: queryInput.value });
    }, SEARCH_DELAY_MS);
}

// Andere Adresse (Zurück, Link, „Filter zurücksetzen“): das Suchfeld folgt.
watch(
    () => filter.value.q,
    (q) => {
        if (q.trim() !== queryInput.value.trim()) {
            queryInput.value = q;
        }
    },
);

onBeforeUnmount(() => {
    clearTimeout(searchTimer);
});

const ALL = 'all';

const typeOptions = computed((): SelectOption[] => [
    { value: ALL, label: 'Alle Ausrüstungstypen' },
    ...[...(deviceTypeStore.state.types ?? [])]
        .sort((a, b) => compareNames(a.name, b.name))
        .map((type) => ({
            value: String(type.id),
            label: type.active ? type.name : `${type.name} (deaktiviert)`,
        })),
]);

const locationOptions = computed((): SelectOption[] => {
    const options: SelectOption[] = [{ value: ALL, label: 'Alle Standorte' }];
    for (const location of adminLocationStore.state.locations ?? []) {
        const locked = location.active ? '' : ' (gesperrt)';
        options.push({ value: String(location.id), label: `${location.name}${locked}` });
        for (const child of location.children) {
            options.push({
                value: String(child.id),
                label: `${location.name} / ${child.name}${child.active ? '' : ' (gesperrt)'}`,
                level: 2,
            });
        }
    }
    return options;
});

const typeValue = computed({
    get: () => (filter.value.deviceTypeId === null ? ALL : String(filter.value.deviceTypeId)),
    set: (value: string) => {
        const next = value === ALL ? null : Number(value);
        // Spezifikationen gehören zu einem Typ: ein anderer Typ hebt den Filter auf.
        setFilter({
            deviceTypeId: next,
            ...(next !== filter.value.deviceTypeId && { specId: null }),
        });
    },
});

/** Spezifikationen des gewählten Typs (nur mit Typ und nur, wenn er welche hat). */
const specOptions = computed((): SelectOption[] => {
    const type = (deviceTypeStore.state.types ?? []).find(
        (entry) => entry.id === filter.value.deviceTypeId,
    );
    const specs = type?.specs ?? [];
    if (specs.length === 0) {
        return [];
    }
    return [
        { value: ALL, label: 'Alle Merkmale' },
        ...[...specs]
            .sort((a, b) => compareNames(a.name, b.name))
            .map((spec) => ({
                value: String(spec.id),
                label: spec.active ? spec.name : `${spec.name} (deaktiviert)`,
            })),
    ];
});

const specValue = computed({
    get: () => (filter.value.specId === null ? ALL : String(filter.value.specId)),
    set: (value: string) => {
        setFilter({ specId: value === ALL ? null : Number(value) });
    },
});

const locationValue = computed({
    get: () => (filter.value.locationId === null ? ALL : String(filter.value.locationId)),
    set: (value: string) => {
        setFilter({ locationId: value === ALL ? null : Number(value) });
    },
});

const STATUS_LABELS: Readonly<Record<ActiveStatus, string>> = {
    ready: 'einsatzbereit',
    maintenance: 'in Wartung',
    defective: 'defekt',
    used: 'benutzt',
};

function toggleStatus(status: ActiveStatus): void {
    const current = filter.value.statuses;
    setFilter({
        statuses: current.includes(status)
            ? current.filter((entry) => entry !== status)
            : [...current, status],
    });
}

function resetFilters(): void {
    queryInput.value = '';
    setFilter({ ...DEFAULT_DEVICE_FILTER, sort: filter.value.sort, dir: filter.value.dir });
}

const COLUMNS: readonly { key: DeviceSort; label: string }[] = [
    { key: 'identifier', label: 'Nummer' },
    { key: 'device_type', label: 'Ausrüstungstyp' },
    { key: 'location', label: 'Standort' },
    { key: 'status', label: 'Status' },
    { key: 'next_inspection_due', label: 'Nächste Wartung' },
];

/** Klick auf den Spaltenkopf: aufsteigend, zweiter Klick absteigend (KONZEPT.md, "Listen"). */
function sortBy(key: DeviceSort): void {
    setFilter(
        filter.value.sort === key
            ? { dir: filter.value.dir === 'asc' ? 'desc' : 'asc' }
            : { sort: key, dir: 'asc' },
    );
}

function ariaSort(key: DeviceSort): 'ascending' | 'descending' | 'none' {
    if (filter.value.sort !== key) {
        return 'none';
    }
    return filter.value.dir === 'asc' ? 'ascending' : 'descending';
}

/** Am Handy: Spalte über eine Auswahl, Richtung über einen Knopf. */
const sortOptions: readonly SelectOption[] = COLUMNS.map((column) => ({
    value: column.key,
    label: column.label,
}));

const sortValue = computed({
    get: () => filter.value.sort,
    set: (value: string) => {
        const column = COLUMNS.find((entry) => entry.key === value);
        if (column !== undefined) {
            setFilter({ sort: column.key, dir: 'asc' });
        }
    },
});

function toggleDir(): void {
    setFilter({ dir: filter.value.dir === 'asc' ? 'desc' : 'asc' });
}

const filtered = computed(() => hasFilters(filter.value));
const countText = computed(() =>
    state.value.total === null ? '' : deviceCountLabel(state.value.total, filtered.value),
);
const remaining = computed(() =>
    state.value.total === null ? 0 : state.value.total - state.value.devices.length,
);
const loadingFirst = computed(() => state.value.total === null && state.value.error === null);

/** Zeilen mit dem Stand des Prüfdatums (überfällig rot, in 30 Tagen fällig gelb). */
const rows = computed(() =>
    state.value.devices.map((device) => ({
        device,
        due: dueState(device.nextInspectionDue, today.value, device.status),
    })),
);

function loadMore(): void {
    void adminDeviceList.more();
}

/** Ausgesonderte Geräte nehmen an keiner Sammelaktion teil. */
function selectable(device: DeviceListItem): boolean {
    return device.status !== 'retired';
}

function isSelected(device: DeviceListItem): boolean {
    return selected.value.has(device.id);
}

function toggle(device: DeviceListItem): void {
    const next = new Map(selected.value);
    if (!next.delete(device.id)) {
        next.set(device.id, device);
    }
    setSelection(next);
}

const visibleSelectable = computed(() => state.value.devices.filter(selectable));
const allVisibleSelected = computed(
    () => visibleSelectable.value.length > 0 && visibleSelectable.value.every(isSelected),
);
const someVisibleSelected = computed(
    () => !allVisibleSelected.value && visibleSelectable.value.some(isSelected),
);

/** Kopf der Spalte: alle angezeigten wählen bzw. abwählen. */
function toggleVisible(): void {
    const next = new Map(selected.value);
    const select = !allVisibleSelected.value;
    for (const device of visibleSelectable.value) {
        if (select) {
            next.set(device.id, device);
        } else {
            next.delete(device.id);
        }
    }
    setSelection(next);
}

function clearSelection(): void {
    setSelection(new Map());
}

// Neuerer Stand in der Liste (Auffrischen): die Auswahl übernimmt die Version.
watch(
    () => state.value.devices,
    (devices) => {
        let next: Map<number, DeviceListItem> | null = null;
        for (const device of devices) {
            const known = selected.value.get(device.id);
            if (known !== undefined && device.version > known.version) {
                next ??= new Map(selected.value);
                if (selectable(device)) {
                    next.set(device.id, device);
                } else {
                    next.delete(device.id);
                }
            }
        }
        if (next !== null) {
            setSelection(next, allChosen.value);
        }
    },
);

/** „Alle N Geräte der Liste auswählen“, wenn mehr passen als geladen (bis 2.000). */
const canSelectAll = computed(
    () =>
        !allChosen.value &&
        allVisibleSelected.value &&
        state.value.total !== null &&
        state.value.total > state.value.devices.length &&
        state.value.total <= MAX_LOCAL_DEVICES,
);
const selectingAll = ref(false);
const selectAllError = ref<ApiError | null>(null);

async function selectAll(): Promise<void> {
    selectingAll.value = true;
    selectAllError.value = null;
    const result = await adminDeviceList.all();
    selectingAll.value = false;
    if (!result.ok) {
        selectAllError.value = result.error;
        return;
    }
    setSelection(
        new Map(result.data.filter(selectable).map((device) => [device.id, device] as const)),
        true,
    );
}

const selectedDevices = computed(() => [...selected.value.values()]);
const selectedText = computed(() =>
    selected.value.size === 1
        ? '1 Ausrüstung ausgewählt'
        : `${String(selected.value.size)} Ausrüstungen ausgewählt`,
);

const dueOpen = ref(false);
const stateOpen = ref(false);
const dueButton = ref<HTMLButtonElement | null>(null);
const stateButton = ref<HTMLButtonElement | null>(null);

function openBulk(action: BulkAction): void {
    bulkResult.value = null;
    if (action === 'inspection-due') {
        dueOpen.value = true;
    } else {
        stateOpen.value = true;
    }
}

/**
 * Nach einer Sammelaktion: übernommene und unveränderte Geräte verlassen die Auswahl, Geräte mit
 * Fehler und nicht gesendete bleiben (mit dem aktuellen Stand, also erneut sendbar).
 */
function onBulkDone(action: BulkAction, run: BulkRun): void {
    const identifiers = new Map(
        [...selected.value.values()].map((device) => [device.id, device.identifier] as const),
    );
    const next = new Map(selected.value);
    for (const result of run.results) {
        if (result.outcome !== 'error' || result.device === null || !selectable(result.device)) {
            next.delete(result.id);
        } else {
            next.set(result.id, result.device);
        }
    }
    setSelection(next);
    bulkResult.value = { action, run, identifiers };
}

const bulkFailures = computed(() =>
    (bulkResult.value?.run.results ?? [])
        .filter((result) => result.outcome === 'error')
        .map((result) => ({
            id: result.id,
            identifier:
                bulkResult.value?.identifiers.get(result.id) ??
                result.device?.identifier ??
                `#${String(result.id)}`,
            text: bulkErrorText(result),
        })),
);
const bulkClean = computed(
    () =>
        bulkResult.value !== null &&
        bulkResult.value.run.error === null &&
        bulkCounts(bulkResult.value.run).errors === 0,
);

function dueText(due: string | null): string {
    return due === null ? '–' : germanDate(due);
}

const DUE_NOTES = { overdue: 'überfällig', soon: 'bald fällig' } as const;

function retry(): void {
    void adminDeviceList.refresh('changed');
}

const exporting = ref(false);
const exportError = ref<ApiError | null>(null);

/** Export mit denselben Filtern und derselben Sortierung wie die Liste, ohne Seiten. */
async function exportList(): Promise<void> {
    exporting.value = true;
    exportError.value = null;
    const result = await downloadDeviceExport(deviceListParams(filter.value));
    exporting.value = false;
    if (!result.ok) {
        exportError.value = result.error;
        return;
    }
    saveDownload(result.data);
}

onMounted(() => {
    void deviceTypeStore.refresh('open');
    void adminLocationStore.refresh('open');
});

/** Knöpfe nach den Rechten der Rolle (Plan Phase 1, Schritt 1.7b); der Server prüft ohnehin. */
const canExport = computed(() => can(currentPermissions.value, 'csv.export'));
const canImport = computed(() => can(currentPermissions.value, 'csv.import'));
const canCreate = computed(() => can(currentPermissions.value, 'device.create'));
const canBulkDue = computed(() => allows(currentPermissions.value, 'due', 'write'));
const canBulkState = computed(
    () =>
        can(currentPermissions.value, 'book.move') || can(currentPermissions.value, 'book.status'),
);
/** Link „Zuordnungen“ nur, wenn es persönlich zuordenbare Typen gibt (Maskenverwaltung, M4). */
const hasPersonalTypes = computed(() =>
    (deviceTypeStore.state.types ?? []).some((type) => type.personal === true),
);
/** Auswahl nur mit Sammelaktionen und mindestens einer davon. */
const canBulk = computed(
    () => can(currentPermissions.value, 'devices.bulk') && (canBulkDue.value || canBulkState.value),
);
</script>

<template>
    <div class="page-head">
        <h1>Ausrüstung</h1>
        <button
            v-if="canExport"
            class="btn"
            type="button"
            :disabled="exporting"
            @click="exportList"
        >
            {{ exporting ? 'Export läuft …' : 'Export (CSV)' }}
        </button>
        <RouterLink
            v-if="hasPersonalTypes"
            class="btn"
            :to="{ name: 'assignments' }"
            data-testid="assignments-link"
            >Zuordnungen</RouterLink
        >
        <RouterLink v-if="canImport" class="btn" :to="{ name: 'device-import' }"
            >Import (CSV)</RouterLink
        >
        <RouterLink v-if="canCreate" class="btn btn-accent" :to="{ name: 'device-new' }">
            <svg
                width="18"
                height="18"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2.5"
                aria-hidden="true"
            >
                <path d="M12 5v14" />
                <path d="M5 12h14" />
            </svg>
            Neue Ausrüstung
        </RouterLink>
    </div>

    <BookingNoticeMessage v-if="bookingNotice !== null" :notice="bookingNotice" />
    <ErrorNotice v-if="exportError !== null" :error="exportError" />

    <div class="filters">
        <label class="filter-field search-field">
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
            <span class="visually-hidden">Ausrüstung filtern</span>
            <input
                v-model="queryInput"
                type="search"
                placeholder="Nummer, Seriennummer, Hersteller …"
                :maxlength="DEVICE_QUERY_MAX_LENGTH"
                @input="onSearchInput"
            />
        </label>
        <AppSelect
            v-model="typeValue"
            class="filter-select"
            label="Ausrüstungstyp"
            :options="typeOptions"
        />
        <AppSelect
            v-if="specOptions.length > 0"
            v-model="specValue"
            class="filter-select"
            label="Merkmal"
            :options="specOptions"
        />
        <AppSelect
            v-model="locationValue"
            class="filter-select"
            label="Standort"
            :options="locationOptions"
        />
    </div>

    <div class="toolbar">
        <div class="status-filter" role="group" aria-label="Status">
            <button
                v-for="status in ACTIVE_STATUSES"
                :key="status"
                class="btn status-chip"
                :class="`status-chip-${status}`"
                type="button"
                :aria-pressed="filter.statuses.includes(status)"
                @click="toggleStatus(status)"
            >
                {{ STATUS_LABELS[status] }}
            </button>
        </div>
        <label class="check">
            <input
                type="checkbox"
                :checked="filter.showRetired"
                @change="setFilter({ showRetired: !filter.showRetired })"
            />
            Ausgesonderte anzeigen
        </label>
        <button v-if="filtered" class="link-button" type="button" @click="resetFilters">
            Filter zurücksetzen
        </button>
    </div>

    <ErrorNotice v-if="state.error !== null" :error="state.error">
        <button class="btn retry" type="button" :disabled="state.loading" @click="retry">
            Erneut versuchen
        </button>
    </ErrorNotice>

    <div class="list-head">
        <span class="count" role="status" data-testid="device-count">{{
            loadingFirst ? 'Wird geladen …' : countText
        }}</span>
        <div class="sort-mobile">
            <AppSelect
                v-model="sortValue"
                label="Sortieren nach"
                hide-label
                :options="sortOptions"
            />
            <button
                class="icon-btn"
                type="button"
                :aria-label="
                    filter.dir === 'asc' ? 'Absteigend sortieren' : 'Aufsteigend sortieren'
                "
                @click="toggleDir"
            >
                <span aria-hidden="true">{{ filter.dir === 'asc' ? '▲' : '▼' }}</span>
            </button>
        </div>
    </div>

    <section v-if="bulkResult !== null" class="bulk-result" data-testid="bulk-result">
        <p
            class="notice"
            :class="bulkClean ? 'notice-success' : 'notice-info'"
            role="status"
            data-testid="bulk-summary"
        >
            {{ bulkResultText(bulkResult.action, bulkResult.run) }}
        </p>
        <ErrorNotice v-if="bulkResult.run.error !== null" :error="bulkResult.run.error" />
        <div v-if="bulkFailures.length > 0" class="notice notice-info" data-testid="bulk-failures">
            <p>Nicht geändert (bleiben ausgewählt):</p>
            <ul class="failures">
                <li v-for="failure in bulkFailures" :key="failure.id">
                    <strong>{{ failure.identifier }}</strong
                    >: {{ failure.text }}
                </li>
            </ul>
        </div>
        <p v-if="bulkResult.run.unsent.length > 0" class="hint">
            Nicht gesendete Ausrüstungen bleiben ausgewählt; bitte erneut versuchen.
        </p>
    </section>

    <div v-if="selected.size > 0" class="selection-bar" data-testid="selection-bar">
        <span class="selection-count" role="status">{{ selectedText }}</span>
        <button
            v-if="canBulkDue"
            ref="dueButton"
            class="btn"
            type="button"
            @click="openBulk('inspection-due')"
        >
            Wartungsdatum setzen …
        </button>
        <button
            v-if="canBulkState"
            ref="stateButton"
            class="btn btn-accent"
            type="button"
            @click="openBulk('state')"
        >
            Umbuchen / Status ändern …
        </button>
        <button class="link-button" type="button" @click="clearSelection">Auswahl aufheben</button>
        <button
            v-if="canSelectAll"
            class="link-button"
            type="button"
            :disabled="selectingAll"
            @click="selectAll"
        >
            {{
                selectingAll
                    ? 'Wird geladen …'
                    : `Alle ${String(state.total)} Ausrüstungen der Liste auswählen${filter.showRetired ? ' (ohne ausgesonderte)' : ''}`
            }}
        </button>
    </div>
    <ErrorNotice v-if="selectAllError !== null" :error="selectAllError" />

    <DeviceBulkDueDialog
        v-model:open="dueOpen"
        :devices="selectedDevices"
        :return-focus="dueButton"
        @done="(run) => onBulkDone('inspection-due', run)"
    />
    <DeviceBulkStateDialog
        v-model:open="stateOpen"
        :devices="selectedDevices"
        :return-focus="stateButton"
        @done="(run) => onBulkDone('state', run)"
    />

    <p v-if="state.total === 0" class="hint">
        {{ filtered ? 'Keine Ausrüstung passt zu den Filtern.' : 'Noch keine Ausrüstung.' }}
    </p>

    <!-- Karten am Handy haben keinen Tabellenkopf: dort steht „Alle auswählen“ über der Liste
         (Benutzertest Gerätewart am Handy, G1). -->
    <label
        v-if="canBulk && visibleSelectable.length > 0"
        class="check select-all-cards"
        data-testid="select-all-cards"
    >
        <input
            type="checkbox"
            :checked="allVisibleSelected"
            :indeterminate="someVisibleSelected"
            @change="toggleVisible"
        />
        Alle angezeigten Ausrüstungen auswählen
    </label>

    <div v-if="state.devices.length > 0" class="table-card">
        <table class="list-table" data-testid="device-table">
            <thead>
                <tr>
                    <th v-if="canBulk" scope="col" class="cell-select">
                        <label class="select-box">
                            <input
                                type="checkbox"
                                :checked="allVisibleSelected"
                                :indeterminate="someVisibleSelected"
                                :disabled="visibleSelectable.length === 0"
                                aria-label="Alle angezeigten Ausrüstungen auswählen"
                                @change="toggleVisible"
                            />
                        </label>
                    </th>
                    <th
                        v-for="column in COLUMNS"
                        :key="column.key"
                        scope="col"
                        :aria-sort="ariaSort(column.key)"
                    >
                        <button class="th" type="button" @click="sortBy(column.key)">
                            {{ column.label }}
                            <span class="th-arrow" aria-hidden="true">{{
                                filter.sort === column.key ? (filter.dir === 'asc' ? '▲' : '▼') : ''
                            }}</span>
                        </button>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="{ device, due } in rows"
                    :key="device.id"
                    v-row-link
                    :class="{ 'row-retired': device.status === 'retired' }"
                    :data-testid="`device-row-${String(device.id)}`"
                >
                    <td v-if="canBulk" class="cell-select" data-row-ignore>
                        <label class="select-box">
                            <input
                                type="checkbox"
                                :checked="isSelected(device)"
                                :disabled="!selectable(device)"
                                :aria-label="
                                    selectable(device)
                                        ? `${device.identifier} auswählen`
                                        : `${device.identifier} (ausgesondert, nicht wählbar)`
                                "
                                @change="toggle(device)"
                            />
                        </label>
                    </td>
                    <td class="cell-identifier">
                        <RouterLink
                            class="device-link"
                            data-row-link
                            :to="{ name: 'device-details', params: { id: device.id } }"
                        >
                            {{ device.identifier }}
                        </RouterLink>
                    </td>
                    <td class="cell-type">
                        {{ device.deviceType.name
                        }}<span v-if="featureText(device) !== ''" class="cell-spec">
                            · {{ featureText(device) }}</span
                        >
                    </td>
                    <td class="cell-location">{{ device.location.path }}</td>
                    <td class="cell-status">
                        <StatusBadge
                            :status="device.status"
                            :label="device.statusLabel"
                            :on-loan="device.onLoan === true"
                        />
                    </td>
                    <td class="cell-due" :class="`due-${due ?? 'none'}`">
                        <span class="due-label">Wartung: </span>
                        {{ dueText(device.nextInspectionDue) }}
                        <span v-if="due !== null" class="due-note">{{ DUE_NOTES[due] }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="remaining > 0" class="more">
        <span class="hint">{{ state.devices.length }} von {{ state.total }} angezeigt</span>
        <button class="btn" type="button" :disabled="state.loadingMore" @click="loadMore">
            {{ state.loadingMore ? 'Wird geladen …' : 'Weitere laden' }}
        </button>
    </div>
</template>

<style scoped>
.hint {
    margin: 0;
    color: var(--muted);
}

.retry {
    align-self: flex-start;
}

.filters {
    display: grid;
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
    align-items: end;
    gap: 12px;
}

.search-field {
    flex: none;
}

.status-filter {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.status-chip[aria-pressed='true'] {
    border-color: var(--line);
    background: var(--selected-bg);
}

.status-chip-ready[aria-pressed='true'] {
    border-color: var(--status-ready-fg);
    background: var(--status-ready-bg);
    color: var(--status-ready-fg);
}

.status-chip-maintenance[aria-pressed='true'] {
    border-color: var(--status-maintenance-fg);
    background: var(--status-maintenance-bg);
    color: var(--status-maintenance-fg);
}

.status-chip-used[aria-pressed='true'] {
    border-color: var(--status-used-fg);
    background: var(--status-used-bg);
    color: var(--status-used-fg);
}

.status-chip-defective[aria-pressed='true'] {
    border-color: var(--status-defective-fg);
    background: var(--status-defective-bg);
    color: var(--status-defective-fg);
}

.list-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.count {
    font-size: var(--font-size-md);
    color: var(--muted);
}

.table-card {
    overflow-x: auto;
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
    white-space: nowrap;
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
    padding: 10px 14px;
    border-top: 1px solid var(--border-subtle);
}

/* Zeilen am PC kräftig hinterlegt mit Randbalken links (KONZEPT.md, "Oberfläche: Grundsätze"); die
   ganze Zeile öffnet das Gerät (T9, `vRowLink`). */
.list-table tbody tr:hover td {
    background: var(--surface-hover);
}

.list-table tbody tr:hover td:first-child {
    box-shadow: inset 4px 0 0 var(--line);
}

.device-link {
    display: inline-flex;
    align-items: center;
    min-height: var(--touch-min);
    color: var(--text);
    font-weight: var(--font-weight-bold);
    text-decoration: none;
    overflow-wrap: anywhere;
}

.device-link:hover {
    color: var(--line);
    text-decoration: underline;
}

.row-retired .device-link,
.row-retired .cell-type,
.row-retired .cell-location {
    color: var(--muted);
}

.due-label {
    display: none;
}

.due-overdue {
    color: var(--status-defective-fg);
    font-weight: var(--font-weight-bold);
}

.due-soon {
    color: var(--status-maintenance-fg);
    font-weight: var(--font-weight-semibold);
}

.due-note {
    margin-left: 6px;
    font-size: var(--font-size-sm);
}

.bulk-result {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.failures {
    margin: 0;
    padding-left: 20px;
    font-weight: var(--font-weight-normal);
}

.selection-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    padding: 10px 14px;
    border: 1px solid var(--line);
    border-radius: var(--radius-lg);
    background: var(--selected-bg);
}

.selection-count {
    flex-grow: 1;
    font-weight: var(--font-weight-bold);
}

.list-table th.cell-select,
.list-table td.cell-select {
    width: 1%;
    padding: 0 0 0 6px;
}

.select-box {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: var(--touch-min);
    min-height: var(--touch-min);
    cursor: pointer;
}

.select-box input {
    width: 24px;
    height: 24px;
    margin: 0;
    accent-color: var(--accent);
}

.more {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}

/* Nur in der Kartenansicht (dort fehlt der Tabellenkopf mit seinem Kästchen). */
.select-all-cards {
    display: none;
    align-self: flex-start;
    font-weight: var(--font-weight-semibold);
}

/* Am PC sortieren die Spaltenköpfe; Auswahl und Richtung gibt es nur am Handy. */
.sort-mobile {
    display: none;
    align-items: center;
    gap: 8px;
}

@media (max-width: 1023.98px) {
    .filters {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    }

    .search-field {
        grid-column: 1 / -1;
    }
}

/* Am Handy werden die Zeilen zu Karten (Mockup „AdminHandy“, KONZEPT.md, "Listen"). */
@media (max-width: 767.98px) {
    .filters {
        grid-template-columns: minmax(0, 1fr);
    }

    .sort-mobile {
        display: flex;
    }

    .select-all-cards {
        display: inline-flex;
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
        grid-template-columns: auto minmax(0, 1fr) auto;
        gap: 0 12px;
        padding: 6px 14px 10px;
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

    .list-table tbody tr:hover {
        border-color: var(--line);
        background: var(--surface-hover);
    }

    .list-table td.cell-select {
        grid-row: 1 / span 4;
        grid-column: 1;
        align-self: start;
        padding: 0 4px 0 0;
    }

    .cell-status {
        grid-row: 1;
        grid-column: 3;
        align-self: center;
    }

    .cell-type,
    .cell-location,
    .cell-due {
        grid-column: 2 / -1;
        font-size: var(--font-size-sm);
    }

    .cell-type,
    .cell-location {
        display: inline;
        color: var(--text-secondary);
    }

    .due-label {
        display: inline;
    }
}

/* Bleibt beim Scrollen sichtbar (G2): klebt unter der Kopfleiste. */
.selection-bar {
    position: sticky;
    z-index: 4;
    top: calc(var(--admin-sticky-top, 0px) + 8px);
    box-shadow: var(--shadow-raised);
}
</style>
