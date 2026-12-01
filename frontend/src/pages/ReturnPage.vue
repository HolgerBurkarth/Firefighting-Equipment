<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
    checkReturn,
    postReturn,
    suggestReturn,
    type ReturnCondition,
    type ReturnFound,
    type ReturnSuggestion,
} from '../api/loans';
import type { ApiError } from '../api/client';
import { errorMessage } from '../auth/errorMessages';
import CodeScanner from '../components/CodeScanner.vue';
import ErrorNotice from '../components/ErrorNotice.vue';
import {
    bestSuggestions,
    chooseText,
    conditionLabel,
    RETURN_CONDITIONS,
    returnProblem,
    returnSubmitLabel,
} from '../data/loans';
import { eventTimeText } from '../data/changeTime';
import HowToSteps from '../components/HowToSteps.vue';
import { RETURN_STEPS } from '../data/howTo';
import { takeFragmentParam } from '../runtime/fragment';
import { isTenantUnavailable, tenantState } from '../runtime/tenantState';
import { useUnsavedInput } from '../runtime/unsavedInput';

/**
 * Rückgabe ohne Anmeldung (Phase 2, P2.6; Mockup „Handy-Rückgabe“): Der QR-Code des Aushangs führt
 * hierher (`rueckgabe#schluessel=…`). Der Schlüssel erlaubt nur diese Rückgabe, sonst nichts. Die Seite gibt
 * nichts preis außer Nummer und Typ der verliehenen Ausrüstung. Ohne Verbindung geht sie nicht.
 *
 * Seit 01.12.2026 (Wunsch Feuerwehr) eine Liste: Name und Hinweis einmal oben; Ausrüstung per Nummer (mit
 * Vorschlägen vom Server, `returns/suggest`), Handscanner oder Kamera (Dauer-Scan, mehrere Codes) hinzufügen;
 * Zustand je Zeile mit gemeinsamem Standard; „Alle zurückgeben (N)“ sendet nacheinander über `POST returns`. Der
 * Beleg „Danke“ nennt alle angekommenen Teile; gescheiterte bleiben mit ihrem Fehler in der Liste.
 */
const route = useRoute();
const router = useRouter();

const KEY_STORAGE = 'ff-return-key';

function storedKey(): string | null {
    try {
        return sessionStorage.getItem(KEY_STORAGE);
    } catch {
        return null;
    }
}

// Schlüssel aus dem Fragment; danach steht er nicht mehr in der Adresszeile, übersteht aber ein Neuladen
// (sessionStorage dieses Tabs).
const linkKey = takeFragmentParam(router, route, 'schluessel');
const key = ref<string | null>(linkKey ?? storedKey());
if (linkKey !== null) {
    try {
        sessionStorage.setItem(KEY_STORAGE, linkKey);
    } catch {
        // Nur für diesen Seitenaufruf.
    }
}

/** Eine Ausrüstung der Liste. */
interface ReturnRow {
    readonly identifier: string;
    readonly deviceType: string;
    condition: ReturnCondition;
    /** Fehler beim letzten Senden (bleibt in der Liste). */
    error: string | null;
}

/** Ein angekommenes Teil für den Beleg. */
interface ReceiptRow {
    readonly identifier: string;
    readonly deviceType: string;
    readonly conditionLabel: string;
    readonly returnedAt: string | null;
}

const code = ref('');
const name = ref('');
const comment = ref('');
/** Zustände, die dieser Aushang erlaubt (vom Server mit der ersten Nummer; vorher alle drei). */
const conditions = ref<readonly ReturnCondition[]>(['ok', 'used', 'defective']);
/** Gemeinsamer Zustand: gilt für neu hinzugefügte Zeilen; ändern setzt alle Zeilen. */
const allCondition = ref<ReturnCondition>('ok');
const rows = ref<ReturnRow[]>([]);
const receipt = ref<ReceiptRow[]>([]);
const placeName = ref<string | null>(null);
/** Beleg ohne offene Zeilen: alles angekommen. */
const finished = ref(false);
const receiptComment = ref<string | null>(null);
/** Zuletzt hinzugefügte Nummer (Rückmeldung unter dem Feld). */
const added = ref<ReturnFound | null>(null);
/** „Schon zurückgegeben“ (U1): Nummer und Zeit vom Server, keine Namen. */
const alreadyReturned = ref<{ identifier: string; at: string } | null>(null);
const busy = ref(false);
const sending = ref<{ done: number; total: number } | null>(null);
const error = ref<ApiError | null>(null);
const problem = ref<string | null>(null);
const submitted = ref(false);
/** Der Link gilt nicht (mehr): Formular ausblenden. */
const keyInvalid = ref(false);
const suggestions = ref<readonly ReturnSuggestion[]>([]);
const scanning = ref(false);
const scanMessage = ref<string | null>(null);
const scanError = ref(false);

