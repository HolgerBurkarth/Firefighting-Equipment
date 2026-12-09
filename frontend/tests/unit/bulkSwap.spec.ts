import { describe, expect, it } from 'vitest';
import type { DeviceListItem } from '../../src/api/devices';
import type { Location } from '../../src/api/locations';
import {
    addedText,
    bulkSwapConfirmText,
    bulkSwapMissingText,
    classifyForSwap,
    planBulkSwap,
} from '../../src/data/bulkSwap';

function location(
    id: number,
    name: string,
    kind: string,
    task: string | null = null,
    children: readonly { id: number; name: string }[] = [],
): Location {
    return {
        id,
        name,
        kind,
        kindLabel: kind,
        level: 1,
        parentId: null,
        active: true,
        deviceCount: 0,
        deviceCountTotal: 0,
        task,
        children: children.map((child) => ({
            ...child,
            kind,
            level: 2,
            parentId: id,
            active: true,
            deviceCount: 0,
        })),
    } as unknown as Location;
}

const LOCATIONS: readonly Location[] = [
    location(1, 'HLF 20', 'vehicle', null, [{ id: 11, name: 'G1' }]),
    location(2, 'Lager', 'room', 'store'),
    location(3, 'Kleiderkammer', 'room', 'collection'),
    location(4, 'Werkstatt', 'room', 'workshop'),
    location(5, 'Hattingen', 'external', 'borrower'),
    location(6, 'Schrank', 'room'),
    location(7, 'Rollwagen', 'vehicle', 'store'),
];

interface Options {
    readonly type?: number;
    readonly spec?: { id: number; name: string };
    readonly status?: string;
    readonly assignedTo?: { id: number; name: string };
    readonly onLoan?: boolean;
    readonly singleUse?: boolean;
}

function device(
    id: number,
    identifier: string,
    locationId: number,
    options: Options = {},
): DeviceListItem {
    const type = options.type ?? 1;
    const path =
        locationId === 11
            ? 'HLF 20 / G1'
            : (LOCATIONS.find((l) => l.id === locationId)?.name ?? '?');
    return {
        id,
        identifier,
        scanCode: null,
        deviceType: {
            id: type,
            name: type === 1 ? 'Atemschutzmaske' : 'Funkgerät',
            ...(options.singleUse === true && { singleUse: true }),
        },
        location: { id: locationId, name: path, path },
        status: options.status ?? 'ready',
        statusLabel: options.status ?? 'einsatzbereit',
        nextInspectionDue: null,
        version: 1,
        serialNumber: null,
        manufacturer: null,
        model: null,
        stateChangedAt: null,
        ...(options.spec !== undefined && { spec: options.spec }),
        ...(options.assignedTo !== undefined && { assignedTo: options.assignedTo }),
        ...(options.onLoan === true && { onLoan: true }),
    } as unknown as DeviceListItem;
}

const YELLOW = { id: 9, name: 'gelb' };

describe('Gruppen des Sammeltauschs', () => {
    it('Fahrzeug (auch im Fach, Status egal) = heraus', () => {
        expect(classifyForSwap(device(1, 'M1', 1), LOCATIONS).role).toBe('out');
        expect(classifyForSwap(device(2, 'M2', 11, { status: 'defective' }), LOCATIONS).role).toBe(
            'out',
        );
    });

    it('einsatzbereit in Lager, Raum oder Fahrzeug mit Aufgabe Lager = Ersatz', () => {
        expect(classifyForSwap(device(1, 'M1', 2), LOCATIONS).role).toBe('in');
        expect(classifyForSwap(device(2, 'M2', 6), LOCATIONS).role).toBe('in');
        expect(classifyForSwap(device(3, 'M3', 7), LOCATIONS).role).toBe('in');
    });

    it('nicht tauschbar mit Grund', () => {
        const reason = (entry: DeviceListItem, usedOnly = false): string | null =>
            classifyForSwap(entry, LOCATIONS, usedOnly).reason;
        expect(reason(device(1, 'M1', 1, { status: 'retired' }))).toBe('ist ausgesondert');
        expect(reason(device(2, 'M2', 5, { onLoan: true }))).toBe('ist verliehen');
        expect(reason(device(3, 'M3', 3))).toBe('steht in der Sammelstelle');
        expect(reason(device(4, 'M4', 4))).toBe('steht in der Werkstatt');
        expect(reason(device(5, 'M5', 2, { status: 'used' }))).toBe(
            'ist nicht einsatzbereit (used)',
        );
        expect(reason(device(6, 'M6', 2, { assignedTo: { id: 3, name: 'Anna' } }))).toBe(
            'ist Anna zugeordnet',
        );
        expect(reason(device(7, 'M7', 99))).toBe('Standort unbekannt');
        expect(reason(device(8, 'M8', 1, { singleUse: true }), true)).toBe(
            'Einmalgerät – nur „Benutzt melden“',
        );
        expect(classifyForSwap(device(8, 'M8', 1, { singleUse: true }), LOCATIONS).role).toBe(
            'out',
        );
    });
});

