import { describe, expect, it } from 'vitest';
import { SWAP_RULE_LABELS, SWAP_RULES } from '../../src/api/deviceTypes';
import { parseDeviceSummary } from '../../src/api/devices';
import {
    featureIdsOf,
    featureText,
    featuresOf,
    mismatchText,
    swapMismatch,
} from '../../src/data/features';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const MATCH = { id: 1, name: 'Standard', swapRule: 'match' as const };
const KEEP = { id: 2, name: 'gelb', swapRule: 'keep' as const };
const ANY = { id: 3, name: 'Maskenbrille', swapRule: 'any' as const };

function with_(...features: (typeof MATCH | typeof KEEP | typeof ANY)[]) {
    return { features };
}

describe('Merkmale (docs/PLAN-MERKMALE.md)', () => {
    it('Tauschregeln und Bezeichnungen wie SwapRule.php', () => {
        const php = readFileSync(resolve(__dirname, '../../../src/Device/SwapRule.php'), 'utf8');
        for (const rule of SWAP_RULES) {
            expect(php).toContain(`= '${rule}';`);
            expect(php).toContain(`'${SWAP_RULE_LABELS[rule]}'`);
        }
    });

    it('ohne `features` gilt `spec` als einziges Merkmal', () => {
        expect(featuresOf({})).toEqual([]);
        expect(featuresOf({ spec: { id: 5, name: 'gelb' } })).toEqual([
            { id: 5, name: 'gelb', swapRule: 'match' },
        ]);
        expect(featureText(with_(KEEP, ANY))).toBe('gelb, Maskenbrille');
        expect(featureIdsOf(with_(ANY, KEEP))).toEqual([2, 3]);
    });

    it('Regeln je Merkmal', () => {
        // Muss gleich sein: in beide Richtungen.
        expect(swapMismatch(with_(MATCH), {})).toEqual(MATCH);
        expect(swapMismatch({}, with_(MATCH))).toEqual(MATCH);
        // Ersatz muss es auch haben: nur die herausgehende zählt.
        expect(swapMismatch(with_(KEEP), {})).toEqual(KEEP);
        expect(swapMismatch({}, with_(KEEP))).toBeNull();
        // Egal.
        expect(swapMismatch(with_(ANY), {})).toBeNull();
        expect(swapMismatch({}, with_(ANY))).toBeNull();
        expect(swapMismatch(with_(KEEP, ANY), with_(KEEP))).toBeNull();
        expect(mismatchText(KEEP)).toBe('Der Ersatz muss auch „gelb“ haben.');
        expect(mismatchText(MATCH)).toBe('Beim Merkmal „Standard“ müssen beide gleich sein.');
    });

    it('liest `features` des Servers', () => {
        const raw = {
            id: 1,
            identifier: 'M1',
            scan_code: null,
            device_type: { id: 1, name: 'Atemschutzmaske' },
            spec: { id: 2, name: 'gelb' },
            features: [
                { id: 3, name: 'Maskenbrille', swap_rule: 'any' },
                { id: 2, name: 'gelb', swap_rule: 'keep' },
            ],
            location: { id: 1, name: 'HLF', path: 'HLF' },
            status: 'ready',
            status_label: 'einsatzbereit',
            next_inspection_due: null,
            version: 1,
        };
        expect(parseDeviceSummary(raw)?.features).toEqual([ANY, KEEP]);
        expect(parseDeviceSummary({ ...raw, features: [] })?.features).toBeUndefined();
        expect(parseDeviceSummary({ ...raw, features: 'x' })).toBeNull();
    });
});
