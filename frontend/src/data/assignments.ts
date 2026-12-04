import type { DeviceListItem, DeviceSummary } from '../api/devices';
import type { DeviceType } from '../api/deviceTypes';

/**
 * Zuordnung Ausrüstung → Person (Maskenverwaltung, M3/M4): Texte und Regeln der App, die der Server
 * verbindlich prüft (DeviceRepository::assignSelf).
 */

/** Was die Seite einer Ausrüstung zu „Mir zuordnen“ zeigt. */
export type AssignSelfState =
    /** Typ nicht persönlich zuordenbar: nichts zeigen. */
    | { readonly kind: 'none' }
    /** Schon diesem Konto zugeordnet. */
    | { readonly kind: 'mine' }
    /** Einem anderen Konto zugeordnet (ändern nur der Admin). */
    | { readonly kind: 'other'; readonly name: string }
    /** Frei und einsatzbereit: „Mir zuordnen“ möglich (mit dem Recht). */
    | { readonly kind: 'free' }
    /** Frei, aber nicht einsatzbereit. */
    | { readonly kind: 'not-ready' };

export function assignSelfState(device: DeviceSummary, accountId: number | null): AssignSelfState {
    if (device.deviceType.personal !== true) {
        return { kind: 'none' };
    }
    if (device.assignedTo !== undefined) {
        return device.assignedTo.id === accountId
            ? { kind: 'mine' }
            : { kind: 'other', name: device.assignedTo.name };
    }
    return device.status === 'ready' ? { kind: 'free' } : { kind: 'not-ready' };
}

/** Bisherige Ausrüstung desselben Typs dieses Kontos (aus der lokalen Liste), außer `exceptId`. */
export function previousAssigned(
    devices: readonly DeviceListItem[],
    accountId: number,
    typeId: number,
    exceptId: number,
): DeviceListItem | null {
    return (
        devices.find(
            (device) =>
                device.id !== exceptId &&
                device.deviceType.id === typeId &&
                device.assignedTo?.id === accountId,
        ) ?? null
    );
}

/** Text der Rückfrage vor „Mir zuordnen“. */
export function assignSelfQuestion(
    device: DeviceSummary,
    previous: DeviceSummary | null,
): { readonly title: string; readonly description: string } {
    return {
        title: `${device.identifier} Ihnen zuordnen?`,
        description:
            previous === null
                ? `${device.identifier} ist danach Ihre ${device.deviceType.name}.`
                : `${device.identifier} ersetzt Ihre bisherige ${device.deviceType.name} ${previous.identifier}; ${previous.identifier} wird dabei als benutzt gemeldet.`,
    };
}

/** Bestätigung nach „Mir zuordnen“. */
export function assignSelfNotice(device: DeviceSummary, previous: DeviceSummary | null): string {
    return previous === null
        ? `${device.identifier} ist jetzt Ihnen zugeordnet.`
        : `${device.identifier} ist jetzt Ihnen zugeordnet · ${previous.identifier} als benutzt gemeldet`;
}

/** Eine Gruppe der Übersicht „Zuordnungen“: ein Konto mit seiner Ausrüstung. */
export interface AssignmentGroup {
    readonly accountId: number;
    readonly name: string;
    readonly devices: readonly DeviceListItem[];
}

/** Gruppiert die Ausrüstung je Konto (Reihenfolge des Servers), Namen natürlich sortiert. */
export function groupByAccount(devices: readonly DeviceListItem[]): AssignmentGroup[] {
    const groups = new Map<number, { name: string; devices: DeviceListItem[] }>();
    for (const device of devices) {
        const owner = device.assignedTo;
        if (owner === undefined) {
            continue;
        }
        const group = groups.get(owner.id) ?? { name: owner.name, devices: [] };
        group.devices.push(device);
        groups.set(owner.id, group);
    }
    const collator = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });
    return [...groups.entries()]
        .map(([accountId, group]) => ({ accountId, name: group.name, devices: group.devices }))
        .sort((a, b) => collator.compare(a.name, b.name) || a.accountId - b.accountId);
}

/** Spezifikationen „nur mit Freigabe“ aller Typen, für die Freigaben eines Kontos. */
export interface ReleaseOption {
    readonly id: number;
    readonly label: string;
    readonly active: boolean;
}

export function releaseOptions(types: readonly DeviceType[]): ReleaseOption[] {
    const options: ReleaseOption[] = [];
    for (const type of types) {
        for (const spec of type.specs ?? []) {
            if (spec.requiresRelease) {
                options.push({
                    id: spec.id,
                    label: `${type.name}: ${spec.name}`,
                    active: spec.active && type.active,
                });
            }
        }
    }
    return options;
}

/** Freigaben als Text („Atemschutzmaske: Maskenbrille“), leer = keine. */
export function releasesText(
    releases: readonly number[],
    options: readonly ReleaseOption[],
): string {
    return options
        .filter((option) => releases.includes(option.id))
        .map((option) => option.label)
        .join(', ');
}
