// @vitest-environment node
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { DeviceType } from '../../src/api/deviceTypes';
import {
    DEVICE_SPEC_NAME_MAX_LENGTH,
    newSpecDraft,
    specDraftsOf,
    specListText,
    specOperations,
    specProblems,
} from '../../src/data/deviceSpecs';
import { filterFromQuery, filterToQuery, deviceListParams } from '../../src/data/deviceList';
import { searchDevices } from '../../src/data/deviceSearch';
import { device } from './support/devices';

const MASK: DeviceType = {
    id: 1,
    name: 'Atemschutzmaske',
    active: true,
    deviceCount: 3,
    specs: [
        { id: 10, name: 'Standard', requiresRelease: false, active: true, swapRule: 'match' },
        { id: 11, name: 'Maskenbrille', requiresRelease: true, active: true, swapRule: 'any' },
        { id: 12, name: 'Alt', requiresRelease: false, active: false, swapRule: 'match' },
    ],
};

describe('Spezifikationen eines Ausrüstungstyps (Maskenverwaltung, M1)', () => {
    it('Höchstlänge wie DeviceSpecName in PHP', () => {
        const php = readFileSync(
            new URL('../../../src/Device/DeviceSpecName.php', import.meta.url),
            'utf8',
        );
        expect(php).toContain(`const int MAX_LENGTH = ${String(DEVICE_SPEC_NAME_MAX_LENGTH)};`);
    });

    it('ohne Änderung nichts zu senden, neue leere Zeilen zählen nicht', () => {
        const drafts = [...specDraftsOf(MASK), newSpecDraft()];
        expect(specOperations(MASK.specs ?? [], drafts)).toEqual([]);
        expect(specProblems(drafts)).toEqual({});
    });

    it('sendet neue und nur geänderte Felder', () => {
        const drafts = specDraftsOf(MASK);
        const [standard, glasses, old] = drafts;
        if (standard === undefined || glasses === undefined || old === undefined) {
            throw new Error('Zeilen fehlen');
        }
        standard.name = '  Normal ';
        glasses.requiresRelease = false;
        old.active = true;
        const added = newSpecDraft();
        added.name = 'Gelbe Maske';
        added.requiresRelease = true;
        added.swapRule = 'keep';
        old.swapRule = 'any';
        expect(specOperations(MASK.specs ?? [], [...drafts, added])).toEqual([
            { kind: 'update', id: 10, change: { name: 'Normal' } },
            { kind: 'update', id: 11, change: { requiresRelease: false } },
            { kind: 'update', id: 12, change: { active: true, swapRule: 'any' } },
            { kind: 'create', name: 'Gelbe Maske', requiresRelease: true, swapRule: 'keep' },
        ]);
    });

    it('meldet leere bestehende, zu lange und doppelte Namen', () => {
        const drafts = specDraftsOf(MASK);
        const [first] = drafts;
        if (first === undefined) {
            throw new Error('Zeile fehlt');
        }
        first.name = ' ';
        const long = newSpecDraft();
        long.name = 'x'.repeat(DEVICE_SPEC_NAME_MAX_LENGTH + 1);
        const twin = newSpecDraft();
        twin.name = 'maskenbrille';
        const comma = newSpecDraft();
        comma.name = 'gelb, rot';
        const problems = specProblems([...drafts, long, twin, comma]);
        expect(problems[first.key]).toBe('Bitte einen Namen eingeben.');
        expect(problems[long.key]).toMatch(/^Höchstens 50 Zeichen/);
        expect(problems[twin.key]).toBe('Dieses Merkmal gibt es schon.');
        expect(problems[comma.key]).toMatch(/^Bitte ohne Komma/);
        expect(Object.keys(problems)).toHaveLength(4);
    });

    it('Liste zeigt aktive, Freigabe und Tauschregel gekennzeichnet', () => {
        expect(specListText(MASK)).toBe('Standard · Maskenbrille (Freigabe, beim Tausch egal)');
        expect(specListText({ id: 2, name: 'Funkgerät', active: true, deviceCount: 0 })).toBe('');
    });

    it('Filter der Ausrüstungsliste über die Adresse', () => {
        const filter = filterFromQuery({ typ: '1', spezifikation: '11' });
        expect(filter.specId).toBe(11);
        expect(filterToQuery(filter)).toEqual({ typ: '1', spezifikation: '11' });
        expect(deviceListParams(filter)).toMatchObject({ deviceTypeId: 1, specId: 11 });
        expect(filterFromQuery({ spezifikation: '0' }).specId).toBeNull();
    });

    it('Suche findet die Spezifikation und die Liste liest sie', () => {
        const list = [
            device(1, { spec: { id: 11, name: 'Maskenbrille' } }),
            device(2),
            device(3, { spec: { id: 13, name: 'Gelbe Maske' } }),
        ];
        expect(list.map((d) => d.spec?.name)).toEqual(['Maskenbrille', undefined, 'Gelbe Maske']);
        expect(searchDevices(list, 'brille').hits.map((d) => d.id)).toEqual([1]);
        expect(searchDevices(list, 'gelbe maske').hits.map((d) => d.id)).toEqual([3]);
    });
});
