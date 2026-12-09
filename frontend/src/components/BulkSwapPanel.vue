<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import type { ApiError } from '../api/client';
import type { DeviceListItem } from '../api/devices';
import { mayChooseMaintenance, restricted } from '../api/permissions';
import { errorMessage } from '../auth/errorMessages';
import { currentPermissions } from '../auth/session';
import { bookingQueue, deviceStore, locationStore, swapEquipment } from '../data';
import { ClientRefKeeper, MAX_COMMENT_LENGTH, normalizeComment } from '../data/booking';
import { actionTime, offlineBookingProblem, pendingDevice } from '../data/bookingQueue';
import {
    addedText,
    BULK_SWAP_MAX_DEVICES,
    bulkSwapConfirmText,
    bulkSwapMissingText,
    classifyForSwap,
    kindText,
    planBulkSwap,
    type BulkSwapPair,
} from '../data/bulkSwap';
import { chooseText, lendBestMatches, lendSuggestions } from '../data/loans';
import { offlineData } from '../data/offline';
import { SWAP_OUT_STATUSES, type SwapOutStatus } from '../data/swap';
import { connectivity, isOffline } from '../runtime/connectivity';
import { useUnsavedInput } from '../runtime/unsavedInput';
import CodeScanner from './CodeScanner.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import ErrorNotice from './ErrorNotice.vue';

/**
 * Sammeltausch (Plan `docs/PLAN-SAMMELTAUSCH.md`, 04.12.2026): Ansicht von „Suchen“ (`?tauschen=1`). Beliebig viele
 * Ausrüstungen per Nummer, Scan-Code oder Kamera (Dauerscan) erfassen; die App ordnet sie selbst „heraus“
 * (Fahrzeug), „Ersatz“ (einsatzbereit aus Lager, Raum, extern) oder „nicht tauschbar“ zu und bildet Paare gleichen
 * Typs und gleicher Spezifikation (`planBulkSwap`). Ein Zustand gilt für alle alten. „Jetzt tauschen“ erst, wenn
 * jede Ausrüstung einen Partner hat; danach je Paar `POST devices/swap` nacheinander, ohne Verbindung je Paar in die
 * Warteschlange. Geht eine Zuordnung an eine Person über, nennen Paar, Rückfrage und Beleg die Person (F5).
 */
const emit = defineEmits<{ close: [] }>();

const code = ref('');
const looking = ref(false);
const codeProblem = ref<string | null>(null);
const codeError = shallowRef<ApiError | null>(null);
/** Zuletzt erfasst: Rückmeldung am Feld. */
const lastAdded = ref<string | null>(null);
const entries = shallowRef<readonly DeviceListItem[]>([]);
const outStatus = ref<SwapOutStatus | null>(null);
const comment = ref('');
const progress = ref<{ done: number; total: number } | null>(null);
const confirmOpen = ref(false);
/** Fehler je herausgehender Ausrüstung (das Paar bleibt in der Liste). */
const pairErrors = ref<ReadonlyMap<number, string>>(new Map());
const offlineProblem = ref<string | null>(null);
const receipt = ref<readonly { key: string; text: string; person: string | null }[]>([]);
const scanning = ref(false);
const scanMessage = ref<string | null>(null);
const scanError = ref(false);
const refs = new ClientRefKeeper();

onMounted(() => {
    if (!isOffline.value) {
        void deviceStore.refresh('changed');
        void locationStore.refresh('changed');
    }
});

/** Immer der neueste bekannte Stand (Version, Standort, Zuordnung) aus der Liste. */
const devices = computed(() => entries.value.map((entry) => deviceStore.find(entry.id) ?? entry));
const usedOnly = computed(() => restricted(currentPermissions.value, 'single_use_used_only'));
const plan = computed(() =>
    planBulkSwap(devices.value, locationStore.state.locations, usedOnly.value),
);
const statuses = computed(() =>
    mayChooseMaintenance(currentPermissions.value)
        ? SWAP_OUT_STATUSES
        : SWAP_OUT_STATUSES.filter((entry) => entry.value !== 'maintenance'),
);
const statusLabel = computed(
    () => SWAP_OUT_STATUSES.find((entry) => entry.value === outStatus.value)?.label ?? '',
);
const busy = computed(() => progress.value !== null);
const missing = computed(() => bulkSwapMissingText(plan.value, outStatus.value !== null));
const canSwap = computed(() => missing.value === null && !busy.value);
const confirmText = computed(() => bulkSwapConfirmText(plan.value, statusLabel.value));

