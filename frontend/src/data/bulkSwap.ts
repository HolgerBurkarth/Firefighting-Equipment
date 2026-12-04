import type { DeviceListItem } from '../api/devices';
import type { Location } from '../api/locations';
import { topLocationOf } from './swap';

/**
 * Sammeltausch auf „Suchen“ (Plan `docs/PLAN-SAMMELTAUSCH.md`, Entscheidungen Holger 04.12.2026): Erfasste
 * Ausrüstung kommt von selbst in eine von drei Gruppen. „Heraus“ steht auf einem Fahrzeug (F2), „Ersatz“ ist
 * einsatzbereit und steht in einem Lager, Raum oder extern, alles andere ist „nicht tauschbar“ (mit Grund). Paare
 * bilden nur derselbe Ausrüstungstyp mit derselben Spezifikation (F3, F4; ohne nur mit ohne), in der Reihenfolge
 * des Erfassens. „Jetzt tauschen“ geht erst, wenn jede Ausrüstung aus „heraus“ und „Ersatz“ einen Partner hat (F1).
 */

export type BulkSwapRole = 'out' | 'in' | 'blocked';

export interface BulkSwapClass {
    readonly role: BulkSwapRole;
    /** Nur bei `blocked`: warum nicht tauschbar. */
    readonly reason: string | null;
}

export interface BulkSwapPair {
    readonly out: DeviceListItem;
    readonly in: DeviceListItem;
    /** Person, deren Zuordnung auf den Ersatz übergeht (F5), sonst null. */
    readonly person: string | null;
}

export interface BulkSwapUnpaired {
    readonly device: DeviceListItem;
    readonly role: 'out' | 'in';
    readonly reason: string;
}

export interface BulkSwapBlocked {
    readonly device: DeviceListItem;
    readonly reason: string;
}

export interface BulkSwapPlan {
    readonly pairs: readonly BulkSwapPair[];
    readonly unpaired: readonly BulkSwapUnpaired[];
    readonly blocked: readonly BulkSwapBlocked[];
    /** Paare vorhanden und keine Ausrüstung ohne Partner (F1). */
    readonly ready: boolean;
}

/** Höchstens so viele Ausrüstungen nimmt die Liste auf. */
export const BULK_SWAP_MAX_DEVICES = 100;

const TASK_REASONS: Readonly<Record<string, string>> = {
    collection: 'steht in der Sammelstelle',
    workshop: 'steht in der Werkstatt',
    returns: 'steht in der Rückgabe',
    borrower: 'ist verliehen',
};

/** In welche Gruppe gehört die Ausrüstung? `usedOnly`: Rolle mit „Bei Einmalgeräten nur Benutzt melden“. */
export function classifyForSwap(
    device: DeviceListItem,
    locations: readonly Location[] | null,
    usedOnly = false,
): BulkSwapClass {
    const blocked = (reason: string): BulkSwapClass => ({ role: 'blocked', reason });
    if (device.status === 'retired') {
        return blocked('ist ausgesondert');
    }
    if (device.onLoan === true) {
        return blocked('ist verliehen');
    }
    if (usedOnly && device.deviceType.singleUse === true) {
        return blocked('Einmalgerät – nur „Benutzt melden“');
    }
    const top = topLocationOf(locations, device.location.id);
    if (top === null) {
        return blocked('Standort unbekannt');
    }
    const taskReason =
        top.task === undefined || top.task === null ? undefined : TASK_REASONS[top.task];
    if (taskReason !== undefined) {
        return blocked(taskReason);
    }
    if (top.kind === 'vehicle' && top.task !== 'store') {
        return { role: 'out', reason: null };
    }
    if (device.status !== 'ready') {
        return blocked(`ist nicht einsatzbereit (${device.statusLabel})`);
    }
    if (device.assignedTo !== undefined) {
        return blocked(`ist ${device.assignedTo.name} zugeordnet`);
    }
    return { role: 'in', reason: null };
}

/** Typ und Spezifikation, wie sie zueinander passen müssen. */
function pairKey(device: DeviceListItem): string {
    return `${String(device.deviceType.id)}:${device.spec === undefined ? '-' : String(device.spec.id)}`;
}

/** „Atemschutzmaske · gelb“ bzw. „Atemschutzmaske“ ohne Spezifikation. */
export function kindText(device: DeviceListItem): string {
    return device.spec === undefined
        ? device.deviceType.name
        : `${device.deviceType.name} · ${device.spec.name}`;
}

