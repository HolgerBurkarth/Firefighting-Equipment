import { apiRequest, isRecord, type ApiResult } from './client';
import { parseBulkResponse, type BulkResponse } from './deviceBulk';
import { isCount, isId, parseDeviceListItem, type DeviceListItem } from './devices';

/**
 * Verleih (Phase 2, P2.5): GET loans liefert die offenen Verleihe, POST loans verleiht mehrere
 * Ausrüstungen an einen Standort mit der Aufgabe „Ausgeliehen an“ (LoanListHandler, LoanLendHandler).
 */

export interface LoanPlace {
    readonly id: number;
    readonly name: string;
}

/**
 * Standort, der einen Aushang haben kann: `kind` `returns` = Aufgabe „Rückgabe“, `collection` = Sammelstelle
 * (Rückgabe direkt in die Sammelstelle, Runde 16; fehlt das Feld: `returns`); `linkCreatedAt` = wann der
 * gültige Schlüssel entstand (null = keiner).
 */
export interface ReturnPlace extends LoanPlace {
    readonly kind: 'returns' | 'collection';
    readonly linkCreatedAt: string | null;
}

export interface Loan {
    readonly id: number;
    readonly device: DeviceListItem;
    readonly borrower: LoanPlace;
    readonly contact: string | null;
    /** „Rückgabe bis“ als `JJJJ-MM-TT`. */
    readonly dueBackOn: string | null;
    readonly overdue: boolean;
    readonly daysOverdue: number;
    readonly comment: string | null;
    readonly lentAt: string;
    readonly lentBy: string;
    /** Grund (Verleih außer Haus, 04.12.2026); fehlt = keiner. */
    readonly reason: string | null;
    /** Verleih an den Standort „Außer Haus“ (04.12.2026); fehlt = nein. */
    readonly away: boolean;
}

/** Vorschlag für den Grund eines Verleihs außer Haus (GET loans `reasons`, GET loan-reasons). */
export interface LoanReason {
    readonly id: number;
    readonly name: string;
    readonly active: boolean;
}

export interface LoanState {
    readonly today: string;
    readonly open: number;
    readonly overdue: number;
    readonly loans: readonly Loan[];
    /** Ziele von „Verleihen“. */
    readonly borrowers: readonly LoanPlace[];
    /** Standorte mit der Aufgabe „Rückgabe“, danach Sammelstellen, und der Stand ihres Aushangs. */
    readonly returns: readonly ReturnPlace[];
    /** Ausrüstung in der Rückgabe, am längsten wartende zuerst (P2.6), mit Überbringer (G13). */
    readonly inReturns: readonly InReturnDevice[];
    /** Standort „Außer Haus“ (04.12.2026; null = keiner, dann gibt es nur den Verleih an einen Standort). */
    readonly awayLocation: LoanPlace | null;
    /** Vorschläge für den Grund, aktive zuerst (fehlt = keine). */
    readonly reasons: readonly LoanReason[];
    /** Anzeigenamen der Aufgaben in der Stadt. */
    readonly borrowerLabel: string;
    readonly returnsLabel: string;
}

/** Wer die Ausrüstung in die Rückgabe brachte (G13): `by` samt „(ohne Anmeldung)“, `at` UTC `…Z`. */
export interface ReturnedBy {
    readonly by: string;
    readonly at: string;
    readonly comment: string | null;
    readonly withoutLogin: boolean;
}

export interface InReturnDevice extends DeviceListItem {
    /** null = unbekannt (z. B. dort angelegt, oder ein Server vor G13 ohne das Feld). */
    readonly returned: ReturnedBy | null;
}

/** Feld `returned` eines Eintrags von `in_returns`; fehlt oder ungültig = null (nur eine Zusatzangabe). */
export function parseReturnedBy(json: unknown): ReturnedBy | null {
    if (
        !isRecord(json) ||
        typeof json['by'] !== 'string' ||
        typeof json['at'] !== 'string' ||
        !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(json['at']) ||
        (json['comment'] !== null && typeof json['comment'] !== 'string')
    ) {
        return null;
    }
    return {
        by: json['by'],
        at: json['at'],
        comment: json['comment'] === '' ? null : json['comment'],
        withoutLogin: json['without_login'] === true,
    };
}

function parsePlace(json: unknown): LoanPlace | null {
    return isRecord(json) && isId(json['id']) && typeof json['name'] === 'string'
        ? { id: json['id'], name: json['name'] }
        : null;
}

