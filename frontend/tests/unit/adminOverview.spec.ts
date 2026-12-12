import { describe, expect, it } from 'vitest';
import type { ApiError, ApiResult } from '../../src/api/client';
import { parseTenantEventPage, type TenantEventEntry } from '../../src/api/deviceEvents';
import { fetchDevicePage, type DevicePage } from '../../src/api/devices';
import { parseDeviceSummaryCounts, type DeviceSummaryCounts } from '../../src/api/deviceSummary';
import { fetchUsers, parseUserList } from '../../src/api/users';
import {
    ACTIVITY_LIMIT,
    AdminOverviewStore,
    NOT_READY_LIMIT,
    overviewScope,
    type AdminOverviewLoaders,
} from '../../src/data/adminOverview';
import { ADMIN_PERMISSIONS, parsePermissions, USER_PERMISSIONS } from '../../src/api/permissions';
import { permissionsJson } from './support/me';
import {
    activityDetail,
    inspectionTile,
    notReadyTile,
    openItemsTile,
    readinessTile,
    stockTile,
    assignmentsTile,
} from '../../src/data/dashboard';
import { device } from './support/devices';
import { respond } from './support/fetch';

/** Antwort von GET device-summary wie DeviceSummaryHandler (Admin: mit notices). */
function summaryJson(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        today: '2026-10-30',
        devices: {
            total: 45,
            by_status: [
                { status: 'ready', status_label: 'einsatzbereit', count: 42 },
                { status: 'maintenance', status_label: 'in Wartung', count: 1 },
                { status: 'defective', status_label: 'defekt', count: 2 },
            ],
        },
        inspection: { overdue: 2, due_soon: 4, due_soon_days: 30, without_date: 3 },
        notices: { open: 1 },
        ...overrides,
    };
}

function summary(overrides: Record<string, unknown> = {}): DeviceSummaryCounts {
    const parsed = parseDeviceSummaryCounts(summaryJson(overrides));
    if (parsed === null) {
        throw new Error('Ungültige Zusammenfassung');
    }
    return parsed;
}

/** Eintrag von GET device-events wie DeviceHistoryListHandler. */
function eventJson(id: number, overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        id,
        type: 'state_changed',
        type_label: 'Umgebucht',
        created_at: '2026-10-30T07:12:00Z',
        occurred_at: '2026-10-30T07:12:00Z',
        received_at: '2026-10-30T07:12:00Z',
        applied: true,
        not_applied_reason: null,
        not_applied_label: null,
        client_ref: null,
        user: { id: 3, name: 'J. Müller' },
        comment: null,
        location: {
            from: { id: 2, name: 'Lager', path: 'Lager' },
            to: { id: 11, name: 'G1', path: 'HLF 20 / G1' },
        },
        status: null,
        inspection_due: null,
        field: null,
        device: { id: 5, identifier: 'M1', device_type: { id: 1, name: 'Atemschutzmaske' } },
        ...overrides,
    };
}

function events(...entries: Record<string, unknown>[]): TenantEventEntry[] {
    const page = parseTenantEventPage({ events: entries, total: entries.length });
    if (page === null) {
        throw new Error('Ungültiger Verlauf');
    }
    return [...page.events];
}

function userJson(id: number, overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        id,
        label: 'Max',
        email: 'max@example.org',
        name: 'Max Mustermann',
        display_name: null,
        role: 'user',
        role_label: 'Benutzer',
        status: 'pending',
        status_label: 'wartet auf Freischaltung',
        locked: false,
        email_verified_at: '2026-10-29T10:00:00Z',
        created_at: '2026-10-29T09:00:00Z',
        ...overrides,
    };
}

const NETWORK: ApiError = {
    code: 'network',
    message: null,
    status: null,
    retryAfterSeconds: null,
    details: null,
};