const unsaved = computed(
    () =>
        busy.value ||
        entries.value.length > 0 ||
        code.value.trim() !== '' ||
        comment.value.trim() !== '',
);
useUnsavedInput(() => unsaved.value);

// Vorschläge beim Tippen (wie „Verleihen“); im Modus `server` vom Server, 300 ms nach dem letzten Tastendruck.
const SERVER_SEARCH_DELAY_MS = 300;
const serverHits = shallowRef<readonly DeviceListItem[]>([]);
let serverTimer: ReturnType<typeof setTimeout> | undefined;
let serverRun = 0;
watch(code, (text) => {
    clearTimeout(serverTimer);
    serverRun += 1;
    serverHits.value = [];
    if (deviceStore.state.mode !== 'server' || text.trim() === '') {
        return;
    }
    const current = serverRun;
    serverTimer = setTimeout(() => {
        void deviceStore.searchServer(text, 50).then((result) => {
            if (current === serverRun && result.ok) {
                serverHits.value = result.data.hits;
            }
        });
    }, SERVER_SEARCH_DELAY_MS);
});
onBeforeUnmount(() => {
    clearTimeout(serverTimer);
});
const chosenIds = computed(() => entries.value.map((entry) => entry.id));
const suggestions = computed(() =>
    lendSuggestions(
        deviceStore.state.mode === 'server' ? serverHits.value : deviceStore.state.devices,
        code.value,
        chosenIds.value,
    ),
);

type AddOutcome =
    { readonly added: boolean; readonly message: string } | { readonly error: ApiError };

const NOT_FOUND = 'Keine Ausrüstung mit diesem Code gefunden.';

function add(found: DeviceListItem): AddOutcome {
    const device = deviceStore.find(found.id) ?? found;
    if (entries.value.some((entry) => entry.id === device.id)) {
        return { added: false, message: `${device.identifier} steht schon in der Liste.` };
    }
    if (entries.value.length >= BULK_SWAP_MAX_DEVICES) {
        return {
            added: false,
            message: `Höchstens ${String(BULK_SWAP_MAX_DEVICES)} Ausrüstungen auf einmal.`,
        };
    }
    entries.value = [...entries.value, device];
    pairErrors.value = new Map();
    receipt.value = [];
    const found2 = classifyForSwap(device, locationStore.state.locations, usedOnly.value);
    return { added: found2.role !== 'blocked', message: addedText(device, found2) };
}

async function addByCode(text: string): Promise<AddOutcome> {
    const found = await deviceStore.findByCode(text);
    if (!found.ok) {
        return { error: found.error };
    }
    return found.data === null ? { added: false, message: NOT_FOUND } : add(found.data);
}

/** Getippt: genau (Nummer, Scan-Code), sonst der einzige Treffer der besten Stufe (wie „Verleihen“). */
async function addTyped(text: string): Promise<AddOutcome> {
    const found = await deviceStore.findByCode(text);
    if (!found.ok) {
        return { error: found.error };
    }
    if (found.data !== null) {
        return add(found.data);
    }
    let source: readonly DeviceListItem[] = deviceStore.state.devices;
    if (deviceStore.state.mode === 'server') {
        const result = await deviceStore.searchServer(text, 50);
        source = result.ok ? result.data.hits : [];
    }
    const matches = lendBestMatches(source, text, chosenIds.value);
    const [only] = matches;
    if (only !== undefined && matches.length === 1) {
        return add(only);
    }
    return {
        added: false,
        message: matches.length > 1 ? chooseText(text, matches.length) : NOT_FOUND,
    };
}

async function runAdd(task: () => Promise<AddOutcome>): Promise<void> {
    if (looking.value || busy.value) {
        return;
    }
    looking.value = true;
    codeProblem.value = null;
    codeError.value = null;
    lastAdded.value = null;
    const outcome = await task();
    looking.value = false;
    if ('error' in outcome) {
        codeError.value = outcome.error;
        return;
    }
    if (outcome.message.startsWith(NOT_FOUND) || !entriesChanged(outcome)) {
        codeProblem.value = outcome.message;
        return;
    }
    code.value = '';
    lastAdded.value = outcome.message;
}