const codeInput = useTemplateRef<HTMLInputElement>('codeInput');
const nameInput = useTemplateRef<HTMLInputElement>('nameInput');

useUnsavedInput(() => !finished.value && (rows.value.length > 0 || name.value.trim() !== ''));

const formHidden = computed(() => isTenantUnavailable(tenantState.value.error));

/** Die Zustände, die dieser Aushang erlaubt (an der Sammelstelle ohne „In Ordnung“). */
const offeredConditions = computed(() =>
    RETURN_CONDITIONS.filter((entry) => conditions.value.includes(entry.value)),
);

const visibleSuggestions = computed(() =>
    suggestions.value.filter(
        (entry) => !rows.value.some((row) => row.identifier === entry.identifier),
    ),
);

watch(allCondition, (value) => {
    for (const row of rows.value) {
        row.condition = value;
    }
});

/** Wartezeit nach dem letzten Tastendruck, bevor der Server Vorschläge sucht. */
const SUGGEST_DELAY_MS = 250;
let suggestTimer: ReturnType<typeof setTimeout> | undefined;
let suggestRun = 0;

function onCodeInput(): void {
    added.value = null;
    alreadyReturned.value = null;
    clearTimeout(suggestTimer);
    suggestRun += 1;
    const text = code.value.trim();
    if (text === '' || key.value === null) {
        suggestions.value = [];
        return;
    }
    const current = suggestRun;
    const keyValue = key.value;
    suggestTimer = setTimeout(() => {
        void suggestReturn(keyValue, text).then((result) => {
            if (current === suggestRun) {
                suggestions.value = result.ok ? result.data : [];
            }
        });
    }, SUGGEST_DELAY_MS);
}

function clearSuggestions(): void {
    clearTimeout(suggestTimer);
    suggestRun += 1;
    suggestions.value = [];
}

type AddOutcome =
    | { readonly kind: 'added'; readonly found: ReturnFound }
    | { readonly kind: 'duplicate'; readonly identifier: string }
    | { readonly kind: 'already'; readonly identifier: string; readonly at: string }
    | { readonly kind: 'problem'; readonly message: string }
    | { readonly kind: 'error'; readonly error: ApiError };

function failureOutcome(failure: ApiError): AddOutcome {
    const details = failure.details;
    if (
        failure.code === 'invalid_request' &&
        details !== null &&
        typeof details['identifier'] === 'string' &&
        typeof details['returned_at'] === 'string'
    ) {
        return { kind: 'already', identifier: details['identifier'], at: details['returned_at'] };
    }
    if (failure.code === 'invalid_request' && failure.message !== null) {
        if (failure.message.includes('Rückgabe-Link')) {
            keyInvalid.value = true;
        }
        return { kind: 'problem', message: failure.message };
    }
    return { kind: 'error', error: failure };
}

/** Nummer beim Server prüfen und in die Liste nehmen. */
async function addCode(text: string): Promise<AddOutcome> {
    if (key.value === null) {
        return { kind: 'problem', message: '' };
    }
    const result = await checkReturn(key.value, text);
    if (!result.ok) {
        return failureOutcome(result.error);
    }
    const found = result.data;
    if (rows.value.some((row) => row.identifier === found.identifier)) {
        return { kind: 'duplicate', identifier: found.identifier };
    }
    conditions.value = found.conditions;
    placeName.value = found.location;
    // Standard = erster wählbarer Zustand (Sammelstelle: „Benutzt“, Runde 16).
    if (!found.conditions.includes(allCondition.value)) {
        allCondition.value = found.conditions[0] ?? 'ok';
    }
    rows.value.push({
        identifier: found.identifier,
        deviceType: found.deviceType,
        condition: allCondition.value,
        error: null,
    });
    return { kind: 'added', found };
}