describe('GET device-summary', () => {
    it('liest Zahlen und offene Hinweise (nur Admins)', () => {
        expect(summary()).toEqual({
            today: '2026-10-30',
            total: 45,
            byStatus: { ready: 42, maintenance: 1, defective: 2, used: 0 },
            onLoan: 0,
            readyOnLoan: 0,
            overdue: 2,
            dueSoon: 4,
            dueSoonDays: 30,
            withoutDate: 3,
            openNotices: 1,
        });
        const forUser = summaryJson();
        delete forUser['notices'];
        expect(parseDeviceSummaryCounts(forUser)?.openNotices).toBeNull();
    });

    it.each([
        ['ohne Status', { devices: { total: 1, by_status: [] } }],
        [
            'unbekannter Status',
            { devices: { total: 1, by_status: [{ status: 'retired', count: 1 }] } },
        ],
        [
            'negative Zahl',
            { inspection: { overdue: -1, due_soon: 0, due_soon_days: 30, without_date: 0 } },
        ],
        ['notices ohne Zahl', { notices: { open: 'x' } }],
        ['notices kein Objekt', { notices: 3 }],
    ])('lehnt ab: %s', (_, overrides) => {
        expect(parseDeviceSummaryCounts(summaryJson(overrides))).toBeNull();
    });
});

describe('GET users', () => {
    it('liest Konten und sendet den Filter', async () => {
        const { fetch, requests } = respond(200, {
            users: [userJson(4), userJson(9, { locked: true })],
        });
        const result = await fetchUsers('pending', fetch);
        expect(result.ok && result.data.map((u) => [u.id, u.status, u.locked])).toEqual([
            [4, 'pending', false],
            [9, 'pending', true],
        ]);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/users\?status=pending$/);
    });

    it('lehnt unbekannte Rolle oder fehlende Felder ab', () => {
        expect(parseUserList({ users: [userJson(1, { role: 'chef' })] })).toBeNull();
        expect(parseUserList({ users: [userJson(1, { created_at: null })] })).toBeNull();
        expect(parseUserList({})).toBeNull();
    });
});

describe('GET device-events', () => {
    it('liest Einträge mit Gerät', () => {
        const [entry] = events(eventJson(1));
        expect(entry?.device).toEqual({
            id: 5,
            identifier: 'M1',
            deviceType: { id: 1, name: 'Atemschutzmaske' },
        });
        expect(entry?.typeLabel).toBe('Umgebucht');
    });

    it('lehnt Einträge ohne Gerät ab', () => {
        expect(
            parseTenantEventPage({ events: [eventJson(1, { device: null })], total: 1 }),
        ).toBeNull();
        expect(
            parseTenantEventPage({
                events: [eventJson(1, { device: { id: 5, identifier: 'M1', device_type: null } })],
                total: 1,
            }),
        ).toBeNull();
    });
});

describe('GET devices mit Status und Sortierung', () => {
    it('sendet status, sort und dir', async () => {
        const { fetch, requests } = respond(200, { devices: [], total: 0, limit: 10, offset: 0 });
        await fetchDevicePage(
            {
                limit: 10,
                offset: 0,
                status: ['maintenance', 'defective'],
                sort: 'status',
                dir: 'desc',
            },
            fetch,
        );
        const url = new URL(requests[0]?.url ?? '', 'http://localhost');
        expect(url.searchParams.get('status')).toBe('maintenance,defective');
        expect(url.searchParams.get('sort')).toBe('status');
        expect(url.searchParams.get('dir')).toBe('desc');
    });
});

function loaders(fail: { value: boolean }, calls: string[]): AdminOverviewLoaders {
    const ok = <T>(name: string, data: T): Promise<ApiResult<T>> => {
        calls.push(name);
        return Promise.resolve(
            fail.value && name === 'activity'
                ? { ok: false, error: NETWORK }
                : { ok: true, status: 200, data },
        );
    };
    const notReady: DevicePage = {
        devices: [device(2, { status: 'defective', status_label: 'defekt' })],
        total: 3,
        limit: NOT_READY_LIMIT,
        offset: 0,
    };
    return {
        summary: () => ok('summary', summary()),
        pendingUsers: () => ok('pendingUsers', parseUserList({ users: [userJson(4)] }) ?? []),
        notReady: () => ok('notReady', notReady),
        activity: () => ok('activity', { events: events(eventJson(1), eventJson(2)) }),
    };
}

