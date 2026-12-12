<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { session } from '../auth/session';
import DeviceCard from '../components/DeviceCard.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import { deviceStore } from '../data';
import { myAssigned } from '../data/assignments';
import { eventTimeText } from '../data/changeTime';
import { featureText } from '../data/features';

/**
 * „Meine Ausrüstung“ (T31, Wunsch Holger 12.12.2026): Geräteträger sehen nur die eigene persönlich zugeordnete
 * Ausrüstung (z. B. Atemschutzmaske) mit Standort, Status und seit wann sie dort ist. Quelle ist die lokale Liste
 * (`deviceStore`, also auch offline); fremde Zuordnungen zeigt die Seite nie. Recht: Aktion `device.assign_self`.
 */
const list = computed(() => deviceStore.state);
const mine = computed(() => {
    const accountId = session.value?.user.id;
    return accountId === undefined ? [] : myAssigned(list.value.devices, accountId);
});

onMounted(() => {
    void deviceStore.refresh('open');
});

function retry(): void {
    void deviceStore.refresh('changed');
}

function sinceDate(utc: string | null): string {
    return utc === null ? '' : `dort seit ${eventTimeText(utc)}`;
}
</script>

<template>
    <h1 class="page-heading">Meine Ausrüstung</h1>

    <template v-if="list.devices.length === 0 && list.loading">
        <p class="hint" role="status">Ausrüstung wird geladen …</p>
    </template>
    <ErrorNotice v-else-if="list.devices.length === 0 && list.error !== null" :error="list.error">
        <button class="btn" type="button" :disabled="list.loading" @click="retry">
            Erneut versuchen
        </button>
    </ErrorNotice>
    <template v-else>
        <p v-if="list.mode === 'server'" class="hint" data-testid="my-equipment-server">
            Die Feuerwehr hat sehr viel Ausrüstung; angezeigt wird nur, was die App kennt. Fehlt
            Ihre Ausrüstung, suchen Sie sie unter „Suchen“.
        </p>
        <ul v-if="mine.length > 0" class="device-list" data-testid="my-equipment">
            <li v-for="device in mine" :key="device.id">
                <DeviceCard :device="device">
                    <span v-if="featureText(device) !== ''" class="detail">{{
                        featureText(device)
                    }}</span>
                    <span class="detail" data-testid="my-equipment-since">{{
                        sinceDate(device.stateChangedAt)
                    }}</span>
                </DeviceCard>
            </li>
        </ul>
        <div v-else class="empty" data-testid="my-equipment-empty">
            <p>Ihnen ist keine Ausrüstung zugeordnet.</p>
            <p class="hint">
                Freie Ausrüstung finden Sie unter „Suchen“; dort ordnen Sie sie sich mit „Mir
                zuordnen …“ zu.
            </p>
            <RouterLink class="btn" :to="{ name: 'search' }">Zu „Suchen“</RouterLink>
        </div>
    </template>
</template>

<style scoped>
.device-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.detail {
    display: block;
    color: var(--muted);
    font-size: var(--font-size-sm);
}

.empty {
    display: grid;
    justify-items: start;
    gap: 8px;
}

.empty p {
    margin: 0;
}
</style>