/**
 * Die Nummer gibt es so nicht (z. B. „12“ statt „MA 12“, Anmerkung Phil, 01.12.2026): Vorschläge vom Server holen;
 * genau einer in der besten Stufe → ihn nehmen, mehrere → zeigen und antippen lassen.
 */
async function addClosest(text: string): Promise<AddOutcome | null> {
    if (key.value === null) {
        return null;
    }
    const result = await suggestReturn(key.value, text);
    if (!result.ok) {
        return null;
    }
    const open = result.data.filter(
        (entry) => !rows.value.some((row) => row.identifier === entry.identifier),
    );
    const best = bestSuggestions(open);
    const [only] = best;
    if (only !== undefined && best.length === 1) {
        return addCode(only.identifier);
    }
    if (best.length > 1) {
        suggestions.value = open;
        return { kind: 'problem', message: chooseText(text, best.length) };
    }
    return null;
}

async function onAdd(text = code.value.trim(), typed = true): Promise<boolean> {
    if (busy.value || key.value === null) {
        return false;
    }
    error.value = null;
    problem.value = null;
    added.value = null;
    alreadyReturned.value = null;
    if (text === '') {
        problem.value = 'Bitte geben Sie die Nummer der Ausrüstung ein.';
        codeInput.value?.focus();
        return false;
    }
    busy.value = true;
    clearSuggestions();
    let outcome = await addCode(text);
    if (typed && outcome.kind === 'problem' && !keyInvalid.value) {
        outcome = (await addClosest(text)) ?? outcome;
    }
    busy.value = false;
    switch (outcome.kind) {
        case 'added':
            added.value = outcome.found;
            code.value = '';
            codeInput.value?.focus();
            return true;
        case 'duplicate':
            problem.value = `${outcome.identifier} steht schon in der Liste.`;
            return false;
        case 'already':
            alreadyReturned.value = { identifier: outcome.identifier, at: outcome.at };
            return false;
        case 'problem':
            problem.value = outcome.message;
            return false;
        case 'error':
            error.value = outcome.error;
            return false;
    }
}

function pick(suggestion: ReturnSuggestion): void {
    void onAdd(suggestion.identifier, false);
}

function removeRow(row: ReturnRow): void {
    rows.value = rows.value.filter((entry) => entry !== row);
}

/** Gelesene Codes nacheinander verarbeiten (ein schneller zweiter Code wartet auf den ersten). */
let scanChain: Promise<void> = Promise.resolve();

function startScan(): void {
    problem.value = null;
    error.value = null;
    scanMessage.value = null;
    scanError.value = false;
    clearSuggestions();
    scanning.value = true;
}

function onScanned(scanned: string): void {
    scanChain = scanChain.then(async () => {
        if (!scanning.value) {
            return;
        }
        scanMessage.value = 'Code erkannt – Ausrüstung wird gesucht …';
        scanError.value = false;
        const outcome = await addCode(scanned);
        scanError.value = outcome.kind !== 'added';
        switch (outcome.kind) {
            case 'added':
                scanMessage.value = `${outcome.found.identifier} (${outcome.found.deviceType}) hinzugefügt.`;
                break;
            case 'duplicate':
                scanMessage.value = `${outcome.identifier} steht schon in der Liste.`;
                break;
            case 'already':
                scanMessage.value = `${outcome.identifier} wurde bereits zurückgegeben (${eventTimeText(outcome.at)}).`;
                break;
            case 'problem':
                scanMessage.value = outcome.message;
                break;
            case 'error':
                scanMessage.value = errorMessage(outcome.error);
                break;
        }
        if (keyInvalid.value) {
            scanning.value = false;
        }
    });
}

function stopScan(): void {
    scanning.value = false;
    void nextTick(() => codeInput.value?.focus());
}