/** Nicht tauschbare stehen trotzdem in der Liste (mit Grund); nur abgelehnte Eingaben bleiben im Feld. */
function entriesChanged(outcome: { readonly added: boolean; readonly message: string }): boolean {
    return outcome.added || outcome.message.includes(' nicht tauschbar: ');
}

function addCode(): Promise<void> {
    const text = code.value.trim();
    return text === '' ? Promise.resolve() : runAdd(() => addTyped(text));
}

function pick(device: DeviceListItem): Promise<void> {
    return runAdd(() => Promise.resolve(add(device)));
}

let scanChain: Promise<void> = Promise.resolve();

function startScan(): void {
    codeProblem.value = null;
    codeError.value = null;
    scanMessage.value = null;
    scanError.value = false;
    scanning.value = true;
}

function onScanned(scanned: string): void {
    scanChain = scanChain.then(async () => {
        if (!scanning.value) {
            return;
        }
        scanMessage.value = 'Code erkannt – Ausrüstung wird gesucht …';
        scanError.value = false;
        const outcome = await addByCode(scanned);
        if ('error' in outcome) {
            scanMessage.value = errorMessage(outcome.error);
            scanError.value = true;
        } else {
            scanMessage.value = outcome.message;
            scanError.value = !outcome.added;
        }
    });
}

function remove(device: DeviceListItem): void {
    entries.value = entries.value.filter((entry) => entry.id !== device.id);
    const errors = new Map(pairErrors.value);
    errors.delete(device.id);
    pairErrors.value = errors;
}

function askSwap(): void {
    if (canSwap.value) {
        confirmOpen.value = true;
    }
}

/** Ein Paar ohne Verbindung in die Warteschlange (wie der einzelne Tausch). */
async function queuePair(
    pair: BulkSwapPair,
    status: SwapOutStatus,
    text: string,
): Promise<boolean> {
    const attempt = refs.attemptFor(pairContent(pair, status, text));
    const booking = {
        clientRef: attempt.ref,
        deviceId: pair.out.id,
        identifier: pair.out.identifier,
        deviceTypeName: pair.out.deviceType.name,
        version: pair.out.version,
        occurredAt: actionTime(attempt.at),
        swap: {
            inId: pair.in.id,
            inVersion: pair.in.version,
            inIdentifier: pair.in.identifier,
            outStatus: status,
        },
        ...(text !== '' && { comment: text }),
    };
    if (!(await bookingQueue.add(booking))) {
        return false;
    }
    deviceStore.upsert(pendingDevice(pair.out, { ...booking, state: 'waiting' }));
    return true;
}

function pairContent(pair: BulkSwapPair, status: SwapOutStatus, text: string): object {
    return {
        out: pair.out.id,
        outVersion: pair.out.version,
        in: pair.in.id,
        inVersion: pair.in.version,
        outStatus: status,
        comment: text,
    };
}

function personText(pair: BulkSwapPair, person: string | null): string {
    return person === null ? '' : ` · ${pair.in.identifier} jetzt ${person} zugeordnet`;
}