function parsePlaces(json: unknown): LoanPlace[] | null {
    if (!Array.isArray(json)) {
        return null;
    }
    const places: LoanPlace[] = [];
    for (const entry of json) {
        const place = parsePlace(entry);
        if (place === null) {
            return null;
        }
        places.push(place);
    }
    return places;
}

function parseReturnPlaces(json: unknown): ReturnPlace[] | null {
    if (!Array.isArray(json)) {
        return null;
    }
    const places: ReturnPlace[] = [];
    for (const entry of json) {
        const place = parsePlace(entry);
        const created = isRecord(entry) ? entry['link_created_at'] : undefined;
        const kind = isRecord(entry) ? (entry['kind'] ?? 'returns') : undefined;
        if (
            place === null ||
            (created !== null && created !== undefined && typeof created !== 'string') ||
            (kind !== 'returns' && kind !== 'collection')
        ) {
            return null;
        }
        places.push({ ...place, kind, linkCreatedAt: created ?? null });
    }
    return places;
}

export function parseLoanReason(json: unknown): LoanReason | null {
    return isRecord(json) &&
        isId(json['id']) &&
        typeof json['name'] === 'string' &&
        typeof json['active'] === 'boolean'
        ? { id: json['id'], name: json['name'], active: json['active'] }
        : null;
}

function parseLoanReasons(json: unknown): LoanReason[] | null {
    if (json === undefined) {
        return [];
    }
    if (!Array.isArray(json)) {
        return null;
    }
    const reasons: LoanReason[] = [];
    for (const entry of json) {
        const reason = parseLoanReason(entry);
        if (reason === null) {
            return null;
        }
        reasons.push(reason);
    }
    return reasons;
}

function optionalText(value: unknown): string | null | undefined {
    return value === null || typeof value === 'string' ? value : undefined;
}

function parseLoan(json: unknown): Loan | null {
    if (!isRecord(json)) {
        return null;
    }
    const device = parseDeviceListItem(json['device']);
    const borrower = parsePlace(json['borrower']);
    const lentBy = isRecord(json['lent_by']) ? json['lent_by']['name'] : undefined;
    const contact = optionalText(json['contact']);
    const due = optionalText(json['due_back_on']);
    const comment = optionalText(json['comment']);
    const reason = optionalText(json['reason'] ?? null);
    if (
        reason === undefined ||
        !isId(json['id']) ||
        device === null ||
        borrower === null ||
        contact === undefined ||
        due === undefined ||
        comment === undefined ||
        typeof json['overdue'] !== 'boolean' ||
        !isCount(json['days_overdue']) ||
        typeof json['lent_at'] !== 'string' ||
        typeof lentBy !== 'string'
    ) {
        return null;
    }
    return {
        id: json['id'],
        device,
        borrower,
        contact,
        dueBackOn: due,
        overdue: json['overdue'],
        daysOverdue: json['days_overdue'],
        comment,
        lentAt: json['lent_at'],
        lentBy,
        reason: reason === '' ? null : reason,
        away: json['away'] === true,
    };
}

export function parseLoans(json: unknown): LoanState | null {
    if (!isRecord(json) || !isRecord(json['summary']) || !isRecord(json['labels'])) {
        return null;
    }
    const borrowers = parsePlaces(json['borrowers']);
    const returns = parseReturnPlaces(json['returns']);
    const reasons = parseLoanReasons(json['reasons']);
    const away: unknown = json['away_location'] ?? null;
    const awayLocation = away === null ? null : parsePlace(away);
    const labels = json['labels'];
    if (
        reasons === null ||
        (away !== null && awayLocation === null) ||
        typeof json['today'] !== 'string' ||
        !isCount(json['summary']['open']) ||
        !isCount(json['summary']['overdue']) ||
        !Array.isArray(json['loans']) ||
        borrowers === null ||
        returns === null ||
        typeof labels['borrower'] !== 'string' ||
        typeof labels['returns'] !== 'string'
    ) {
        return null;
    }
    const loans: Loan[] = [];
    for (const entry of json['loans']) {
        const loan = parseLoan(entry);
        if (loan === null) {
            return null;
        }
        loans.push(loan);
    }
    const inReturns: InReturnDevice[] = [];
    for (const entry of Array.isArray(json['in_returns']) ? json['in_returns'] : []) {
        const device = parseDeviceListItem(entry);
        if (device === null) {
            return null;
        }
        inReturns.push({
            ...device,
            returned: parseReturnedBy(isRecord(entry) ? entry['returned'] : null),
        });
    }
    return {
        today: json['today'],
        open: json['summary']['open'],
        overdue: json['summary']['overdue'],
        loans,
        borrowers,
        returns,
        inReturns,
        awayLocation,
        reasons,
        borrowerLabel: labels['borrower'],
        returnsLabel: labels['returns'],
    };
}