describe('AdminOverviewStore: Sollbestand (T21)', () => {
    it('zählt Standorte mit Regeln und davon außer Betrieb, nur mit Bereich Standorte', async () => {
        const calls: string[] = [];
        const entry = (id: number, outOfService: boolean) => ({
            location: { id, name: `S${String(id)}`, path: `S${String(id)}`, level: 1 as const },
            rules: [],
            outOfService,
        });
        const base = loaders({ value: false }, calls);
        const withStock: AdminOverviewLoaders = {
            ...base,
            stock: () => {
                calls.push('stock');
                return Promise.resolve({
                    ok: true,
                    status: 200,
                    data: { entries: [entry(1, true), entry(2, false)], outOfService: 1 },
                });
            },
        };
        const allowed = new AdminOverviewStore(
            withStock,
            () => 1,
            () => overviewScope(ADMIN_PERMISSIONS),
        );
        await allowed.refresh('open');
        expect(allowed.state.overview?.stock).toEqual({ locations: 2, outOfService: 1 });
        const denied = new AdminOverviewStore(
            withStock,
            () => 1,
            () => overviewScope(USER_PERMISSIONS),
        );
        await denied.refresh('open');
        expect(denied.state.overview?.stock).toBeNull();
    });

    it('Kachel', () => {
        expect(stockTile({ locations: 3, outOfService: 1 })).toEqual({
            value: '1',
            detail: 'von 3 Standorten mit Sollbestand',
        });
        expect(stockTile({ locations: 1, outOfService: 0 }).detail).toBe(
            'Alle 1 Standort mit Sollbestand vollständig',
        );
    });
});

describe('Kachel „Persönliche Ausrüstung“ (T31)', () => {
    it('Verteilung nach Ort und Geräteträger ohne Zuordnung', () => {
        expect(
            assignmentsTile({
                total: 31,
                byPlace: { vehicle: 22, store: 6, workshop: 3 },
                wearersWithout: 4,
            }),
        ).toEqual({
            value: '31',
            detail: '22 Fahrzeug · 6 Lager · 3 Werkstatt',
            warning: '4 Geräteträger ohne Zuordnung',
        });
        const one = assignmentsTile({
            total: 1,
            byPlace: { vehicle: 0, store: 1, workshop: 0 },
            wearersWithout: 1,
        });
        expect(one.detail).toBe('1 Lager');
        expect(one.warning).toBe('1 Geräteträger ohne Zuordnung');
        const none = assignmentsTile({
            total: 0,
            byPlace: { vehicle: 0, store: 0, workshop: 0 },
            wearersWithout: 0,
        });
        expect(none.detail).toBe('Noch keine Ausrüstung zugeordnet');
        expect(none.warning).toBe('');
    });
});

describe('AdminOverviewStore', () => {
    it('fragt nur, was die Rolle darf; der Rest ist null (Schritt 1.7b)', async () => {
        const calls: string[] = [];
        const rights = parsePermissions(permissionsJson({ users: 'read', log: 'read' })) ?? null;
        const store = new AdminOverviewStore(
            loaders({ value: false }, calls),
            () => 1000,
            () => overviewScope(rights),
        );
        await store.refresh('open');
        expect(calls).toEqual(['pendingUsers', 'activity']);
        expect(store.state.error).toBeNull();
        expect(store.state.overview?.summary).toBeNull();
        expect(store.state.overview?.notReady).toBeNull();
        expect(store.state.overview?.pendingUsers).toBe(1);
        expect(store.state.overview?.activity).toHaveLength(2);
    });

    it('Bereiche je Abfrage wie die Routen im Backend', () => {
        expect(overviewScope(ADMIN_PERMISSIONS)).toEqual({
            summary: true,
            pendingUsers: true,
            notReady: true,
            activity: true,
            loans: true,
            stock: true,
            assignments: true,
        });
        expect(overviewScope(USER_PERMISSIONS)).toEqual({
            summary: true,
            pendingUsers: false,
            notReady: false,
            activity: false,
            loans: false,
            stock: false,
            assignments: false,
        });
        const dashboardOnly = parsePermissions(permissionsJson({ dashboard: 'read' })) ?? null;
        expect(overviewScope(dashboardOnly)).toEqual({
            summary: true,
            pendingUsers: false,
            notReady: false,
            activity: true,
            loans: false,
            stock: false,
            assignments: false,
        });
    });

    it('lädt alle vier Quellen und behält bei einem Fehler den bisherigen Stand', async () => {
        const fail = { value: false };
        const calls: string[] = [];
        const store = new AdminOverviewStore(loaders(fail, calls), () => 1000);
        await store.refresh('open');
        expect(calls).toEqual(['summary', 'pendingUsers', 'notReady', 'activity']);
        expect(store.state.error).toBeNull();
        expect(store.state.loadedAt).toBe(1000);
        expect(store.state.overview?.pendingUsers).toBe(1);
        expect(store.state.overview?.notReady?.total).toBe(3);
        expect(store.state.overview?.activity?.map((e) => e.id)).toEqual([1, 2]);

        fail.value = true;
        await store.refresh('changed');
        expect(store.state.error?.code).toBe('network');
        expect(store.state.overview?.activity).toHaveLength(2);
        expect(store.state.loading).toBe(false);
    });

    it('clear vergisst alles', async () => {
        const store = new AdminOverviewStore(loaders({ value: false }, []));
        await store.refresh('open');
        store.clear();
        expect(store.state).toEqual({
            overview: null,
            loading: false,
            error: null,
            loadedAt: null,
        });
    });

    it('Grenzen der Listen', () => {
        expect([NOT_READY_LIMIT, ACTIVITY_LIMIT]).toEqual([10, 8]);
    });
});