async function runSwap(): Promise<void> {
    const status = outStatus.value;
    if (status === null || !canSwap.value) {
        return;
    }
    const pairs = [...plan.value.pairs];
    const text = normalizeComment(comment.value);
    progress.value = { done: 0, total: pairs.length };
    offlineProblem.value = null;
    const errors = new Map<number, string>();
    const done: { key: string; text: string; person: string | null }[] = [];
    const finished = new Set<number>();
    const queueProblem = offlineBookingProblem(
        offlineData.syncedAt,
        bookingQueue.currentLimits,
        new Date(),
    );
    for (const pair of pairs) {
        let queued = false;
        if (isOffline.value && (queueProblem === null || connectivity.browserOffline)) {
            if (queueProblem !== null) {
                offlineProblem.value = queueProblem;
                break;
            }
            queued = await queuePair(pair, status, text);
            if (!queued) {
                errors.set(pair.out.id, 'Der Tausch ließ sich auf diesem Gerät nicht speichern.');
            }
        } else {
            const result = await swapEquipment({
                out: { id: pair.out.id, version: pair.out.version },
                in: { id: pair.in.id, version: pair.in.version },
                outStatus: status,
                ...(text !== '' && { comment: text }),
                clientRef: refs.refFor(pairContent(pair, status, text)),
            });
            if (result.ok) {
                const person = result.data.in.assignedTo?.name ?? null;
                done.push({
                    key: `${String(pair.out.id)}-${String(pair.in.id)}`,
                    text: `${pair.out.identifier} ⇄ ${pair.in.identifier} · getauscht${personText(pair, person)}`,
                    person,
                });
                finished.add(pair.out.id).add(pair.in.id);
            } else if (result.error.code === 'network' && queueProblem === null) {
                queued = await queuePair(pair, status, text);
                if (!queued) {
                    errors.set(pair.out.id, errorMessage(result.error));
                }
            } else {
                errors.set(pair.out.id, errorMessage(result.error));
            }
        }
        if (queued) {
            done.push({
                key: `${String(pair.out.id)}-${String(pair.in.id)}`,
                text: `${pair.out.identifier} ⇄ ${pair.in.identifier} · gespeichert, wird gesendet, sobald eine Verbindung besteht${personText(pair, pair.person)}`,
                person: pair.person,
            });
            finished.add(pair.out.id).add(pair.in.id);
        }
        progress.value = { done: progress.value.done + 1, total: pairs.length };
    }
    progress.value = null;
    entries.value = entries.value.filter((entry) => !finished.has(entry.id));
    pairErrors.value = errors;
    receipt.value = done;
    if (entries.value.length === 0) {
        outStatus.value = null;
        comment.value = '';
    }
    await nextTick();
    document.querySelector<HTMLElement>('[data-testid="bulk-swap-result"]')?.focus();
}
</script>

