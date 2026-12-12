import { describe, expect, it } from 'vitest';
import { fetchAssignments, parseAssignmentOverview } from '../../src/api/assignments';
import { parseAssignSelfResponse, postAssignSelf, postDeviceFields } from '../../src/api/devices';
import { parseDeviceType, setDeviceTypePersonal } from '../../src/api/deviceTypes';
import type { DeviceType } from '../../src/api/deviceTypes';
import { parseAdminUser, setUserReleases } from '../../src/api/users';
import {
    assignSelfNotice,
    assignSelfQuestion,
    assignSelfState,
    compartmentOf,
    groupByAccount,
    groupByPlace,
    myAssigned,
    placeCounts,
    placeSummary,
    previousAssigned,
    releaseOptions,
    releasesText,
} from '../../src/data/assignments';
import { device, deviceJson } from './support/devices';
import { respond } from './support/fetch';

/** Zuordnung Ausrüstung → Person (Maskenverwaltung, M3/M4). */
const PERSONAL = { id: 1, name: 'Atemschutzmaske', personal: true };

function mask(id: number, overrides: Record<string, unknown> = {}) {
    return device(id, { device_type: PERSONAL, ...overrides });
}

function detailJson(id: number, overrides: Record<string, unknown> = {}) {
    return deviceJson(id, {
        device_type: PERSONAL,
        procured_on: null,
        note: null,
        created_at: '2026-01-05T09:00:00Z',
        ...overrides,
    });
}

function type(overrides: Record<string, unknown> = {}): DeviceType {
    const parsed = parseDeviceType({
        id: 1,
        name: 'Atemschutzmaske',
        active: true,
        device_count: 3,
        ...overrides,
    });
    if (parsed === null) {
        throw new Error('Ungültiger Testtyp');
    }
    return parsed;
}

describe('API', () => {
    it('liest assigned_to und personal', () => {
        const parsed = mask(5, { assigned_to: { id: 7, name: 'Anna' } });
        expect(parsed.assignedTo).toEqual({ id: 7, name: 'Anna' });
        expect(parsed.deviceType.personal).toBe(true);
        expect(device(6).assignedTo).toBeUndefined();
        expect(device(6, { assigned_to: null }).assignedTo).toBeUndefined();
        expect(device(6).deviceType.personal).toBeUndefined();
    });

    it('„Mir zuordnen“ sendet die Version und liest beide Stände', async () => {
        const answer = {
            device: detailJson(5, { assigned_to: { id: 7, name: 'Anna' }, version: 2 }),
            previous: detailJson(4, { status: 'used', status_label: 'benutzt' }),
        };
        const { fetch, requests } = respond(200, answer);
        const result = await postAssignSelf(5, { version: 1 }, fetch);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/devices\/5\/assign-self$/);
        expect(requests[0]?.body).toEqual({ version: 1 });
        expect(result.ok && result.data.previous?.identifier).toBe('M4');
        expect(parseAssignSelfResponse({ ...answer, previous: null })?.previous).toBeNull();
        expect(parseAssignSelfResponse({ device: answer.device })).toBeNull();
    });

    it('Admin setzt die Zuordnung über fields', async () => {
        const { fetch, requests } = respond(200, { device: detailJson(5) });
        await postDeviceFields(5, { version: 3, changes: { assignedToId: 7 } }, fetch);
        expect(requests[0]?.body).toEqual({ version: 3, assigned_to_id: 7 });
        const clear = respond(200, { device: detailJson(5) });
        await postDeviceFields(5, { version: 3, changes: { assignedToId: null } }, clear.fetch);
        expect(clear.requests[0]?.body).toEqual({ version: 3, assigned_to_id: null });
    });

    it('persönlich zuordenbar setzen', async () => {
        const { fetch, requests } = respond(200, {
            device_type: {
                id: 1,
                name: 'Atemschutzmaske',
                active: true,
                device_count: 0,
                personal: true,
            },
        });
        const result = await setDeviceTypePersonal(1, true, fetch);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/device-types\/1\/personal$/);
        expect(requests[0]?.body).toEqual({ personal: true });
        expect(result.ok && result.data.personal).toBe(true);
    });

    it('Übersicht: nur zugeordnete Ausrüstung, Filter in der Adresse', async () => {
        const json = {
            devices: [detailJson(5, { assigned_to: { id: 7, name: 'Anna' } })],
            device_types: [
                { id: 1, name: 'Atemschutzmaske', active: true, device_count: 3, personal: true },
            ],
        };
        expect(parseAssignmentOverview(json)?.devices).toHaveLength(1);
        expect(parseAssignmentOverview({ ...json, devices: [detailJson(6)] })).toBeNull();
        expect(parseAssignmentOverview({ devices: [] })).toBeNull();
        const { fetch, requests } = respond(200, json);
        await fetchAssignments({ deviceTypeId: 1, specId: 4 }, fetch);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/assignments\?device_type_id=1&spec_id=4$/);
        const all = respond(200, json);
        await fetchAssignments({}, all.fetch);
        expect(all.requests[0]?.url).toMatch(/\/api\/v1\/assignments$/);
    });
});

