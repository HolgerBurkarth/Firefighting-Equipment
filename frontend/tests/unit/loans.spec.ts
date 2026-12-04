import { describe, expect, it } from 'vitest';
import {
    createLoanReason,
    fetchLoans,
    parseLoans,
    postLend,
    updateLoanReason,
} from '../../src/api/loans';
import {
    dueText,
    germanDate,
    groupLoans,
    bestSuggestions,
    chooseText,
    lendBestMatches,
    lendProblem,
    lendSuggestions,
    lentSinceText,
    loansSummary,
    loansTile,
    reasonProblem,
} from '../../src/data/loans';
import { device, deviceJson } from './support/devices';
import { respond } from './support/fetch';

function loanJson(id: number, borrower: { id: number; name: string }, overrides = {}) {
    return {
        id,
        device: deviceJson(id),
        borrower,
        contact: null,
        due_back_on: null,
        overdue: false,
        days_overdue: 0,
        comment: null,
        lent_at: '2026-11-01T08:00:00Z',
        lent_by: { id: 1, name: 'Thomas' },
        ...overrides,
    };
}

const STATE = {
    today: '2026-11-09',
    summary: { open: 3, overdue: 1 },
    shown: 3,
    loans: [
        loanJson(
            1,
            { id: 5, name: 'FF Nachbar' },
            { due_back_on: '2026-11-01', overdue: true, days_overdue: 8 },
        ),
        loanJson(2, { id: 5, name: 'FF Nachbar' }),
        loanJson(3, { id: 6, name: 'Schule' }, { contact: 'Frau Weber' }),
    ],
    borrowers: [{ id: 5, name: 'FF Nachbar' }],
    returns: [{ id: 7, name: 'Rückgabe' }],
    labels: { borrower: 'Ausgeliehen an', returns: 'Rückgabe' },
};

describe('Verleih: API', () => {
    it('liest die Liste', () => {
        const state = parseLoans(STATE);
        expect(state?.open).toBe(3);
        expect(state?.overdue).toBe(1);
        expect(state?.loans.map((loan) => loan.device.identifier)).toEqual(['M1', 'M2', 'M3']);
        expect(state?.loans[0]?.dueBackOn).toBe('2026-11-01');
        expect(state?.loans[2]?.contact).toBe('Frau Weber');
        expect(state?.borrowerLabel).toBe('Ausgeliehen an');
    });

    it('liest Grund, außer Haus, Standort „Außer Haus“ und Gründe (04.12.2026)', () => {
        const state = parseLoans({
            ...STATE,
            loans: [loanJson(9, { id: 8, name: 'Außer Haus' }, { away: true, reason: 'Lehrgang' })],
            away_location: { id: 8, name: 'Außer Haus' },
            reasons: [
                { id: 1, name: 'Lehrgang', active: true },
                { id: 2, name: 'Alt', active: false },
            ],
        });
        expect(state?.loans[0]?.away).toBe(true);
        expect(state?.loans[0]?.reason).toBe('Lehrgang');
        expect(state?.awayLocation).toEqual({ id: 8, name: 'Außer Haus' });
        expect(state?.reasons.map((reason) => [reason.name, reason.active])).toEqual([
            ['Lehrgang', true],
            ['Alt', false],
        ]);
        // Älterer Server ohne die Felder.
        const old = parseLoans(STATE);
        expect(old?.awayLocation).toBeNull();
        expect(old?.reasons).toEqual([]);
        expect(old?.loans[0]?.away).toBe(false);
        expect(old?.loans[0]?.reason).toBeNull();
    });

    it.each([
        ['Gründe unbrauchbar', { ...STATE, reasons: [{ id: 1 }] }],
        ['Außer Haus unbrauchbar', { ...STATE, away_location: { id: 'x' } }],
        ['kein Objekt', 'x'],
        ['Zusammenfassung fehlt', { ...STATE, summary: null }],
        ['Verleih unbrauchbar', { ...STATE, loans: [{ id: 1 }] }],
        ['Leihnehmer unbrauchbar', { ...STATE, borrowers: [{ id: 'x' }] }],
        ['Namen fehlen', { ...STATE, labels: { borrower: 1 } }],
    ])('lehnt ab: %s', (_label, json) => {
        expect(parseLoans(json)).toBeNull();
    });

    it('GET loans', async () => {
        const { fetch, requests } = respond(200, STATE);
        const result = await fetchLoans(fetch);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/loans$/);
        expect(result.ok).toBe(true);
    });

    it('POST loans sendet nur Gesetztes', async () => {
        const answer = { results: [], summary: { total: 0, applied: 0, unchanged: 0, errors: 0 } };
        const full = respond(200, answer);
        await postLend(
            [{ id: 1, version: 3 }],
            {
                borrowerLocationId: 5,
                contact: 'Herr Maier',
                dueBackOn: '2026-12-01',
                comment: 'Übung',
            },
            full.fetch,
        );
        expect(full.requests[0]?.url).toMatch(/\/api\/v1\/loans$/);
        expect(full.requests[0]?.body).toEqual({
            devices: [{ id: 1, version: 3 }],
            borrower_location_id: 5,
            contact: 'Herr Maier',
            due_back_on: '2026-12-01',
            comment: 'Übung',
        });
        const away = respond(200, answer);
        await postLend(
            [{ id: 1, version: 3 }],
            { borrowerLocationId: 8, reason: 'Lehrgang' },
            away.fetch,
        );
        expect(away.requests[0]?.body).toEqual({
            devices: [{ id: 1, version: 3 }],
            borrower_location_id: 8,
            reason: 'Lehrgang',
        });
        const minimal = respond(200, answer);
        await postLend([{ id: 1, version: 3 }], { borrowerLocationId: 5 }, minimal.fetch);
        expect(minimal.requests[0]?.body).toEqual({
            devices: [{ id: 1, version: 3 }],
            borrower_location_id: 5,
        });
    });
});