/** GET loans (Bereich Verleih, Ansehen). */
export function fetchLoans(fetchFn?: typeof fetch): Promise<ApiResult<LoanState>> {
    return apiRequest('loans', parseLoans, { ...(fetchFn && { fetchFn }) });
}

export interface LendEntry {
    readonly id: number;
    readonly version: number;
}

export interface LendRequest {
    readonly borrowerLocationId: number;
    readonly contact?: string;
    readonly dueBackOn?: string;
    readonly comment?: string;
    /** Grund (Pflicht beim Standort „Außer Haus“). */
    readonly reason?: string;
}

/** POST loans (Bereich Verleih, Ändern): Antwort wie die Sammelaktionen der Liste. */
export function postLend(
    entries: readonly LendEntry[],
    request: LendRequest,
    fetchFn?: typeof fetch,
): Promise<ApiResult<BulkResponse>> {
    return apiRequest('loans', parseBulkResponse, {
        method: 'POST',
        body: {
            devices: entries.map((entry) => ({ id: entry.id, version: entry.version })),
            borrower_location_id: request.borrowerLocationId,
            ...(request.contact !== undefined && { contact: request.contact }),
            ...(request.dueBackOn !== undefined && { due_back_on: request.dueBackOn }),
            ...(request.comment !== undefined && { comment: request.comment }),
            ...(request.reason !== undefined && { reason: request.reason }),
        },
        ...(fetchFn && { fetchFn }),
    });
}

function parseReasonResponse(json: unknown): LoanReason | null {
    return isRecord(json) ? parseLoanReason(json['reason']) : null;
}