describe('Ansicht „Nach Ort“ (T31)', () => {
    const json = {
        devices: [
            { ...detailJson(4, { assigned_to: { id: 7, name: 'Anna' } }), place_id: 10 },
            {
                ...detailJson(5, {
                    assigned_to: { id: 8, name: 'Ben' },
                    location: { id: 30, name: 'Atemschutzwerkstatt', path: 'Atemschutzwerkstatt' },
                }),
                place_id: 30,
            },
            {
                ...detailJson(6, {
                    assigned_to: { id: 9, name: 'Cem' },
                    location: { id: 20, name: 'Lager', path: 'Lager' },
                }),
                place_id: 20,
            },
        ],
        device_types: [],
        places: [
            { id: 30, name: 'Atemschutzwerkstatt', kind: 'room', task: 'workshop' },
            { id: 20, name: 'Lager', kind: 'room', task: 'store' },
            { id: 10, name: 'HLF 20', kind: 'vehicle', task: null },
        ],
        wearers_without: [{ id: 12, name: 'Dora' }],
    };

    it('liest Orte und Geräteträger ohne; ältere Server ohne die Felder', () => {
        const overview = parseAssignmentOverview(json);
        expect(overview?.placeOf.get(4)).toBe(10);
        expect(overview?.wearersWithout).toEqual([{ id: 12, name: 'Dora' }]);
        expect(parseAssignmentOverview({ ...json, places: [{ id: 1, kind: 'x' }] })).toBeNull();
        const old = parseAssignmentOverview({ devices: json.devices, device_types: [] });
        expect(old?.places).toEqual([]);
        expect(old?.wearersWithout).toEqual([]);
    });

    it('gruppiert Fahrzeuge, Lager, Werkstatt und zählt je Art', () => {
        const overview = parseAssignmentOverview(json);
        if (overview === null) {
            throw new Error('ungültig');
        }
        const groups = groupByPlace(overview.devices, overview);
        expect(groups.map((group) => [group.place.name, group.category])).toEqual([
            ['HLF 20', 'vehicle'],
            ['Lager', 'store'],
            ['Atemschutzwerkstatt', 'workshop'],
        ]);
        const first = groups[0];
        expect(
            first === undefined ? '' : compartmentOf(first.devices[0] ?? mask(1), first.place),
        ).toBe('G1');
        const counts = placeCounts(groups);
        expect(counts).toEqual({ vehicle: 1, store: 1, workshop: 1 });
        expect(placeSummary(counts)).toBe('1 Fahrzeug · 1 Lager · 1 Werkstatt');
        expect(placeSummary({ vehicle: 2, store: 0, workshop: 0 })).toBe('2 Fahrzeug');

        // Ohne Ort vom Server: der Standort selbst als Raum.
        const fallback = groupByPlace(overview.devices, { placeOf: new Map(), places: [] });
        expect(fallback.every((group) => group.category === 'store')).toBe(true);
    });

    it('„Meine Ausrüstung“: nur die eigene, nach Typ und Nummer', () => {
        const list = [
            mask(12, { identifier: 'MA 12', assigned_to: { id: 7, name: 'Anna' } }),
            mask(3, { identifier: 'MA 3', assigned_to: { id: 7, name: 'Anna' } }),
            mask(5, { assigned_to: { id: 8, name: 'Ben' } }),
            mask(6),
        ];
        expect(myAssigned(list, 7).map((d) => d.identifier)).toEqual(['MA 3', 'MA 12']);
        expect(myAssigned(list, 99)).toEqual([]);
    });
});