describe('Verleih: Texte und Gruppen', () => {
    it('Datum und Frist', () => {
        expect(germanDate('2026-11-09')).toBe('09.11.2026');
        expect(germanDate('kaputt')).toBe('kaputt');
        expect(dueText({ dueBackOn: null, overdue: false, daysOverdue: 0 })).toBe('keine Frist');
        expect(dueText({ dueBackOn: '2026-12-01', overdue: false, daysOverdue: 0 })).toBe(
            'Rückgabe bis 01.12.2026',
        );
        expect(dueText({ dueBackOn: '2026-11-08', overdue: true, daysOverdue: 1 })).toBe(
            'seit 1 Tag überfällig (bis 08.11.2026)',
        );
        expect(dueText({ dueBackOn: '2026-11-01', overdue: true, daysOverdue: 8 })).toBe(
            'seit 8 Tagen überfällig (bis 01.11.2026)',
        );
    });

    it('Gründe anlegen und ändern', async () => {
        const answer = { reason: { id: 4, name: 'Übung', active: true } };
        const created = respond(201, answer);
        const result = await createLoanReason('Übung', created.fetch);
        expect(created.requests[0]?.url).toMatch(/\/api\/v1\/loan-reasons$/);
        expect(created.requests[0]?.body).toEqual({ name: 'Übung' });
        expect(result.ok && result.data.name).toBe('Übung');
        const updated = respond(200, { reason: { id: 4, name: 'Übung', active: false } });
        await updateLoanReason(4, { active: false }, updated.fetch);
        expect(updated.requests[0]?.url).toMatch(/\/api\/v1\/loan-reasons\/4$/);
        expect(updated.requests[0]?.body).toEqual({ active: false });
    });

    it('Unterwegs: außer Haus nach Grund vorne, sonst nach Leihnehmer', () => {
        const away = { id: 8, name: 'Außer Haus' };
        const groups = groupLoans(
            parseLoans({
                ...STATE,
                loans: [
                    loanJson(1, { id: 5, name: 'FF Nachbar' }),
                    loanJson(2, away, { away: true, reason: 'Übung' }),
                    loanJson(3, away, { away: true, reason: 'Lehrgang' }),
                    loanJson(4, away, { away: true, reason: 'lehrgang' }),
                    loanJson(5, away, { away: true, reason: null }),
                ],
            })?.loans ?? [],
        );
        expect(groups.map((group) => [group.title, group.away, group.loans.length])).toEqual([
            ['Lehrgang', true, 2],
            ['ohne Grund', true, 1],
            ['Übung', true, 1],
            ['FF Nachbar', false, 1],
        ]);
    });

    it('seit wann verliehen und Grund', () => {
        expect(lentSinceText('2026-11-01T08:00:00Z', '2026-11-09')).toBe(
            'ausgegeben 01.11.2026 · seit 8 Tagen',
        );
        expect(lentSinceText('2026-11-08T08:00:00Z', '2026-11-09')).toBe(
            'ausgegeben 08.11.2026 · seit 1 Tag',
        );
        expect(lentSinceText('2026-11-09T08:00:00Z', '2026-11-09')).toBe(
            'ausgegeben 09.11.2026 · seit heute',
        );
        expect(reasonProblem('', true)).toContain('Grund');
        expect(reasonProblem('  ', false)).toBeNull();
        expect(reasonProblem('x'.repeat(101), false)).toContain('100 Zeichen');
        expect(reasonProblem('Lehrgang', true)).toBeNull();
    });

    it('gruppiert nach Leihnehmer in der Reihenfolge des Servers', () => {
        const groups = groupLoans(parseLoans(STATE)?.loans ?? []);
        expect(
            groups.map((group) => [group.borrower.name, group.loans.length, group.overdue]),
        ).toEqual([
            ['FF Nachbar', 2, 1],
            ['Schule', 1, 0],
        ]);
    });

    it('Zusammenfassung und Kachel', () => {
        expect(loansSummary({ open: 0, overdue: 0 })).toBe('Zurzeit ist nichts verliehen.');
        expect(loansSummary({ open: 7, overdue: 0 })).toBe('7 verliehen');
        expect(loansSummary({ open: 7, overdue: 2 })).toBe('7 verliehen, davon 2 überfällig');
        expect(loansTile({ open: 7, overdue: 2 })).toEqual({
            value: '7',
            detail: 'davon 2 überfällig',
        });
        expect(loansTile({ open: 0, overdue: 0 }).detail).toBe('Nichts verliehen');
    });

    it('Prüfung des Fensters', () => {
        const one = [{ id: 1, version: 1, identifier: 'M1', typeName: 'Maske' }];
        expect(lendProblem([], '5', '')).toContain('mindestens eine');
        expect(lendProblem(one, '', '')).toContain('Leihnehmer');
        expect(lendProblem(one, '5', 'x'.repeat(101))).toContain('100 Zeichen');
        expect(lendProblem(one, '5', 'Herr Maier')).toBeNull();
    });
});