async function onSubmit(): Promise<void> {
    if (busy.value || key.value === null) {
        return;
    }
    submitted.value = true;
    error.value = null;
    // Steht noch eine Nummer im Feld und die Liste ist leer, zuerst hinzufügen (wie früher „Nummer suchen“).
    if (rows.value.length === 0 && code.value.trim() !== '' && name.value.trim() !== '') {
        if (!(await onAdd())) {
            return;
        }
    }
    problem.value = returnProblem(name.value, rows.value.length);
    if (problem.value !== null) {
        (name.value.trim() === '' ? nameInput : codeInput).value?.focus();
        return;
    }
    busy.value = true;
    clearSuggestions();
    const text = comment.value.trim().replace(/\s+/g, ' ');
    const pending = [...rows.value];
    sending.value = { done: 0, total: pending.length };
    for (const row of pending) {
        row.error = null;
        const result = await postReturn({
            key: key.value,
            code: row.identifier,
            name: name.value.trim(),
            condition: row.condition,
            ...(text !== '' && { comment: text }),
        });
        if (result.ok) {
            receipt.value.push({
                identifier: result.data.identifier,
                deviceType: result.data.deviceType,
                conditionLabel: conditionLabel(row.condition),
                returnedAt: result.data.returnedAt,
            });
            placeName.value = result.data.location;
            rows.value = rows.value.filter((entry) => entry !== row);
        } else {
            const outcome = failureOutcome(result.error);
            if (outcome.kind === 'already') {
                // Schon angekommen (z. B. doppelt gesendet): gehört in den Beleg.
                receipt.value.push({
                    identifier: outcome.identifier,
                    deviceType: row.deviceType,
                    conditionLabel: 'schon zurückgegeben',
                    returnedAt: outcome.at,
                });
                rows.value = rows.value.filter((entry) => entry !== row);
            } else {
                row.error =
                    outcome.kind === 'problem' ? outcome.message : errorMessage(result.error);
            }
        }
        sending.value = { done: sending.value.done + 1, total: pending.length };
        if (keyInvalid.value) {
            break;
        }
    }
    sending.value = null;
    busy.value = false;
    receiptComment.value = text === '' ? null : text;
    if (rows.value.length === 0) {
        finished.value = true;
    }
}

function reset(): void {
    code.value = '';
    rows.value = [];
    receipt.value = [];
    finished.value = false;
    comment.value = '';
    receiptComment.value = null;
    submitted.value = false;
    error.value = null;
    problem.value = null;
    added.value = null;
    alreadyReturned.value = null;
    void nextTick(() => codeInput.value?.focus());
}
</script>