describe('Freigaben eines Kontos', () => {
    const userJson = {
        id: 4,
        label: 'Anna',
        email: 'anna@example.org',
        name: 'Anna',
        display_name: 'Anna',
        role: 'user',
        role_label: 'Benutzer',
        role_id: 2,
        role_name: 'Benutzer',
        status: 'active',
        status_label: 'aktiv',
        locked: false,
        email_verified_at: '2026-10-01T10:00:00Z',
        created_at: '2026-10-01T09:00:00Z',
        invitation_code: null,
    };

    it('liest releases (fehlt = keine) und sendet spec_ids', async () => {
        expect(parseAdminUser(userJson)?.releases).toEqual([]);
        expect(parseAdminUser({ ...userJson, releases: [4, 6] })?.releases).toEqual([4, 6]);
        expect(parseAdminUser({ ...userJson, releases: ['x'] })).toBeNull();
        const { fetch, requests } = respond(200, { user: { ...userJson, releases: [4] } });
        const result = await setUserReleases(4, [4], fetch);
        expect(requests[0]?.url).toMatch(/\/api\/v1\/users\/4\/releases$/);
        expect(requests[0]?.body).toEqual({ spec_ids: [4] });
        expect(result.ok && result.data.releases).toEqual([4]);
    });
});

describe('Mir zuordnen', () => {
    it('Zustand je Ausrüstung', () => {
        expect(assignSelfState(device(1), 7)).toEqual({ kind: 'none' });
        expect(assignSelfState(mask(1), 7)).toEqual({ kind: 'free' });
        expect(
            assignSelfState(mask(1, { status: 'defective', status_label: 'defekt' }), 7),
        ).toEqual({ kind: 'not-ready' });
        expect(assignSelfState(mask(1, { assigned_to: { id: 7, name: 'Anna' } }), 7)).toEqual({
            kind: 'mine',
        });
        expect(assignSelfState(mask(1, { assigned_to: { id: 8, name: 'Ben' } }), 7)).toEqual({
            kind: 'other',
            name: 'Ben',
        });
    });

    it('bisherige Ausrüstung desselben Typs und Texte', () => {
        const list = [
            mask(1, { assigned_to: { id: 7, name: 'Anna' } }),
            mask(2, { assigned_to: { id: 8, name: 'Ben' } }),
            device(3, {
                assigned_to: { id: 7, name: 'Anna' },
                device_type: { id: 2, name: 'Funkgerät' },
            }),
            mask(4),
        ];
        const previous = previousAssigned(list, 7, 1, 4);
        expect(previous?.identifier).toBe('M1');
        expect(previousAssigned(list, 7, 1, 1)).toBeNull();
        const target = mask(4);
        expect(assignSelfQuestion(target, null)).toEqual({
            title: 'M4 Ihnen zuordnen?',
            description: 'M4 ist danach Ihre Atemschutzmaske.',
        });
        expect(assignSelfQuestion(target, previous).description).toBe(
            'M4 ersetzt Ihre bisherige Atemschutzmaske M1; M1 wird dabei als benutzt gemeldet.',
        );
        expect(assignSelfNotice(target, null)).toBe('M4 ist jetzt Ihnen zugeordnet.');
        expect(assignSelfNotice(target, previous)).toBe(
            'M4 ist jetzt Ihnen zugeordnet · M1 als benutzt gemeldet',
        );
    });
});

describe('Übersicht und Freigaben', () => {
    it('gruppiert je Person, Namen natürlich sortiert', () => {
        const groups = groupByAccount([
            mask(1, { assigned_to: { id: 9, name: 'Zoe' } }),
            mask(2, { assigned_to: { id: 7, name: 'anna' } }),
            mask(3, { assigned_to: { id: 9, name: 'Zoe' } }),
            mask(4),
        ]);
        expect(groups.map((group) => [group.name, group.devices.map((d) => d.identifier)])).toEqual(
            [
                ['anna', ['M2']],
                ['Zoe', ['M1', 'M3']],
            ],
        );
    });

    it('nur Spezifikationen mit Freigabe, deaktivierte markiert', () => {
        const options = releaseOptions([
            type({
                specs: [
                    { id: 4, name: 'Maskenbrille', requires_release: true, active: true },
                    { id: 5, name: 'Standard', requires_release: false, active: true },
                    { id: 6, name: 'Alt', requires_release: true, active: false },
                ],
            }),
            type({ id: 2, name: 'Funkgerät' }),
        ]);
        expect(options).toEqual([
            { id: 4, label: 'Atemschutzmaske: Maskenbrille', active: true },
            { id: 6, label: 'Atemschutzmaske: Alt', active: false },
        ]);
        expect(releasesText([6, 4], options)).toBe(
            'Atemschutzmaske: Maskenbrille, Atemschutzmaske: Alt',
        );
        expect(releasesText([], options)).toBe('');
    });
});
