<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { ApiError } from '../api/client';
import type { AssignmentOverview } from '../api/assignments';
import AppSelect, { type SelectOption } from '../components/AppSelect.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { loadAssignments } from '../data';
import { groupByAccount } from '../data/assignments';
import { searchKey } from '../data/deviceSearch';
import { compareNames } from '../data/masterData';
import { goBack } from '../router/back';

/**
 * Übersicht „Zuordnungen“ (Maskenverwaltung, M4, Wunsch Phil): welche persönliche Ausrüstung wem
 * zugeordnet ist, je Person, mit Filter nach Ausrüstungstyp und Spezifikation (in der Adresse
 * `zuordnungen?typ=…&spezifikation=…`). Lesen über GET assignments (Bereich devices Ansehen).
 */
const route = useRoute();
const router = useRouter();

const ALL = 'all';

function queryId(name: string): number | null {
    const value = route.query[name];
    return typeof value === 'string' && /^[1-9]\d{0,17}$/.test(value) ? Number(value) : null;
}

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

function setQuery(typ: number | null, spezifikation: number | null): void {
    const query: Record<string, string> = {};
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
        { value: ALL, label: 'Alle Spezifikationen' },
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

/** Suche mit UND in Name der Person, Nummer und Spezifikation. */
const groups = computed(() => {
    const words = searchKey(search.value)
        .split(/\s+/)
        .filter((word) => word !== '');
    const all = groupByAccount(overview.value?.devices ?? []);
    if (words.length === 0) {
        return all;
    }
    return all
        .map((group) => ({
            ...group,
            devices: group.devices.filter((device) => {
                const text = searchKey(
                    `${group.name} ${device.identifier} ${device.spec?.name ?? ''}`,
                );
                return words.every((word) => text.includes(word));
            }),
        }))
        .filter((group) => group.devices.length > 0);
});

const shownCount = computed(() =>
    groups.value.reduce((sum, group) => sum + group.devices.length, 0),
);

function back(): Promise<unknown> {
    return goBack(router, { name: 'devices' });
}
</script>

<template>
    <div class="detail-nav">
        <button class="back-link" type="button" @click="back">
            <svg
                width="18"
                height="18"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path d="M15 6l-6 6 6 6" />
            </svg>
            Zurück
        </button>
    </div>

    <h1>Zuordnungen</h1>
    <p class="intro">
        Persönliche Ausrüstung (z. B. Atemschutzmasken) und wem sie zugeordnet ist. Die Zuordnung
        ändern Sie unter „Bearbeiten“ der Ausrüstung; mit Freigabe ordnen sich Personen ihre
        Ausrüstung selbst zu („Mir zuordnen“).
    </p>

    <div class="filters">
        <AppSelect v-model="typeValue" label="Ausrüstungstyp" :options="typeOptions" />
        <AppSelect
            v-if="specOptions.length > 0"
            v-model="specValue"
            label="Spezifikation"
            :options="specOptions"
        />
        <label class="field">
            <span class="field-label">Person oder Nummer</span>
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
        <section
            v-for="group in groups"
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
                            }}<template v-if="device.spec !== undefined">
                                · {{ device.spec.name }}</template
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
    </template>
</template>

<style scoped>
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