<template>
    <main class="return-page" data-testid="return-page">
        <h1>Ausrüstung zurückgeben</h1>

        <p v-if="formHidden" class="notice notice-error" role="alert">
            Diese Stadt ist nicht erreichbar. Bitte prüfen Sie den Aushang.
        </p>
        <template v-else-if="key === null || keyInvalid">
            <p class="notice notice-error" role="alert" data-testid="return-key-missing">
                {{
                    keyInvalid && problem !== null
                        ? problem
                        : 'Dieser Link ist unvollständig. Bitte scannen Sie den QR-Code des Aushangs noch einmal.'
                }}
            </p>
        </template>
        <template v-else>
            <section v-if="receipt.length > 0" class="card" data-testid="return-done" role="status">
                <h2>
                    {{
                        finished
                            ? 'Danke – Ihre Rückgabe ist angekommen'
                            : 'Angekommen – die übrigen bitte erneut senden'
                    }}
                </h2>
                <ul class="receipt" data-testid="return-receipt">
                    <li v-for="entry in receipt" :key="entry.identifier" data-testid="receipt-row">
                        <span
                            ><strong>{{ entry.identifier }}</strong> ({{ entry.deviceType }})</span
                        >
                        <span class="receipt-detail">
                            {{ entry.conditionLabel
                            }}<template v-if="entry.returnedAt !== null">
                                · {{ eventTimeText(entry.returnedAt) }}</template
                            >
                        </span>
                    </li>
                </ul>
                <p v-if="receiptComment !== null" class="receipt-line">
                    Hinweis: {{ receiptComment }}
                </p>
                <p v-if="placeName !== null" class="receipt-line">Abgelegt in „{{ placeName }}“</p>
                <template v-if="finished">
                    <p class="found">Sie müssen nichts weiter tun.</p>
                    <button
                        class="btn btn-primary"
                        type="button"
                        data-testid="return-next"
                        @click="reset"
                    >
                        Weitere Ausrüstung zurückgeben
                    </button>
                </template>
            </section>
            <form v-if="!finished" class="card" novalidate @submit.prevent="onSubmit">
                <p class="hint">
                    Ihren Namen angeben, dann jede Ausrüstung hinzufügen: Nummer eingeben, mit einem
                    Handscanner oder der Kamera einlesen. Eine Anmeldung ist nicht nötig.
                </p>
                <div class="field">
                    <label class="field-label" for="return-name">Ihr Name</label>
                    <input
                        id="return-name"
                        ref="nameInput"
                        v-model="name"
                        class="input"
                        type="text"
                        autocomplete="name"
                        maxlength="100"
                        :disabled="busy"
                        data-testid="return-name"
                        :aria-invalid="submitted && name.trim() === ''"
                    />
                </div>
                <div class="field">
                    <label class="field-label" for="return-code">Nummer der Ausrüstung</label>
                    <div class="row">
                        <input
                            id="return-code"
                            ref="codeInput"
                            v-model="code"
                            class="input"
                            type="text"
                            autocomplete="off"
                            autocapitalize="characters"
                            :disabled="busy"
                            data-testid="return-code"
                            @keydown.enter.prevent="onAdd()"
                            @input="onCodeInput"
                        />
                        <button
                            class="btn"
                            type="button"
                            :disabled="busy"
                            data-testid="return-check"
                            @click="onAdd()"
                        >
                            Hinzufügen
                        </button>
                    </div>
                    <ul
                        v-if="visibleSuggestions.length > 0 && code.trim() !== ''"
                        class="suggestions"
                        aria-label="Vorschläge"
                        data-testid="return-suggestions"
                    >
                        <li v-for="entry in visibleSuggestions" :key="entry.identifier">
                            <button
                                class="suggestion"
                                type="button"
                                :disabled="busy"
                                data-testid="return-suggestion"
                                @click="pick(entry)"
                            >
                                <strong>{{ entry.identifier }}</strong>
                                <span class="muted">{{ entry.deviceType }}</span>
                            </button>
                        </li>
                    </ul>
                    <button
                        class="btn scan-button"
                        type="button"
                        :disabled="busy"
                        data-testid="return-scan"
                        @click="startScan"
                    >
                        Mit der Kamera scannen
                    </button>
                </div>

                <p v-if="added !== null" class="found" role="status" data-testid="return-found">
                    ✓ <strong>{{ added.identifier }}</strong> · {{ added.deviceType }} – wird in „{{
                        added.location
                    }}“ abgegeben.
                </p>
                <p
                    v-if="alreadyReturned !== null"
                    class="found"
                    role="status"
                    data-testid="return-already"
                >
                    <strong>{{ alreadyReturned.identifier }}</strong> wurde bereits zurückgegeben
                    ({{ eventTimeText(alreadyReturned.at) }}). Sie müssen nichts weiter tun.
                </p>

                <template v-if="rows.length > 0">
                    <fieldset class="field conditions">
                        <legend class="field-label">
                            {{ rows.length > 1 ? 'Zustand (für alle)' : 'Zustand' }}
                        </legend>
                        <label v-for="entry in offeredConditions" :key="entry.value" class="check">
                            <input
                                v-model="allCondition"
                                type="radio"
                                name="return-condition"
                                :value="entry.value"
                                :disabled="busy"
                            />
                            {{ entry.label }}
                        </label>
                    </fieldset>
                    <div class="field">
                        <h2 class="field-label list-title">
                            Zurückgeben ({{ String(rows.length) }})
                        </h2>
                        <ul class="rows" data-testid="return-list">
                            <li
                                v-for="row in rows"
                                :key="row.identifier"
                                class="return-row"
                                data-testid="return-row"
                            >
                                <div class="row-head">
                                    <span class="row-name">
                                        <strong>{{ row.identifier }}</strong>
                                        <span class="muted">{{ row.deviceType }}</span>
                                    </span>
                                    <button
                                        class="btn btn-small"
                                        type="button"
                                        :disabled="busy"
                                        :aria-label="`${row.identifier} entfernen`"
                                        @click="removeRow(row)"
                                    >
                                        Entfernen
                                    </button>
                                </div>
                                <div
                                    v-if="rows.length > 1 && offeredConditions.length > 1"
                                    class="row-conditions"
                                    role="group"
                                    :aria-label="`Zustand von ${row.identifier}`"
                                >
                                    <button
                                        v-for="entry in offeredConditions"
                                        :key="entry.value"
                                        class="btn btn-small condition-button"
                                        type="button"
                                        :aria-pressed="row.condition === entry.value"
                                        :disabled="busy"
                                        @click="row.condition = entry.value"
                                    >
                                        {{ entry.label }}
                                    </button>
                                </div>
                                <p
                                    v-if="row.error !== null"
                                    class="row-error"
                                    role="alert"
                                    data-testid="return-row-error"
                                >
                                    {{ row.error }}
                                </p>
                            </li>
                        </ul>
                    </div>
                </template>
                <div class="field">
                    <label class="field-label" for="return-comment">Hinweis (optional)</label>
                    <input
                        id="return-comment"
                        v-model="comment"
                        class="input"
                        type="text"
                        autocomplete="off"
                        maxlength="500"
                        :disabled="busy"
                    />
                </div>
                <button
                    class="btn btn-primary"
                    type="submit"
                    :disabled="busy"
                    data-testid="return-submit"
                >
                    {{ sending !== null ? 'Wird gesendet …' : returnSubmitLabel(rows.length) }}
                </button>
                <p
                    v-if="sending !== null"
                    class="progress"
                    role="status"
                    data-testid="return-progress"
                >
                    {{ sending.done }} von {{ sending.total }} gesendet …
                </p>

                <p
                    v-if="problem !== null"
                    class="notice notice-error"
                    role="alert"
                    data-testid="return-problem"
                >
                    {{ problem }}
                </p>
                <ErrorNotice v-if="error !== null" :error="error" />
            </form>
            <!-- Die Bilder unter dem Formular und einklappbar (U22): das Formular steht zuerst im Bild. -->
            <details v-if="!finished" class="card steps" data-testid="return-steps">
                <summary>So geht die Rückgabe (mit Bildern)</summary>
                <HowToSteps :steps="RETURN_STEPS" variant="screen" />
            </details>
        </template>
        <CodeScanner
            v-if="scanning"
            continuous
            close-label="Fertig"
            :message="scanMessage"
            :message-error="scanError"
            @detected="onScanned"
            @close="stopScan"
        />
    </main>