describe('Kacheln des Dashboards', () => {
    it('Einsatzbereitschaft mit Anteil', () => {
        expect(readinessTile(summary())).toEqual({
            value: '42 von 45',
            detail: 'Ausrüstungen einsatzbereit',
            percent: 93,
        });
        const empty = summary({
            devices: {
                total: 0,
                by_status: [
                    { status: 'ready', count: 0 },
                    { status: 'maintenance', count: 0 },
                    { status: 'defective', count: 0 },
                ],
            },
        });
        expect(readinessTile(empty)).toEqual({
            value: '0 von 0',
            detail: 'Noch keine Ausrüstung erfasst',
            percent: 0,
        });
        expect(notReadyTile(empty)).toEqual({
            value: '0',
            detail: 'Alle Ausrüstungen einsatzbereit',
        });
    });

    it('nicht einsatzbereit ohne Teile mit 0', () => {
        expect(notReadyTile(summary())).toEqual({ value: '3', detail: '2 defekt · 1 in Wartung' });
        const onlyDefective = summary({
            devices: {
                total: 5,
                by_status: [
                    { status: 'ready', count: 4 },
                    { status: 'maintenance', count: 0 },
                    { status: 'defective', count: 1 },
                ],
            },
        });
        expect(notReadyTile(onlyDefective).detail).toBe('1 defekt');
        const withUsed = summary({
            devices: {
                total: 5,
                by_status: [
                    { status: 'ready', count: 3 },
                    { status: 'maintenance', count: 0 },
                    { status: 'defective', count: 1 },
                    { status: 'used', count: 1 },
                ],
            },
        });
        expect(notReadyTile(withUsed)).toEqual({ value: '2', detail: '1 defekt · 1 benutzt' });
    });

    it('verliehene zählen nicht als einsatzbereit (Wunsch Phil, 04.12.2026)', () => {
        const lent = summary({
            devices: {
                total: 10,
                by_status: [
                    { status: 'ready', count: 8 },
                    { status: 'maintenance', count: 0 },
                    { status: 'defective', count: 1 },
                    { status: 'used', count: 1 },
                ],
                on_loan: 3,
                ready_on_loan: 2,
            },
        });
        expect(lent.onLoan).toBe(3);
        expect(readinessTile(lent).value).toBe('6 von 10');
        expect(notReadyTile(lent)).toEqual({
            value: '4',
            detail: '1 defekt · 1 benutzt · 2 verliehen',
        });
    });

    it('Termine und offene Hinweise (Einzahl und Mehrzahl)', () => {
        expect(inspectionTile(summary())).toEqual({
            value: '2 überfällig',
            detail: '4 in den nächsten 30 Tagen',
        });
        expect(openItemsTile(1, 2)).toEqual({
            value: '3',
            detail: '1 Hinweis · 2 Freischaltungen',
        });
        expect(openItemsTile(3, 1)).toEqual({ value: '4', detail: '3 Hinweise · 1 Freischaltung' });
        expect(openItemsTile(0, 0)).toEqual({ value: '0', detail: 'Nichts zu erledigen' });
    });

    it('Aktivität in einer Zeile', () => {
        const [moved, status] = events(
            eventJson(1),
            eventJson(2, {
                type_label: 'Umgebucht und Status geändert',
                status: {
                    from: 'ready',
                    from_label: 'einsatzbereit',
                    to: 'defective',
                    to_label: 'defekt',
                },
            }),
        );
        if (moved === undefined || status === undefined) {
            throw new Error('Einträge fehlen');
        }
        expect(activityDetail(moved)).toBe('Standort: Lager → HLF 20 / G1');
        expect(activityDetail(status)).toBe(
            'Standort: Lager → HLF 20 / G1 · Status: einsatzbereit → defekt',
        );
    });
});
