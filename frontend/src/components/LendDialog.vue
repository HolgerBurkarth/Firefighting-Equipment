<script setup lang="ts">
import { computed, ref, shallowRef, useId, watch } from 'vue';
import type { ApiError } from '../api/client';
import type { DeviceListItem } from '../api/devices';
import type { LoanPlace, LoanReason } from '../api/loans';
import { errorMessage } from '../auth/errorMessages';
import { deviceStore, lendEquipment } from '../data';
import { MAX_COMMENT_LENGTH } from '../data/booking';
import type { BulkRun } from '../data/deviceBulk';
import { DATE_MAX, DATE_MIN, dateProblem, parseDateInput } from '../data/deviceForm';
import { localDateKey } from '../data/changeTime';
import {
    chooseText,
    lendBestMatches,
    lendProblem,
    lendSuggestions,
    REASON_MAX_LENGTH,
    reasonProblem,
    type LendCandidate,
    type LendKind,
} from '../data/loans';
import { useNow } from '../runtime/now';
import { useUnsavedInput } from '../runtime/unsavedInput';
import AppSelect, { type SelectOption } from './AppSelect.vue';
import CodeScanner from './CodeScanner.vue';
import ErrorNotice from './ErrorNotice.vue';
import FormDialog from './FormDialog.vue';

/**
 * „Verleihen“ (Phase 2, P2.5; POST loans): Ausrüstung per Nummer oder Scan-Code (Handscanner tippt, Enter
 * fügt hinzu) sammeln, Leihnehmer („Ausgeliehen an“), Ansprechpartner, „Rückgabe bis“ und Kommentar. Größere
 * Mengen gehen in Blöcken; solange zeigt das Fenster den Fortschritt.
 *
 * Seit 01.12.2026 (Wunsch Feuerwehr): Beim Tippen erscheinen Vorschläge (`lendSuggestions`, gestuft wie
 * „Suchen“; im Modus `server` 300 ms nach dem letzten Tastendruck vom Server), Antippen fügt hinzu. „Mit der
 * Kamera scannen“ öffnet den Scanner im Dauer-Modus: jeder gelesene Code kommt in die Liste, das Fenster ist
 * solange verborgen (Eingaben bleiben) und erscheint mit „Fertig“ wieder.
 *
 * Seit 04.12.2026 (Wunsch Phil): Gibt es einen Standort „Außer Haus“ (`awayLocation`), wählt man zuerst die Art:
 * „An einen Standort“ (wie bisher, ohne Grund) oder „Außer Haus“ (Lehrgang, Übung, Reparatur …): dann ist der Grund
 * Pflicht; die gepflegten Vorschläge (`reasons`) füllen das Feld, freier Text geht immer.
 */
const props = defineProps<{
    borrowers: readonly LoanPlace[];
    awayLocation: LoanPlace | null;
    reasons: readonly LoanReason[];
    borrowerLabel: string;
    returnFocus: HTMLElement | null;
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ done: [run: BulkRun, borrower: LoanPlace | null] }>();

const id = useId();
const code = ref('');
const candidates = ref<LendCandidate[]>([]);
const codeProblem = ref<string | null>(null);
const codeError = ref<ApiError | null>(null);
const looking = ref(false);
const borrowerId = ref('');
const kind = ref<LendKind>('place');
const reason = ref('');
const contact = ref('');
const due = ref('');
const comment = ref('');
const touched = ref(false);
const progress = ref<{ done: number; total: number } | null>(null);
const scanning = ref(false);
const scanMessage = ref<string | null>(null);
const scanError = ref(false);

/** Wartezeit nach dem letzten Tastendruck, bevor der Server sucht (Modus `server`). */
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

const suggestions = computed(() =>
    lendSuggestions(
        deviceStore.state.mode === 'server' ? serverHits.value : deviceStore.state.devices,
        code.value,
        candidates.value.map((entry) => entry.id),
    ),
);

watch(open, (value) => {
    if (value) {
        void deviceStore.refresh('open');
        scanning.value = false;
        scanMessage.value = null;
        scanError.value = false;
        code.value = '';
        candidates.value = [];
        codeProblem.value = null;
        codeError.value = null;
        borrowerId.value = '';
        kind.value = props.borrowers.length === 0 && props.awayLocation !== null ? 'away' : 'place';
        reason.value = '';
        contact.value = '';
        due.value = '';
        comment.value = '';
        touched.value = false;
        progress.value = null;
    }
});

const busy = computed(() => progress.value !== null);
const dialogOpen = computed({
    // Solange der Scanner läuft, ist das Fenster verborgen (seine Eingaben bleiben).
    get: () => open.value && !scanning.value,
    set: (value: boolean) => {
        if (!busy.value) {
            open.value = value;
        }
    },
});