describe('lendSuggestions', () => {
    const list = [
        device(1, { identifier: 'HRT 120' }),
        device(2, { identifier: 'M12' }),
        device(3, { identifier: 'MA 12' }),
        device(4, { identifier: 'M5' }),
        device(5, { identifier: 'M120', status: 'retired' }),
    ];

    it('ordnet wie die Suche: genaue Zahl vor Anfang und Teil', () => {
        expect(lendSuggestions(list, '12', []).map((entry) => entry.identifier)).toEqual([
            'M12',
            'MA 12',
            'HRT 120',
        ]);
    });

    it('lässt Ausrüstung der Liste und ausgesonderte weg', () => {
        expect(lendSuggestions(list, '12', [2]).map((entry) => entry.identifier)).toEqual([
            'MA 12',
            'HRT 120',
        ]);
    });

    it('zeigt ohne Eingabe nichts und höchstens die Grenze', () => {
        expect(lendSuggestions(list, '  ', [])).toEqual([]);
        expect(lendSuggestions(list, 'm', [], 2)).toHaveLength(2);
    });
});

describe('Enter ohne genaue Nummer (Anmerkung Phil)', () => {
    const list = [
        device(1, { identifier: 'MA 12' }),
        device(2, { identifier: 'HRT 120' }),
        device(3, { identifier: 'M5' }),
        device(4, { identifier: 'M 5 B' }),
    ];

    it('genau eine in der besten Stufe', () => {
        expect(lendBestMatches(list, '12', []).map((entry) => entry.identifier)).toEqual(['MA 12']);
        expect(lendBestMatches(list, '12', [1]).map((entry) => entry.identifier)).toEqual([
            'HRT 120',
        ]);
    });

    it('mehrere gleich gut, keine', () => {
        expect(lendBestMatches(list, '5', [])).toHaveLength(2);
        expect(lendBestMatches(list, 'xyz', [])).toEqual([]);
        expect(chooseText('5', 2)).toBe('2 Ausrüstungen passen zu „5“ – bitte unten antippen.');
    });

    it('beste Stufe der Vorschläge vom Server', () => {
        expect(
            bestSuggestions([
                { identifier: 'MA 12', deviceType: 'M', tier: 2 },
                { identifier: 'HRT 120', deviceType: 'F', tier: 3 },
            ]).map((entry) => entry.identifier),
        ).toEqual(['MA 12']);
    });
});