/** Gruppen und Paare der erfassten Ausrüstung (in der Reihenfolge des Erfassens). */
export function planBulkSwap(
    devices: readonly DeviceListItem[],
    locations: readonly Location[] | null,
    usedOnly = false,
): BulkSwapPlan {
    const outs = new Map<string, DeviceListItem[]>();
    const ins = new Map<string, DeviceListItem[]>();
    const blocked: BulkSwapBlocked[] = [];
    for (const device of devices) {
        const found = classifyForSwap(device, locations, usedOnly);
        if (found.role === 'blocked') {
            blocked.push({ device, reason: found.reason ?? '' });
            continue;
        }
        const target = found.role === 'out' ? outs : ins;
        const key = pairKey(device);
        target.set(key, [...(target.get(key) ?? []), device]);
    }
    const pairs: BulkSwapPair[] = [];
    const unpaired: BulkSwapUnpaired[] = [];
    for (const [key, group] of outs) {
        const partners = ins.get(key) ?? [];
        group.forEach((out, index) => {
            const partner = partners[index];
            if (partner === undefined) {
                unpaired.push({
                    device: out,
                    role: 'out',
                    reason: `Es fehlt ein Ersatz: ${kindText(out)}`,
                });
            } else {
                pairs.push({
                    out,
                    in: partner,
                    person:
                        out.assignedTo !== undefined && out.deviceType.id === partner.deviceType.id
                            ? out.assignedTo.name
                            : null,
                });
            }
        });
    }
    for (const [key, group] of ins) {
        const taken = outs.get(key)?.length ?? 0;
        for (const device of group.slice(taken)) {
            unpaired.push({
                device,
                role: 'in',
                reason: `Keine passende Ausrüstung auf einem Fahrzeug: ${kindText(device)}`,
            });
        }
    }
    // Paare in der Reihenfolge des Erfassens der herausgehenden Ausrüstung.
    const order = new Map(devices.map((device, index) => [device.id, index]));
    const at = (device: DeviceListItem): number => order.get(device.id) ?? 0;
    pairs.sort((a, b) => at(a.out) - at(b.out));
    unpaired.sort((a, b) => at(a.device) - at(b.device));
    return { pairs, unpaired, blocked, ready: pairs.length > 0 && unpaired.length === 0 };
}

/** Was noch fehlt, solange „Jetzt tauschen“ gesperrt ist (sonst null). */
export function bulkSwapMissingText(plan: BulkSwapPlan, statusChosen: boolean): string | null {
    if (plan.pairs.length === 0 && plan.unpaired.length === 0) {
        return 'Bitte erfassen Sie die Ausrüstung vom Fahrzeug und ihren Ersatz.';
    }
    if (plan.unpaired.length > 0) {
        return plan.unpaired.length === 1
            ? 'Eine Ausrüstung hat noch keinen Partner – bitte den passenden Partner erfassen oder sie entfernen.'
            : `${String(plan.unpaired.length)} Ausrüstungen haben noch keinen Partner – bitte die passenden Partner erfassen oder sie entfernen.`;
    }
    return statusChosen ? null : 'Bitte wählen Sie den Zustand der alten Ausrüstung.';
}

/** Rückmeldung zu einer eben erfassten Ausrüstung (unter dem Kamerabild bzw. am Feld). */
export function addedText(device: DeviceListItem, found: BulkSwapClass): string {
    if (found.role === 'out') {
        return `${device.identifier} → heraus (${device.location.path})`;
    }
    if (found.role === 'in') {
        return `${device.identifier} → Ersatz (${device.location.path})`;
    }
    return `${device.identifier} nicht tauschbar: ${found.reason ?? ''}`;
}

/** Zusammenfassung für die Rückfrage vor „Jetzt tauschen“. */
export function bulkSwapConfirmText(plan: BulkSwapPlan, statusLabel: string): string {
    const count = plan.pairs.length;
    const head =
        count === 1
            ? `1 Paar wird getauscht. Die alte Ausrüstung kommt als „${statusLabel}“ heraus, der Ersatz an ihren Platz.`
            : `${String(count)} Paare werden getauscht. Die alten Ausrüstungen kommen als „${statusLabel}“ heraus, der Ersatz jeweils an ihren Platz.`;
    const people = plan.pairs.filter((pair) => pair.person !== null);
    if (people.length === 0) {
        return head;
    }
    const list = people
        .map(
            (pair) =>
                `${pair.in.identifier} an ${pair.person ?? ''} (statt ${pair.out.identifier})`,
        )
        .join(', ');
    return `${head} Zuordnung geht über: ${list}.`;
}