const options = computed((): SelectOption[] =>
    props.borrowers.map((place) => ({ value: String(place.id), label: place.name })),
);
const dueProblem = computed(() => dateProblem(due.value));
const now = useNow();
/** Nur ein Hinweis, kein Fehler (Benutzertest Gerätewart am Handy, G6): z. B. ein Tippfehler im Jahr. */
const duePast = computed(() => {
    const date = parseDateInput(due.value);
    return typeof date === 'string' && date < localDateKey(now.value);
});
const away = computed(() => kind.value === 'away' && props.awayLocation !== null);
const activeReasons = computed(() => props.reasons.filter((entry) => entry.active));
const reasonError = computed(() => (away.value ? reasonProblem(reason.value, true) : null));
const problem = computed(
    () =>
        lendProblem(
            candidates.value,
            away.value ? String(props.awayLocation?.id ?? '') : borrowerId.value,
            contact.value,
        ) ??
        reasonError.value ??
        dueProblem.value,
);

const unsaved = computed(
    () =>
        busy.value ||
        (open.value &&
            (candidates.value.length > 0 ||
                code.value.trim() !== '' ||
                reason.value.trim() !== '' ||
                contact.value.trim() !== '' ||
                due.value !== '' ||
                comment.value.trim() !== '')),
);
useUnsavedInput(() => unsaved.value);

type AddOutcome =
    { readonly added: boolean; readonly message: string } | { readonly error: ApiError };

const NOT_FOUND = 'Keine Ausrüstung mit diesem Code gefunden.';

/** Holt den aktuellen Stand (die Version muss stimmen) und nimmt die Ausrüstung in die Liste. */
async function addById(id: number): Promise<AddOutcome> {
    const current = await deviceStore.fetchCurrent(id);
    if (!current.ok) {
        return { error: current.error };
    }
    const device = current.data;
    if (device.status === 'retired') {
        return {
            added: false,
            message: `${device.identifier} ist ausgesondert und lässt sich nicht verleihen.`,
        };
    }
    if (candidates.value.some((entry) => entry.id === device.id)) {
        return { added: false, message: `${device.identifier} steht schon in der Liste.` };
    }
    candidates.value = [
        ...candidates.value,
        {
            id: device.id,
            version: device.version,
            identifier: device.identifier,
            typeName: device.deviceType.name,
        },
    ];
    return {
        added: true,
        message: `${device.identifier} (${device.deviceType.name}) hinzugefügt.`,
    };
}

async function addByCode(text: string): Promise<AddOutcome> {
    const found = await deviceStore.findByCode(text);
    if (!found.ok) {
        return { error: found.error };
    }
    return found.data === null ? { added: false, message: NOT_FOUND } : addById(found.data.id);
}

/**
 * Getippt und Enter bzw. „Hinzufügen“: zuerst genau (Nummer oder Scan-Code), sonst die beste Stufe der Vorschläge:
 * genau eine Ausrüstung → übernehmen („12“ → MA 12), mehrere → antippen lassen (Anmerkung Phil, 01.12.2026).
 */
