import type { AssignmentOverview, AssignmentPlace } from '../api/assignments';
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

/** Art des Orts in der Ansicht „Nach Ort“ (T31): Werkstatt (Aufgabe), Fahrzeug (Art), sonst Lager bzw. Raum. */
export type PlaceCategory = 'vehicle' | 'store' | 'workshop';

export const PLACE_CATEGORIES: readonly PlaceCategory[] = ['vehicle', 'store', 'workshop'];

export const PLACE_CATEGORY_LABELS: Readonly<Record<PlaceCategory, string>> = {
    vehicle: 'auf Fahrzeugen',
    store: 'im Lager / Raum',
    workshop: 'in der Werkstatt',
};

export function placeCategory(place: Pick<AssignmentPlace, 'kind' | 'task'>): PlaceCategory {
    if (place.task === 'workshop') {
        return 'workshop';
    }
    return place.kind === 'vehicle' ? 'vehicle' : 'store';
}

/** Eine Gruppe der Ansicht „Nach Ort“: ein Fahrzeug bzw. Raum mit der zugeordneten Ausrüstung dort. */
export interface PlaceGroup {
    readonly place: AssignmentPlace;
    readonly category: PlaceCategory;
    readonly devices: readonly DeviceListItem[];
}

/**
 * Gruppiert je Ort: zuerst Fahrzeuge, dann Lager/Räume, dann Werkstatt, je Art nach Name (natürlich); in der Gruppe
 * nach Nummer. Ohne Ort vom Server (ältere Version) gilt der Standort selbst als Raum.
 */
export function groupByPlace(
    devices: readonly DeviceListItem[],
    overview: Pick<AssignmentOverview, 'placeOf' | 'places'>,
): PlaceGroup[] {
    const known = new Map(overview.places.map((place) => [place.id, place]));
    const groups = new Map<number, { place: AssignmentPlace; devices: DeviceListItem[] }>();
    for (const device of devices) {
        const placeId = overview.placeOf.get(device.id);
        const place = (placeId === undefined ? undefined : known.get(placeId)) ?? {
            id: -device.location.id,
            name: device.location.path,
            kind: 'room' as const,
            task: null,
        };
        const group = groups.get(place.id) ?? { place, devices: [] };
        group.devices.push(device);
        groups.set(place.id, group);
    }
    const collator = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });
    return [...groups.values()]
        .map((group) => ({
            place: group.place,
            category: placeCategory(group.place),
            devices: [...group.devices].sort((a, b) =>
                collator.compare(a.identifier, b.identifier),
            ),
        }))
        .sort(
            (a, b) =>
                PLACE_CATEGORIES.indexOf(a.category) - PLACE_CATEGORIES.indexOf(b.category) ||
                collator.compare(a.place.name, b.place.name),
        );
}

/** Anzahl je Art des Orts. */
export function placeCounts(groups: readonly PlaceGroup[]): Record<PlaceCategory, number> {
    const counts: Record<PlaceCategory, number> = { vehicle: 0, store: 0, workshop: 0 };
    for (const group of groups) {
        counts[group.category] += group.devices.length;
    }
    return counts;
}

/** Fach innerhalb des Orts („G1“), leer, wenn die Ausrüstung direkt am Ort ist. */
export function compartmentOf(device: DeviceListItem, place: AssignmentPlace): string {
    const prefix = `${place.name} / `;
    return device.location.path.startsWith(prefix) ? device.location.path.slice(prefix.length) : '';
}

/** Kurztext der Verteilung („22 Fahrzeug · 6 Lager · 3 Werkstatt“), nur Arten mit Ausrüstung. */
export function placeSummary(counts: Readonly<Record<PlaceCategory, number>>): string {
    const short: Record<PlaceCategory, string> = {
        vehicle: 'Fahrzeug',
        store: 'Lager',
        workshop: 'Werkstatt',
    };
    return PLACE_CATEGORIES.filter((category) => counts[category] > 0)
        .map((category) => `${String(counts[category])} ${short[category]}`)
        .join(' · ');
}

/** „Meine Ausrüstung“ (T31): die dem Konto zugeordnete Ausrüstung aus der lokalen Liste, nach Typ und Nummer. */
export function myAssigned(
    devices: readonly DeviceListItem[],
    accountId: number,
): DeviceListItem[] {
    const collator = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });
    return devices
        .filter((device) => device.assignedTo?.id === accountId)
        .sort(
            (a, b) =>
                collator.compare(a.deviceType.name, b.deviceType.name) ||
                collator.compare(a.identifier, b.identifier),
        );
}
