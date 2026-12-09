import {
    SWAP_RULE_LABELS,
    type DeviceSpec,
    type DeviceSpecChange,
    type DeviceType,
    type SwapRule,
} from '../api/deviceTypes';
import { nameProblem, phpTrim, sameName } from './masterData';

/** Höchstlänge des Namens eines Merkmals (= DeviceSpecName::MAX_LENGTH, per Test gleich). */
export const DEVICE_SPEC_NAME_MAX_LENGTH = 50;

/**
 * Eine Zeile der Merkmale (früher Spezifikationen) im Fenster eines Ausrüstungstyps: bestehende mit ID, neue ohne;
 * je Merkmal die Tauschregel (docs/PLAN-MERKMALE.md). `key` hält Vue die Zeile stabil, auch bei neuen.
 */
export interface SpecDraft {
    readonly key: string;
    readonly id: number | null;
    name: string;
    requiresRelease: boolean;
    active: boolean;
    swapRule: SwapRule;
}

/** Zeilen zum Bearbeiten aus dem gespeicherten Stand des Typs. */
export function specDraftsOf(type: DeviceType | null): SpecDraft[] {
    return (type?.specs ?? []).map((spec) => ({
        key: `spec-${String(spec.id)}`,
        id: spec.id,
        name: spec.name,
        requiresRelease: spec.requiresRelease,
        active: spec.active,
        swapRule: spec.swapRule,
    }));
}

let nextKey = 0;

/** Neue, leere Zeile. */
export function newSpecDraft(): SpecDraft {
    nextKey += 1;
    return {
        key: `new-${String(nextKey)}`,
        id: null,
        name: '',
        requiresRelease: false,
        active: true,
        swapRule: 'match',
    };
}

/** Was gesendet wird: neue Merkmale und Änderungen an bestehenden (nur geänderte Felder). */
export type SpecOperation =
    | {
          readonly kind: 'create';
          readonly name: string;
          readonly requiresRelease: boolean;
          readonly swapRule: SwapRule;
      }
    | { readonly kind: 'update'; readonly id: number; readonly change: DeviceSpecChange };

/**
 * Änderungen gegenüber dem gespeicherten Stand. Neue Zeilen ohne Namen zählen nicht (leer gelassen);
 * Namen gehen getrimmt wie PHP `trim()`.
 */
export function specOperations(
    saved: readonly DeviceSpec[],
    drafts: readonly SpecDraft[],
): SpecOperation[] {
    const operations: SpecOperation[] = [];
    for (const draft of drafts) {
        const name = phpTrim(draft.name);
        if (draft.id === null) {
            if (name !== '') {
                operations.push({
                    kind: 'create',
                    name,
                    requiresRelease: draft.requiresRelease,
                    swapRule: draft.swapRule,
                });
            }
            continue;
        }
        const before = saved.find((spec) => spec.id === draft.id);
        if (before === undefined) {
            continue;
        }
        const change: {
            name?: string;
            requiresRelease?: boolean;
            active?: boolean;
            swapRule?: SwapRule;
        } = {};
        if (name !== before.name) {
            change.name = name;
        }
        if (draft.requiresRelease !== before.requiresRelease) {
            change.requiresRelease = draft.requiresRelease;
        }
        if (draft.active !== before.active) {
            change.active = draft.active;
        }
        if (draft.swapRule !== before.swapRule) {
            change.swapRule = draft.swapRule;
        }
        if (Object.keys(change).length > 0) {
            operations.push({ kind: 'update', id: draft.id, change });
        }
    }
    return operations;
}

/**
 * Probleme je Zeile (Schlüssel `key`): Name wie DeviceNameRules (bestehende dürfen nicht leer werden,
 * neue leere zählen nicht) und gleicher Name innerhalb des Typs (wie der Server ohne Groß- und
 * Kleinschreibung; verbindlich bleibt 409 name_taken).
 */
export function specProblems(drafts: readonly SpecDraft[]): Record<string, string> {
    const problems: Record<string, string> = {};
    drafts.forEach((draft, index) => {
        if (draft.id === null && phpTrim(draft.name) === '') {
            return;
        }
        const problem =
            nameProblem(draft.name, DEVICE_SPEC_NAME_MAX_LENGTH) ??
            (draft.name.includes(',')
                ? 'Bitte ohne Komma (es trennt die Merkmale in der CSV-Datei).'
                : null);
        if (problem !== null) {
            problems[draft.key] = problem;
            return;
        }
        const duplicate = drafts.some(
            (other, otherIndex) =>
                otherIndex < index &&
                phpTrim(other.name) !== '' &&
                sameName(other.name, draft.name),
        );
        if (duplicate) {
            problems[draft.key] = 'Dieses Merkmal gibt es schon.';
        }
    });
    return problems;
}

/**
 * Kurztext der Merkmale eines Typs für die Liste, z. B. „gelb (Ersatz muss es auch haben) · Maskenbrille (Freigabe,
 * beim Tausch egal)“; die Standardregel „Muss gleich sein“ steht nicht dabei.
 */
export function specListText(type: DeviceType): string {
    return (type.specs ?? [])
        .filter((spec) => spec.active)
        .map((spec) => {
            const notes = [
                ...(spec.requiresRelease ? ['Freigabe'] : []),
                ...(spec.swapRule === 'match' ? [] : [swapRuleShort(spec.swapRule)]),
            ];
            return notes.length === 0 ? spec.name : `${spec.name} (${notes.join(', ')})`;
        })
        .join(' · ');
}

/** Regel klein geschrieben für Klammern, z. B. „beim Tausch egal“. */
export function swapRuleShort(rule: SwapRule): string {
    const label = SWAP_RULE_LABELS[rule];
    return rule === 'any' ? label.charAt(0).toLowerCase() + label.slice(1) : label;
}