async function addTyped(text: string): Promise<AddOutcome> {
    const found = await deviceStore.findByCode(text);
    if (!found.ok) {
        return { error: found.error };
    }
    if (found.data !== null) {
        return addById(found.data.id);
    }
    let source: readonly DeviceListItem[] = deviceStore.state.devices;
    if (deviceStore.state.mode === 'server') {
        const result = await deviceStore.searchServer(text, 50);
        source = result.ok ? result.data.hits : [];
    }
    const matches = lendBestMatches(
        source,
        text,
        candidates.value.map((entry) => entry.id),
    );
    const [only] = matches;
    if (only !== undefined && matches.length === 1) {
        return addById(only.id);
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
    const outcome = await task();
    looking.value = false;
    if ('error' in outcome) {
        codeError.value = outcome.error;
    } else if (outcome.added) {
        code.value = '';
    } else {
        codeProblem.value = outcome.message;
    }
}

function addCode(): Promise<void> {
    const text = code.value.trim();
    return text === '' ? Promise.resolve() : runAdd(() => addTyped(text));
}

function pick(device: DeviceListItem): Promise<void> {
    return runAdd(() => addById(device.id));
}

/** Gelesene Codes nacheinander verarbeiten (ein schneller zweiter Code wartet auf den ersten). */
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

function stopScan(): void {
    scanning.value = false;
}

function remove(entry: LendCandidate): void {
    candidates.value = candidates.value.filter((candidate) => candidate.id !== entry.id);
}

async function submit(): Promise<void> {
    touched.value = true;
    if (problem.value !== null || busy.value) {
        return;
    }
    const dueDate = parseDateInput(due.value);
    if (dueDate === undefined) {
        return;
    }
    const borrower = away.value
        ? props.awayLocation
        : (props.borrowers.find((place) => String(place.id) === borrowerId.value) ?? null);
    if (borrower === null) {
        return;
    }
    const reasonText = away.value ? reason.value.trim().replace(/\s+/g, ' ') : '';
    progress.value = { done: 0, total: candidates.value.length };
    const contactText = contact.value.trim().replace(/\s+/g, ' ');
    const commentText = comment.value.trim().replace(/\s+/g, ' ');
    const run = await lendEquipment(
        candidates.value,
        {
            borrowerLocationId: borrower.id,
            ...(contactText !== '' && { contact: contactText }),
            ...(dueDate !== null && { dueBackOn: dueDate }),
            ...(commentText !== '' && { comment: commentText }),
            ...(reasonText !== '' && { reason: reasonText }),
        },
        (done, total) => {
            progress.value = { done, total };
        },
    );
    progress.value = null;
    open.value = false;
    emit('done', run, borrower);
}
</script>

<template>
    <FormDialog
        v-model:open="dialogOpen"
        :unsaved="unsaved"
        title="Verleihen"
        description="Die Ausrüstung wird auf den Leihnehmer gebucht; jede erhält einen eigenen Eintrag im Verlauf."
        submit-label="Verleihen"
        :busy="busy"
        :can-submit="!touched || problem === null"
        :return-focus="returnFocus"
        @submit="submit"
    >
        <div class="field">
            <label class="field-label" :for="`${id}-code`">Nummer oder Scan-Code</label>
            <div class="add-row">
                <input
                    :id="`${id}-code`"
                    v-model="code"
                    class="input"
                    type="text"
                    autocomplete="off"
                    :disabled="busy"
                    :aria-describedby="codeProblem !== null ? `${id}-code-error` : undefined"
                    :aria-invalid="codeProblem !== null"
                    data-testid="lend-code"
                    @keydown.enter.prevent="addCode"
                />
                <button
                    class="btn"
                    type="button"
                    :disabled="busy || looking || code.trim() === ''"
                    data-testid="lend-add"
                    @click="addCode"
                >
                    Hinzufügen
                </button>
            </div>
            <ul
                v-if="suggestions.length > 0"
                class="suggestions"
                aria-label="Vorschläge"
                data-testid="lend-suggestions"
            >
                <li v-for="device in suggestions" :key="device.id">
                    <button
                        class="suggestion"
                        type="button"
                        :disabled="busy || looking"
                        data-testid="lend-suggestion"
                        @click="pick(device)"
                    >
                        <span class="identifier">{{ device.identifier }}</span>
                        <span class="type">{{ device.deviceType.name }}</span>
                        <span class="place">{{ device.location.path }}</span>
                    </button>
                </li>
            </ul>
            <button
                class="btn scan-button"
                type="button"
                :disabled="busy"
                data-testid="lend-scan"
                @click="startScan"
            >
                Mit der Kamera scannen
            </button>
            <p v-if="codeProblem !== null" :id="`${id}-code-error`" class="field-error">
                {{ codeProblem }}
            </p>
            <ErrorNotice v-if="codeError !== null" :error="codeError" />
        </div>

        <ul v-if="candidates.length > 0" class="candidates" data-testid="lend-list">
            <li v-for="entry in candidates" :key="entry.id">
                <span class="identifier">{{ entry.identifier }}</span>
                <span class="type">{{ entry.typeName }}</span>
                <button
                    class="btn btn-small"
                    type="button"
                    :disabled="busy"
                    :aria-label="`${entry.identifier} entfernen`"
                    @click="remove(entry)"
                >
                    Entfernen
                </button>
            </li>
        </ul>
        <p v-else class="field-hint">Noch keine Ausrüstung hinzugefügt.</p>

        <fieldset v-if="awayLocation !== null" class="field kind" data-testid="lend-kind">
            <legend class="field-label">Art des Verleihs</legend>
            <label class="check">
                <input
                    v-model="kind"
                    type="radio"
                    value="place"
                    :name="`${id}-kind`"
                    :disabled="busy || borrowers.length === 0"
                    data-testid="lend-kind-place"
                />
                An einen Standort ({{ borrowerLabel }})
            </label>
            <label class="check">
                <input
                    v-model="kind"
                    type="radio"
                    value="away"
                    :name="`${id}-kind`"
                    :disabled="busy"
                    data-testid="lend-kind-away"
                />
                Außer Haus (Lehrgang, Übung, Reparatur …)
            </label>
        </fieldset>
        <div v-if="away" class="field">
            <label class="field-label" :for="`${id}-reason`">Grund</label>
            <input
                :id="`${id}-reason`"
                v-model="reason"
                class="input"
                type="text"
                autocomplete="off"
                :maxlength="REASON_MAX_LENGTH"
                :disabled="busy"
                :aria-invalid="touched && reasonError !== null"
                data-testid="lend-reason"
            />
            <div
                v-if="activeReasons.length > 0"
                class="reason-chips"
                role="group"
                aria-label="Vorschläge für den Grund"
            >
                <button
                    v-for="entry in activeReasons"
                    :key="entry.id"
                    class="btn btn-small"
                    type="button"
                    :aria-pressed="reason.trim() === entry.name"
                    :disabled="busy"
                    data-testid="lend-reason-chip"
                    @click="reason = entry.name"
                >
                    {{ entry.name }}
                </button>
            </div>
            <p v-if="touched && reasonError !== null" class="field-error">{{ reasonError }}</p>
        </div>
        <div v-else class="field">
            <AppSelect
                v-model="borrowerId"
                :label="borrowerLabel"
                :options="options"
                placeholder="Bitte wählen"
            />
        </div>
        <label class="field">
            <span class="field-label">Ansprechpartner (optional)</span>
            <input
                v-model="contact"
                class="input"
                type="text"
                autocomplete="off"
                maxlength="100"
                :disabled="busy"
            />
        </label>
        <label class="field">
            <span class="field-label">Rückgabe bis (optional)</span>
            <input
                v-model="due"
                class="input"
                type="date"
                :min="DATE_MIN"
                :max="DATE_MAX"
                :disabled="busy"
                :aria-invalid="touched && dueProblem !== null"
            />
            <p v-if="touched && dueProblem !== null" class="field-error">{{ dueProblem }}</p>
            <p v-else-if="duePast" class="field-warning" data-testid="due-past">
                Dieses Datum liegt in der Vergangenheit.
            </p>
        </label>
        <label class="field">
            <span class="field-label">Kommentar für den Verlauf (optional)</span>
            <input
                v-model="comment"
                class="input"
                type="text"
                autocomplete="off"
                :disabled="busy"
                :maxlength="MAX_COMMENT_LENGTH"
            />
        </label>
        <p
            v-if="touched && problem !== null && dueProblem === null && reasonError === null"
            class="field-error"
            role="alert"
        >
            {{ problem }}
        </p>
        <p v-if="progress !== null" class="progress" role="status" data-testid="bulk-progress">
            {{ progress.done }} von {{ progress.total }} gesendet …
        </p>
    </FormDialog>
    <CodeScanner
        v-if="scanning"
        continuous
        close-label="Fertig"
        :message="scanMessage"
        :message-error="scanError"
        @detected="onScanned"
        @close="stopScan"
    />
</template>

<style scoped>
.add-row {
    display: flex;
    gap: 8px;
}

.add-row .input {
    flex: 1 1 auto;
    /* Ohne min-width: 0 behält das Feld seine Standardbreite und schiebt „Hinzufügen“ bei großer Schrift
       aus dem Fenster (G7, 125 %). */
    min-width: 0;
}

.add-row .btn {
    flex: none;
}

.suggestions {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin: 6px 0 0;
    padding: 0;
    list-style: none;
}

.suggestion {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 2px 10px;
    width: 100%;
    min-height: var(--touch-min);
    padding: 6px 10px;
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius-md);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.suggestion:hover:not(:disabled) {
    border-color: var(--accent);
}

.suggestion .place {
    color: var(--muted);
    font-size: var(--font-size-sm);
}

.kind {
    margin: 0;
    padding: 0;
    border: 0;
}

.reason-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 6px;
}

.reason-chips .btn[aria-pressed='true'] {
    border-color: var(--accent);
    font-weight: var(--font-weight-semibold);
}

.scan-button {
    align-self: flex-start;
    margin-top: 8px;
}

.candidates {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
}

.candidates li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 12px;
    min-height: var(--touch-min);
    border-top: 1px solid var(--border-subtle);
}

.identifier {
    min-width: 5em;
    font-weight: var(--font-weight-bold);
}

.type {
    flex: 1 1 6em;
    min-width: 0;
    overflow-wrap: break-word;
}

.candidates .btn {
    flex: none;
    margin-left: auto;
}

.field-hint {
    margin: 0;
    font-size: var(--font-size-sm);
    color: var(--muted);
}

.progress {
    margin: 0;
    font-weight: var(--font-weight-semibold);
}
.field-warning {
    margin: 4px 0 0;
    color: var(--status-maintenance-fg);
    font-weight: var(--font-weight-semibold);
}
</style>