<template>
    <section class="bulk-swap" aria-labelledby="bulk-swap-heading" data-testid="bulk-swap">
        <div class="head">
            <h1 id="bulk-swap-heading">Tauschen</h1>
            <button
                class="btn"
                type="button"
                :disabled="busy"
                data-testid="bulk-swap-close"
                @click="emit('close')"
            >
                Zurück zur Suche
            </button>
        </div>
        <p class="hint">
            Erfassen Sie die Ausrüstung vom Fahrzeug und ihren Ersatz aus dem Lager – in beliebiger
            Reihenfolge. Die App bildet Paare aus gleichem Typ, deren Merkmale nach den Tauschregeln
            passen.
        </p>

        <div
            v-if="receipt.length > 0"
            class="notice notice-success"
            role="status"
            tabindex="-1"
            data-testid="bulk-swap-result"
        >
            <p>{{ receipt.length === 1 ? '1 Paar' : `${receipt.length} Paare` }} getauscht:</p>
            <ul class="plain">
                <li v-for="entry in receipt" :key="entry.key" data-testid="bulk-swap-receipt">
                    {{ entry.text }}
                </li>
            </ul>
        </div>

        <form class="add" @submit.prevent="addCode">
            <label class="field-label" for="bulk-swap-code">Nummer oder Code</label>
            <div class="add-row">
                <input
                    id="bulk-swap-code"
                    v-model="code"
                    class="input"
                    type="search"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    enterkeyhint="done"
                    :disabled="busy"
                    data-testid="bulk-swap-code"
                />
                <button class="btn" type="submit" :disabled="looking || busy">Hinzufügen</button>
            </div>
            <ul v-if="suggestions.length > 0" class="suggestions" aria-label="Vorschläge">
                <li v-for="device in suggestions" :key="device.id">
                    <button
                        class="btn suggestion"
                        type="button"
                        data-testid="bulk-swap-suggestion"
                        @click="pick(device)"
                    >
                        <span class="identifier">{{ device.identifier }}</span>
                        <span class="where"
                            >{{ kindText(device) }} · {{ device.location.path }}</span
                        >
                    </button>
                </li>
            </ul>
            <p v-if="lastAdded !== null" class="hint" role="status" data-testid="bulk-swap-added">
                {{ lastAdded }}
            </p>
            <p
                v-if="codeProblem !== null"
                class="field-error"
                role="alert"
                data-testid="bulk-swap-problem"
            >
                {{ codeProblem }}
            </p>
            <ErrorNotice v-if="codeError !== null" :error="codeError" />
            <button
                class="btn"
                type="button"
                :disabled="busy"
                data-testid="bulk-swap-scan"
                @click="startScan"
            >
                Mit der Kamera scannen
            </button>
        </form>

        <section v-if="plan.pairs.length > 0" class="group" aria-labelledby="bulk-swap-pairs">
            <h2 id="bulk-swap-pairs" class="group-heading">Paare ({{ plan.pairs.length }})</h2>
            <ul class="plain list" data-testid="bulk-swap-pairs">
                <li
                    v-for="pair in plan.pairs"
                    :key="pair.out.id"
                    class="row"
                    data-testid="bulk-swap-pair"
                >
                    <div class="pair">
                        <div class="side">
                            <span class="label">heraus</span>
                            <span class="identifier">{{ pair.out.identifier }}</span>
                            <span class="where">{{ pair.out.location.path }}</span>
                            <button
                                class="btn btn-small"
                                type="button"
                                :disabled="busy"
                                :aria-label="`${pair.out.identifier} entfernen`"
                                @click="remove(pair.out)"
                            >
                                Entfernen
                            </button>
                        </div>
                        <span class="arrow" aria-hidden="true">⇄</span>
                        <div class="side">
                            <span class="label">Ersatz</span>
                            <span class="identifier">{{ pair.in.identifier }}</span>
                            <span class="where">{{ pair.in.location.path }}</span>
                            <button
                                class="btn btn-small"
                                type="button"
                                :disabled="busy"
                                :aria-label="`${pair.in.identifier} entfernen`"
                                @click="remove(pair.in)"
                            >
                                Entfernen
                            </button>
                        </div>
                    </div>
                    <span class="where">{{ kindText(pair.out) }}</span>
                    <span v-if="pair.person !== null" class="person" data-testid="bulk-swap-person">
                        Zuordnung geht über: {{ pair.in.identifier }} gehört danach
                        {{ pair.person }}
                    </span>
                    <p
                        v-if="pairErrors.has(pair.out.id)"
                        class="field-error"
                        role="alert"
                        data-testid="bulk-swap-pair-error"
                    >
                        {{ pairErrors.get(pair.out.id) }}
                    </p>
                </li>
            </ul>
        </section>

        <section v-if="plan.unpaired.length > 0" class="group" aria-labelledby="bulk-swap-unpaired">
            <h2 id="bulk-swap-unpaired" class="group-heading">
                Ohne passenden Partner ({{ plan.unpaired.length }})
            </h2>
            <ul class="plain list" data-testid="bulk-swap-unpaired">
                <li v-for="entry in plan.unpaired" :key="entry.device.id" class="row single">
                    <span class="text">
                        <span class="identifier">{{ entry.device.identifier }}</span>
                        <span class="where"
                            >{{ entry.role === 'out' ? 'heraus' : 'Ersatz' }} ·
                            {{ entry.device.location.path }}</span
                        >
                        <span class="warn">{{ entry.reason }}</span>
                    </span>
                    <button
                        class="btn btn-small"
                        type="button"
                        :disabled="busy"
                        :aria-label="`${entry.device.identifier} entfernen`"
                        @click="remove(entry.device)"
                    >
                        Entfernen
                    </button>
                </li>
            </ul>
        </section>

        <section v-if="plan.blocked.length > 0" class="group" aria-labelledby="bulk-swap-blocked">
            <h2 id="bulk-swap-blocked" class="group-heading">
                Nicht tauschbar ({{ plan.blocked.length }})
            </h2>
            <ul class="plain list" data-testid="bulk-swap-blocked">
                <li v-for="entry in plan.blocked" :key="entry.device.id" class="row single">
                    <span class="text">
                        <span class="identifier">{{ entry.device.identifier }}</span>
                        <span class="warn">{{ entry.reason }}</span>
                    </span>
                    <button
                        class="btn btn-small"
                        type="button"
                        :disabled="busy"
                        :aria-label="`${entry.device.identifier} entfernen`"
                        @click="remove(entry.device)"
                    >
                        Entfernen
                    </button>
                </li>
            </ul>
        </section>

        <template v-if="plan.pairs.length > 0 || plan.unpaired.length > 0">
            <div class="field" role="group" aria-label="Zustand der alten Ausrüstung">
                <span class="field-label">Zustand der alten Ausrüstung (gilt für alle)</span>
                <div class="states">
                    <button
                        v-for="entry in statuses"
                        :key="entry.value"
                        class="btn state"
                        :class="[
                            `state-${entry.value}`,
                            { 'is-chosen': outStatus === entry.value },
                        ]"
                        type="button"
                        :aria-pressed="outStatus === entry.value"
                        :disabled="busy"
                        :data-testid="`bulk-swap-state-${entry.value}`"
                        @click="outStatus = entry.value"
                    >
                        {{ entry.label }}
                    </button>
                </div>
            </div>
            <label class="field">
                <span class="field-label">Kommentar (optional, für alle)</span>
                <input
                    v-model="comment"
                    class="input"
                    type="text"
                    autocomplete="off"
                    :maxlength="MAX_COMMENT_LENGTH"
                    :disabled="busy"
                />
            </label>
        </template>

        <p
            v-if="offlineProblem !== null"
            class="notice notice-error"
            role="alert"
            data-testid="bulk-swap-offline-problem"
        >
            {{ offlineProblem }}
        </p>

        <div class="foot">
            <p v-if="progress !== null" class="hint" role="status" data-testid="bulk-swap-progress">
                {{ progress.done }} von {{ progress.total }} getauscht …
            </p>
            <p v-else-if="missing !== null" class="hint" data-testid="bulk-swap-missing">
                {{ missing }}
            </p>
            <button
                class="btn btn-primary"
                type="button"
                :disabled="!canSwap"
                data-testid="bulk-swap-submit"
                @click="askSwap"
            >
                Jetzt tauschen{{ plan.pairs.length > 0 ? ` (${plan.pairs.length})` : '' }}
            </button>
        </div>

        <ConfirmDialog
            v-model:open="confirmOpen"
            :title="
                plan.pairs.length === 1
                    ? '1 Paar tauschen?'
                    : `${plan.pairs.length} Paare tauschen?`
            "
            :description="confirmText"
            confirm-label="Jetzt tauschen"
            @confirm="runSwap"
        />

        <CodeScanner
            v-if="scanning"
            continuous
            close-label="Fertig"
            :message="scanMessage"
            :message-error="scanError"
            @detected="onScanned"
            @close="scanning = false"
        />
    </section>
