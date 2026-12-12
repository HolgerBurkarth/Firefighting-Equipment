<script setup lang="ts">
import { featureText } from '../data/features';
import { computed, onMounted, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { ApiError } from '../api/client';
import type { AssignmentOverview } from '../api/assignments';
import AppSelect, { type SelectOption } from '../components/AppSelect.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { loadAssignments } from '../data';
import {
    compartmentOf,
    groupByAccount,
    groupByPlace,
    PLACE_CATEGORIES,
    PLACE_CATEGORY_LABELS,
    placeCounts,
    type PlaceCategory,
} from '../data/assignments';
import { sinceText } from '../data/maintenance';
import { useNow } from '../runtime/now';
import { searchKey } from '../data/deviceSearch';
import { compareNames } from '../data/masterData';

/**
 * Übersicht „Zuordnungen“ (Maskenverwaltung, M4, Wunsch Phil; seit 12.12.2026 eigener Eintrag im Menü und Ansicht
 * „Nach Ort“, T31): wo die persönliche Ausrüstung ist (Standard, je Fahrzeug bzw. Raum, Kacheln je Art des Orts) bzw.
 * wem sie zugeordnet ist (`ansicht=person`), mit Filter nach Ausrüstungstyp und Merkmal (in der Adresse
 * `zuordnungen?typ=…&spezifikation=…`) und den Geräteträgern ohne Zuordnung. Lesen über GET assignments (Bereich
 * devices Ansehen).
 */
const route = useRoute();
const router = useRouter();

const ALL = 'all';

function queryId(name: string): number | null {
    const value = route.query[name];
    return typeof value === 'string' && /^[1-9]\d{0,17}$/.test(value) ? Number(value) : null;
}

const byPerson = computed(() => route.query['ansicht'] === 'person');
const typeId = computed(() => queryId('typ'));
const specId = computed(() => (typeId.value === null ? null : queryId('spezifikation')));

const overview = shallowRef<AssignmentOverview | null>(null);
const loading = ref(false);
const error = ref<ApiError | null>(null);
const search = ref('');
let generation = 0;

async function load(): Promise<void> {
    generation += 1;
    const mine = generation;
    loading.value = true;
    error.value = null;
    const result = await loadAssignments({
        ...(typeId.value !== null && { deviceTypeId: typeId.value }),
        ...(specId.value !== null && { specId: specId.value }),
    });
    if (mine !== generation) {
        return;
    }
    loading.value = false;
    if (result.ok) {
        overview.value = result.data;
    } else {
        error.value = result.error;
    }
}

onMounted(load);
watch([typeId, specId], () => {
    void load();
});

function setQuery(
    typ: number | null,
    spezifikation: number | null,
    person: boolean = byPerson.value,
): void {
    const query: Record<string, string> = {};
    if (person) {
        query['ansicht'] = 'person';
    }
    if (typ !== null) {
        query['typ'] = String(typ);
        if (spezifikation !== null) {
            query['spezifikation'] = String(spezifikation);
        }
    }
    void router.replace({ name: 'assignments', query });
}

const typeOptions = computed((): SelectOption[] => [
    { value: ALL, label: 'Alle Ausrüstungstypen' },
    ...[...(overview.value?.deviceTypes ?? [])]
        .sort((a, b) => compareNames(a.name, b.name))
        .map((type) => ({
            value: String(type.id),
            label: type.active ? type.name : `${type.name} (deaktiviert)`,
        })),
]);

const typeValue = computed({
    get: () => (typeId.value === null ? ALL : String(typeId.value)),
    set: (value: string) => {
        setQuery(value === ALL ? null : Number(value), null);
    },
});

const chosenType = computed(
    () => overview.value?.deviceTypes.find((type) => type.id === typeId.value) ?? null,
);

const specOptions = computed((): SelectOption[] => {
    const specs = [...(chosenType.value?.specs ?? [])].sort((a, b) => compareNames(a.name, b.name));
    if (specs.length === 0) {
        return [];
    }
    return [
        { value: ALL, label: 'Alle Merkmale' },
        ...specs.map((spec) => ({
            value: String(spec.id),
            label: spec.active ? spec.name : `${spec.name} (deaktiviert)`,
        })),
    ];
});

const specValue = computed({
    get: () => (specId.value === null ? ALL : String(specId.value)),
    set: (value: string) => {
        setQuery(typeId.value, value === ALL ? null : Number(value));
    },
});

function setView(person: boolean): void {
    setQuery(typeId.value, specId.value, person);
}

/** Suche mit UND in Name der Person, Nummer, Merkmalen und Standort. */
const found = computed(() => {
    const words = searchKey(search.value)
        .split(/\s+/)
        .filter((word) => word !== '');
    return (overview.value?.devices ?? []).filter((device) => {
        const text = searchKey(
            `${device.assignedTo?.name ?? ''} ${device.identifier} ${featureText(device)} ${device.location.path}`,
        );
        return words.every((word) => text.includes(word));
    });
});

const groups = computed(() => groupByAccount(found.value));

const allPlaceGroups = computed(() =>
    overview.value === null ? [] : groupByPlace(found.value, overview.value),
);
const counts = computed(() => placeCounts(allPlaceGroups.value));

/** Gewählte Kachel (null = alle). */
const category = ref<PlaceCategory | null>(null);

function pickCategory(next: PlaceCategory | null): void {
    category.value = category.value === next ? null : next;
}

const placeGroups = computed(() =>
    category.value === null
        ? allPlaceGroups.value
        : allPlaceGroups.value.filter((group) => group.category === category.value),
);

const shownCount = computed(() => found.value.length);

const now = useNow();

const wearersWithout = computed(() => overview.value?.wearersWithout ?? []);
const showWithout = ref(false);
</script>

<template>
    <div class="page-head">
        <h1>Zuordnungen</h1>
        <div class="view-switch" role="group" aria-label="Ansicht">
            <button
                class="btn"
                type="button"
                :aria-pressed="!byPerson"
                data-testid="view-place"
                @click="setView(false)"
            >
                Nach Ort
            </button>
            <button
                class="btn"
                type="button"
                :aria-pressed="byPerson"
                data-testid="view-person"
                @click="setView(true)"
            >
                Nach Person
            </button>
        </div>
    </div>
    <p class="intro">
        Wo die persönliche Ausrüstung (z. B. Atemschutzmasken) gerade ist und wem sie zugeordnet
        ist. Die Zuordnung ändern Sie unter „Bearbeiten“ der Ausrüstung; mit Freigabe ordnen sich
        Personen ihre Ausrüstung selbst zu („Mir zuordnen“).
    </p>

    <div class="filters">
        <AppSelect v-model="typeValue" label="Ausrüstungstyp" :options="typeOptions" />
        <AppSelect
            v-if="specOptions.length > 0"
            v-model="specValue"
            label="Merkmal"
            :options="specOptions"
        />
        <label class="field">
            <span class="field-label">Person, Nummer oder Standort</span>
            <input
                v-model="search"
                class="input"
                type="search"
                autocomplete="off"
                data-testid="assignment-search"
            />
        </label>
    </div>

    <ErrorNotice v-if="error !== null" :error="error">
        <button class="btn" type="button" :disabled="loading" @click="load">
            Erneut versuchen
        </button>
    </ErrorNotice>
    <p v-if="overview === null && error === null" class="field-hint" role="status">
        Zuordnungen werden geladen …
    </p>
    <template v-else-if="overview !== null">
        <p
            v-if="overview.deviceTypes.length === 0"
            class="notice notice-info"
            data-testid="no-personal-types"
        >
            Es gibt noch keinen persönlich zuordenbaren Ausrüstungstyp. Das stellen Sie unter
            „Ausrüstungstypen“ im Fenster „Bearbeiten“ ein.
        </p>
        <p v-else class="count" role="status" data-testid="assignment-count">
            {{
                shownCount === 1
                    ? '1 zugeordnete Ausrüstung'
                    : `${String(shownCount)} zugeordnete Ausrüstungen`
            }}
            <template v-if="groups.length > 0">
                · {{ groups.length === 1 ? '1 Person' : `${String(groups.length)} Personen` }}
            </template>
        </p>
        <div
            v-if="!byPerson && overview.deviceTypes.length > 0"
            class="tiles"
            role="group"
            aria-label="Nach Art des Orts filtern"
        >
            <button
                class="tile"
                type="button"
                :aria-pressed="category === null"
                data-testid="place-tile-all"
                @click="pickCategory(null)"
            >
                <span class="tile-number">{{ shownCount }}</span>
                <span class="tile-label">alle zugeordneten</span>
            </button>
            <button
                v-for="item in PLACE_CATEGORIES"
                :key="item"
                class="tile"
                type="button"
                :aria-pressed="category === item"
                :data-testid="`place-tile-${item}`"
                @click="pickCategory(item)"
            >
                <span class="tile-number">{{ counts[item] }}</span>
                <span class="tile-label">{{ PLACE_CATEGORY_LABELS[item] }}</span>
            </button>
        </div>
        <template v-if="!byPerson">
            <section
                v-for="group in placeGroups"
                :key="group.place.id"
                class="group"
                :data-testid="`place-group-${String(group.place.id)}`"
            >
                <h2 class="group-title">
                    {{ group.place.name }}
                    <span class="group-count">· {{ group.devices.length }}</span>
                </h2>
                <ul class="items">
                    <li v-for="device in group.devices" :key="device.id">
                        <RouterLink
                            class="item"
                            :to="{ name: 'device-details', params: { id: String(device.id) } }"
                        >
                            <span class="item-main">
                                <strong>{{ device.identifier }}</strong>
                                {{ device.assignedTo?.name }}
                            </span>
                            <span class="item-sub">
                                {{
                                    [
                                        compartmentOf(device, group.place),
                                        featureText(device),
                                        group.category === 'vehicle'
                                            ? ''
                                            : sinceText(device.stateChangedAt, now),
                                    ]
                                        .filter((part) => part !== '')
                                        .join(' · ')
                                }}
                            </span>
                            <StatusBadge
                                :status="device.status"
                                :label="device.statusLabel"
                                :on-loan="device.onLoan === true"
                            />
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>
        <section
            v-for="group in byPerson ? groups : []"
            :key="group.accountId"
            class="group"
            :data-testid="`assignment-group-${String(group.accountId)}`"
        >
            <h2 class="group-title">{{ group.name }}</h2>
            <ul class="items">
                <li v-for="device in group.devices" :key="device.id">
                    <RouterLink
                        class="item"
                        :to="{ name: 'device-details', params: { id: String(device.id) } }"
                    >
                        <span class="item-main">
                            <strong>{{ device.identifier }}</strong>
                            {{ device.deviceType.name
                            }}<template v-if="featureText(device) !== ''">
                                · {{ featureText(device) }}</template
                            >
                        </span>
                        <span class="item-sub">{{ device.location.path }}</span>
                        <StatusBadge
                            :status="device.status"
                            :label="device.statusLabel"
                            :on-loan="device.onLoan === true"
                        />
                    </RouterLink>
                </li>
            </ul>
        </section>
        <div v-if="wearersWithout.length > 0" class="without" data-testid="wearers-without">
            <p>
                {{
                    wearersWithout.length === 1
                        ? '1 Geräteträger hat keine persönliche Ausrüstung.'
                        : `${String(wearersWithout.length)} Geräteträger haben keine persönliche Ausrüstung.`
                }}
                <button
                    class="link-button"
                    type="button"
                    :aria-expanded="showWithout"
                    @click="showWithout = !showWithout"
                >
                    {{ showWithout ? 'Ausblenden' : 'Anzeigen' }}
                </button>
            </p>
            <ul v-if="showWithout" class="without-list">
                <li v-for="wearer in wearersWithout" :key="wearer.id">{{ wearer.name }}</li>
            </ul>
        </div>
    </template>
</template>

<style scoped>
.view-switch {
    display: flex;
    gap: 0.5rem;
}

.view-switch .btn[aria-pressed='true'],
.tile[aria-pressed='true'] {
    border-color: var(--accent);
    box-shadow: inset 0 0 0 1px var(--accent);
}

.tiles {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr));
    gap: 0.5rem;
    margin: 0.75rem 0;
}