</template>

<style scoped>
.return-page {
    display: flex;
    flex-direction: column;
    gap: 16px;
    box-sizing: border-box;
    width: 100%;
    max-width: 560px;
    margin: 0 auto;
    padding: 16px;
}

.card {
    display: flex;
    flex-direction: column;
    gap: 14px;
    padding: 16px;
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    background: var(--surface);
}

.card h2 {
    margin: 0;
    font-size: var(--font-size-lg);
}

.hint {
    margin: 0;
    color: var(--muted);
}

.row {
    display: flex;
    gap: 8px;
}

.row .input {
    flex: 1 1 0;
    width: 0;
    min-width: 0;
}

.muted {
    color: var(--muted);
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

.scan-button {
    align-self: flex-start;
    margin-top: 8px;
}

.found {
    margin: 0;
    color: var(--status-ready-fg);
}

.conditions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 18px;
    border: 0;
}

.list-title {
    margin: 0;
}

.rows {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
}

.return-row {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 8px 0;
    border-top: 1px solid var(--border-subtle);
}

.row-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px 12px;
    min-height: var(--touch-min);
}

.row-name {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 8px;
    min-width: 0;
}

.row-conditions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.condition-button {
    min-height: var(--touch-min);
}

.condition-button[aria-pressed='true'] {
    border-color: var(--accent);
    background: var(--accent);
    color: var(--on-accent);
}

.row-error {
    margin: 0;
    color: var(--status-defective-fg);
    font-weight: var(--font-weight-semibold);
}

.progress {
    margin: 0;
    font-weight: var(--font-weight-semibold);
}

.receipt {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.receipt li {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 10px;
    overflow-wrap: anywhere;
}

.receipt-detail,
.receipt-line {
    color: var(--muted);
}

.receipt-line {
    margin: 0;
    overflow-wrap: anywhere;
}

.steps summary {
    min-height: var(--touch-min);
    display: flex;
    align-items: center;
    cursor: pointer;
    font-weight: var(--font-weight-semibold);
}
</style>