</template>

<style scoped>
.bulk-swap {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.head h1 {
    margin: 0;
    font-size: var(--font-size-xl);
}

.hint {
    margin: 0;
    color: var(--muted);
}

.add {
    display: flex;
    flex-direction: column;
    gap: 6px;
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

.plain {
    margin: 0;
    padding: 0;
    list-style: none;
}

.suggestions {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.suggestion {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    width: 100%;
    text-align: left;
}

.group {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.group-heading {
    margin: 0;
    font-size: var(--font-size-lg);
    color: var(--text-secondary);
}

.list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.row {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 10px;
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-md, 8px);
    background: var(--surface);
}

.row.single {
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
}

.text {
    display: flex;
    flex: 1 1 12em;
    flex-direction: column;
    min-width: 0;
    overflow-wrap: anywhere;
}

.pair {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.side {
    display: flex;
    flex: 1 1 10em;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    min-width: 0;
    overflow-wrap: anywhere;
}

.arrow {
    font-size: var(--font-size-xl);
    color: var(--muted);
}

.label {
    font-size: var(--font-size-sm, 13px);
    color: var(--muted);
    text-transform: uppercase;
}

.identifier {
    font-weight: var(--font-weight-semibold);
}

.where {
    color: var(--ink-muted);
}

.warn {
    color: var(--status-defective-fg);
}

.person {
    font-weight: var(--font-weight-semibold);
}

.states {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.state {
    min-height: 48px;
}

.state.is-chosen {
    font-weight: var(--font-weight-bold);
}

.state-used.is-chosen {
    border-color: var(--status-used-fg);
    background: var(--status-used-bg);
    color: var(--status-used-fg);
}

.state-defective.is-chosen {
    border-color: var(--status-defective-fg);
    background: var(--status-defective-bg);
    color: var(--status-defective-fg);
}

.state-maintenance.is-chosen {
    border-color: var(--status-maintenance-fg);
    background: var(--status-maintenance-bg);
    color: var(--status-maintenance-fg);
}

.foot {
    position: sticky;
    bottom: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 10px 0;
    background: var(--bg);
}
</style>