.tile {
    display: grid;
    justify-items: start;
    gap: 0.1rem;
    min-height: var(--touch-min);
    padding: 0.6rem 0.9rem;
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    background: var(--surface);
    color: inherit;
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.tile-number {
    font-size: 1.4rem;
    font-weight: 600;
}

.tile-label {
    color: var(--text-secondary);
    font-size: 0.9rem;
}

.group-count {
    color: var(--text-secondary);
    font-weight: 400;
}

.without {
    margin-top: 1.5rem;
    color: var(--text-secondary);
}

.without-list {
    margin: 0.25rem 0 0;
    padding-left: 1.25rem;
}

.intro {
    color: var(--text-secondary);
    max-width: 60rem;
}

.filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
    gap: 0.75rem 1rem;
    margin: 1rem 0;
}

.count {
    color: var(--text-secondary);
}

.group {
    margin-top: 1.25rem;
}

.group-title {
    font-size: 1.05rem;
    margin: 0 0 0.5rem;
}

.items {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 0.5rem;
}

.item {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 0.25rem 0.75rem;
    align-items: center;
    min-height: var(--touch-min);
    padding: 0.6rem 0.9rem;
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    background: var(--surface);
    color: inherit;
    text-decoration: none;
}

.item:hover {
    background: var(--surface-hover);
}

.item-main {
    min-width: 0;
    overflow-wrap: anywhere;
}

.item-sub {
    grid-column: 1;
    color: var(--text-secondary);
    font-size: 0.9rem;
}

.item > :last-child {
    grid-column: 2;
    grid-row: 1 / span 2;
}
</style>