describe('Paare des Sammeltauschs', () => {
    it('gleicher Typ und gleiche Spezifikation in der Reihenfolge des Erfassens', () => {
        const plan = planBulkSwap(
            [
                device(1, 'M1', 1),
                device(2, 'G2', 11, { spec: YELLOW }),
                device(3, 'L3', 2, { spec: YELLOW }),
                device(4, 'L4', 2),
                device(5, 'F5', 1, { type: 2 }),
                device(6, 'F6', 6, { type: 2 }),
            ],
            LOCATIONS,
        );
        expect(plan.pairs.map((p) => `${p.out.identifier}-${p.in.identifier}`)).toEqual([
            'M1-L4',
            'G2-L3',
            'F5-F6',
        ]);
        expect(plan.unpaired).toEqual([]);
        expect(plan.ready).toBe(true);
    });

    it('gelb nur gegen gelb, ohne Partner gesperrt (F1, F4)', () => {
        const plan = planBulkSwap(
            [device(1, 'G1', 1, { spec: YELLOW }), device(2, 'L2', 2), device(3, 'X3', 3)],
            LOCATIONS,
        );
        expect(plan.pairs).toEqual([]);
        expect(plan.unpaired.map((u) => [u.device.identifier, u.reason])).toEqual([
            ['G1', 'Es fehlt ein Ersatz: Atemschutzmaske · gelb'],
            ['L2', 'Keine passende Ausrüstung auf einem Fahrzeug: Atemschutzmaske'],
        ]);
        expect(plan.blocked.map((b) => b.device.identifier)).toEqual(['X3']);
        expect(plan.ready).toBe(false);
        expect(bulkSwapMissingText(plan, true)).toBe(
            '2 Ausrüstungen haben noch keinen Partner – bitte die passenden Partner erfassen oder sie entfernen.',
        );
    });

    it('Tauschregeln (Phil 09.12.2026): Brille egal, gelb muss bleiben, größte Zuordnung', () => {
        const yellow = { id: 9, name: 'gelb', swapRule: 'keep' as const };
        const glasses = { id: 8, name: 'Maskenbrille', swapRule: 'any' as const };
        const withFeatures = (
            entry: DeviceListItem,
            features: readonly (typeof yellow | typeof glasses)[],
        ): DeviceListItem => ({ ...entry, features });
        // B1 (Brille) passt zu beiden Ersatz-Masken, G2 (gelb) nur zu der gelben L4: Die einfache
        // Reihenfolge gäbe B1 die gelbe; die größte Zuordnung findet beide Paare.
        const plan = planBulkSwap(
            [
                withFeatures(device(1, 'B1', 1), [glasses]),
                withFeatures(device(2, 'G2', 11), [yellow]),
                withFeatures(device(4, 'L4', 2), [yellow, glasses]),
                device(3, 'L3', 2),
            ],
            LOCATIONS,
        );
        expect(plan.pairs.map((p) => `${p.out.identifier}-${p.in.identifier}`)).toEqual([
            'B1-L3',
            'G2-L4',
        ]);
        expect(plan.ready).toBe(true);
        // Gelb heraus, kein gelber Ersatz: kein Paar.
        const none = planBulkSwap(
            [withFeatures(device(2, 'G2', 11), [yellow]), device(3, 'L3', 2)],
            LOCATIONS,
        );
        expect(none.pairs).toEqual([]);
        expect(none.unpaired[0]?.reason).toBe('Es fehlt ein Ersatz: Atemschutzmaske · gelb');
    });

    it('nicht tauschbare sperren nicht, der Zustand fehlt noch', () => {
        const plan = planBulkSwap(
            [device(1, 'M1', 1), device(2, 'L2', 2), device(3, 'X3', 4)],
            LOCATIONS,
        );
        expect(plan.ready).toBe(true);
        expect(bulkSwapMissingText(plan, false)).toBe(
            'Bitte wählen Sie den Zustand der alten Ausrüstung.',
        );
        expect(bulkSwapMissingText(plan, true)).toBeNull();
        expect(bulkSwapMissingText(planBulkSwap([], LOCATIONS), true)).toBe(
            'Bitte erfassen Sie die Ausrüstung vom Fahrzeug und ihren Ersatz.',
        );
    });

    it('Zuordnung geht über und wird genannt (F5)', () => {
        const plan = planBulkSwap(
            [device(1, 'M1', 1, { assignedTo: { id: 3, name: 'Anna' } }), device(2, 'L2', 2)],
            LOCATIONS,
        );
        expect(plan.pairs[0]?.person).toBe('Anna');
        expect(bulkSwapConfirmText(plan, 'Benutzt')).toBe(
            '1 Paar wird getauscht. Die alte Ausrüstung kommt als „Benutzt“ heraus, der Ersatz an ihren Platz. Zuordnung geht über: L2 an Anna (statt M1).',
        );
    });

    it('Rückmeldung je erfasster Ausrüstung', () => {
        const out = device(1, 'M1', 11);
        expect(addedText(out, classifyForSwap(out, LOCATIONS))).toBe('M1 → heraus (HLF 20 / G1)');
        const blocked = device(2, 'M2', 3);
        expect(addedText(blocked, classifyForSwap(blocked, LOCATIONS))).toBe(
            'M2 nicht tauschbar: steht in der Sammelstelle',
        );
    });
});