/** POST loan-reasons {name} (Bereich Verleih, Ändern): neuer Vorschlag für den Grund. */
export function createLoanReason(
    name: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<LoanReason>> {
    return apiRequest('loan-reasons', parseReasonResponse, {
        method: 'POST',
        body: { name },
        ...(fetchFn && { fetchFn }),
    });
}

/** POST loan-reasons/{id} {name?, active?}: umbenennen bzw. (de)aktivieren. */
export function updateLoanReason(
    id: number,
    change: { readonly name?: string; readonly active?: boolean },
    fetchFn?: typeof fetch,
): Promise<ApiResult<LoanReason>> {
    return apiRequest(`loan-reasons/${String(id)}`, parseReasonResponse, {
        method: 'POST',
        body: {
            ...(change.name !== undefined && { name: change.name }),
            ...(change.active !== undefined && { active: change.active }),
        },
        ...(fetchFn && { fetchFn }),
    });
}

/** POST loans/to-collection bzw. loans/to-store (Rückgaben bearbeiten, P2.6). */
export function postProcessReturns(
    kind: 'to-collection' | 'to-store',
    entries: readonly LendEntry[],
    comment?: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<BulkResponse>> {
    return apiRequest(`loans/${kind}`, parseBulkResponse, {
        method: 'POST',
        body: {
            devices: entries.map((entry) => ({ id: entry.id, version: entry.version })),
            ...(comment !== undefined && { comment }),
        },
        ...(fetchFn && { fetchFn }),
    });
}

function parseKey(json: unknown): string | null {
    return isRecord(json) && typeof json['key'] === 'string' ? json['key'] : null;
}

/** POST return-points/{id}/renew: neuer Schlüssel (der Klartext steht nur in dieser Antwort). */
export function renewReturnKey(
    locationId: number,
    fetchFn?: typeof fetch,
): Promise<ApiResult<string>> {
    return apiRequest(`return-points/${String(locationId)}/renew`, parseKey, {
        method: 'POST',
        ...(fetchFn && { fetchFn }),
    });
}

/** POST return-points/{id}/revoke: Aushang ungültig machen. */
export function revokeReturnKey(
    locationId: number,
    fetchFn?: typeof fetch,
): Promise<ApiResult<boolean>> {
    return apiRequest(
        `return-points/${String(locationId)}/revoke`,
        (json) => (isRecord(json) && json['revoked'] === true ? true : null),
        { method: 'POST', ...(fetchFn && { fetchFn }) },
    );
}

/** Zustand der zurückgegebenen Ausrüstung (Rückgabe ohne Anmeldung). */
export type ReturnCondition = 'ok' | 'used' | 'defective';

export interface ReturnFound {
    readonly identifier: string;
    readonly deviceType: string;
    /** Name der Rückgabestelle. */
    readonly location: string;
    /**
     * Hier wählbare Zustände, der erste ist der Standard (Sammelstelle: nur benutzt/defekt, Runde 16). Fehlt das
     * Feld (älterer Server), alle drei.
     */
    readonly conditions: readonly ReturnCondition[];
}

const ALL_CONDITIONS: readonly ReturnCondition[] = ['ok', 'used', 'defective'];

function parseConditions(json: unknown): readonly ReturnCondition[] | null {
    if (json === undefined) {
        return ALL_CONDITIONS;
    }
    if (!Array.isArray(json) || json.length === 0) {
        return null;
    }
    const conditions: ReturnCondition[] = [];
    for (const entry of json) {
        if (entry !== 'ok' && entry !== 'used' && entry !== 'defective') {
            return null;
        }
        conditions.push(entry);
    }
    return conditions;
}

function parseReturnFound(json: unknown): ReturnFound | null {
    if (
        !isRecord(json) ||
        typeof json['identifier'] !== 'string' ||
        typeof json['device_type'] !== 'string' ||
        typeof json['location'] !== 'string'
    ) {
        return null;
    }
    const conditions = parseConditions(json['conditions']);
    return conditions === null
        ? null
        : {
              identifier: json['identifier'],
              deviceType: json['device_type'],
              location: json['location'],
              conditions,
          };
}

/** POST returns/check (öffentlich, ohne Anmeldung): Nummer und Typ einer verliehenen Ausrüstung. */
export function checkReturn(
    key: string,
    code: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<ReturnFound>> {
    return apiRequest('returns/check', parseReturnFound, {
        method: 'POST',
        body: { key, code },
        public: true,
        ...(fetchFn && { fetchFn }),
    });
}

export interface ReturnDone extends ReturnFound {
    readonly statusLabel: string;
    /** Zeit der Rückgabe laut Server (UTC, `…Z`); fehlt bei einem älteren Server. */
    readonly returnedAt: string | null;
}

function parseReturnDone(json: unknown): ReturnDone | null {
    const found = parseReturnFound(json);
    return found !== null && isRecord(json) && typeof json['status_label'] === 'string'
        ? {
              ...found,
              statusLabel: json['status_label'],
              returnedAt: typeof json['returned_at'] === 'string' ? json['returned_at'] : null,
          }
        : null;
}

/** POST returns (öffentlich, ohne Anmeldung): bucht die Ausrüstung in die Rückgabe. */
export function postReturn(
    request: {
        readonly key: string;
        readonly code: string;
        readonly name: string;
        readonly condition: ReturnCondition;
        readonly comment?: string;
    },
    fetchFn?: typeof fetch,
): Promise<ApiResult<ReturnDone>> {
    return apiRequest('returns', parseReturnDone, {
        method: 'POST',
        body: {
            key: request.key,
            code: request.code,
            name: request.name,
            condition: request.condition,
            ...(request.comment !== undefined && { comment: request.comment }),
        },
        public: true,
        ...(fetchFn && { fetchFn }),
    });
}

/** Vorschlag auf der Rückgabeseite: nur Nummer und Typ einer verliehenen Ausrüstung. */
export interface ReturnSuggestion {
    readonly identifier: string;
    readonly deviceType: string;
    /** Stufe der Übereinstimmung (1 genau … 4 irgendwo); fehlt beim älteren Server = 4. */
    readonly tier: number;
}

function parseReturnSuggestions(json: unknown): readonly ReturnSuggestion[] | null {
    if (!isRecord(json) || !Array.isArray(json['suggestions'])) {
        return null;
    }
    const suggestions: ReturnSuggestion[] = [];
    for (const entry of json['suggestions']) {
        if (
            !isRecord(entry) ||
            typeof entry['identifier'] !== 'string' ||
            typeof entry['device_type'] !== 'string'
        ) {
            return null;
        }
        const tier = entry['tier'];
        suggestions.push({
            identifier: entry['identifier'],
            deviceType: entry['device_type'],
            tier: typeof tier === 'number' && Number.isInteger(tier) ? tier : 4,
        });
    }
    return suggestions;
}

/** POST returns/suggest (öffentlich, 01.12.2026): höchstens 8 verliehene Ausrüstungen zum getippten Text. */
export function suggestReturn(
    key: string,
    q: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<readonly ReturnSuggestion[]>> {
    return apiRequest('returns/suggest', parseReturnSuggestions, {
        method: 'POST',
        body: { key, q },
        public: true,
        ...(fetchFn && { fetchFn }),
    });
}
