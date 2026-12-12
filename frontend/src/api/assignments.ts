import { apiRequest, isRecord, type ApiResult } from './client';
import { parseDeviceListItem, type DeviceListItem } from './devices';
import { parseDeviceType, type DeviceType } from './deviceTypes';
import { isLocationTask, type LocationKind, type LocationTaskId } from './locations';

/** Ort der Ausrüstung: Standort der Ebene 1 (ein Fach gehört zu seinem Fahrzeug bzw. Raum), T31. */
export interface AssignmentPlace {
    readonly id: number;
    readonly name: string;
    readonly kind: LocationKind;
    readonly task: LocationTaskId | null;
}

/** Geräteträger ohne Zuordnung (T31). */
export interface WearerWithout {
    readonly id: number;
    readonly name: string;
}

/** Antwort von GET assignments (Maskenverwaltung, M3, AssignmentListHandler). */
export interface AssignmentOverview {
    /** Zugeordnete Ausrüstung, nach Konto und Nummer; jede hat `assignedTo`. */
    readonly devices: readonly DeviceListItem[];
    /** Persönlich zuordenbare Ausrüstungstypen samt Spezifikationen (für die Filter). */
    readonly deviceTypes: readonly DeviceType[];
    /** Ort je Ausrüstung (ID der Ausrüstung → ID des Orts); fehlt bei älteren Servern. */
    readonly placeOf: ReadonlyMap<number, number>;
    /** Orte der Ausrüstung (fehlt bei älteren Servern: leer). */
    readonly places: readonly AssignmentPlace[];
    /** Geräteträger ohne Zuordnung (fehlt bei älteren Servern: leer). */
    readonly wearersWithout: readonly WearerWithout[];
}

function isKind(value: unknown): value is LocationKind {
    return value === 'vehicle' || value === 'room' || value === 'external';
}

function parsePlace(json: unknown): AssignmentPlace | null {
    if (
        !isRecord(json) ||
        typeof json['id'] !== 'number' ||
        typeof json['name'] !== 'string' ||
        !isKind(json['kind'])
    ) {
        return null;
    }
    const task = json['task'] ?? null;
    if (task !== null && !isLocationTask(task)) {
        return null;
    }
    return { id: json['id'], name: json['name'], kind: json['kind'], task };
}

function parseWearer(json: unknown): WearerWithout | null {
    return isRecord(json) && typeof json['id'] === 'number' && typeof json['name'] === 'string'
        ? { id: json['id'], name: json['name'] }
        : null;
}

export function parseAssignmentOverview(json: unknown): AssignmentOverview | null {
    if (
        !isRecord(json) ||
        !Array.isArray(json['devices']) ||
        !Array.isArray(json['device_types'])
    ) {
        return null;
    }
    const devices: DeviceListItem[] = [];
    const placeOf = new Map<number, number>();
    for (const entry of json['devices']) {
        const device = parseDeviceListItem(entry);
        if (device?.assignedTo === undefined) {
            return null;
        }
        devices.push(device);
        const placeId = isRecord(entry) ? entry['place_id'] : undefined;
        if (typeof placeId === 'number') {
            placeOf.set(device.id, placeId);
        }
    }
    const places: AssignmentPlace[] = [];
    for (const entry of Array.isArray(json['places']) ? json['places'] : []) {
        const place = parsePlace(entry);
        if (place === null) {
            return null;
        }
        places.push(place);
    }
    const wearersWithout: WearerWithout[] = [];
    for (const entry of Array.isArray(json['wearers_without']) ? json['wearers_without'] : []) {
        const wearer = parseWearer(entry);
        if (wearer === null) {
            return null;
        }
        wearersWithout.push(wearer);
    }
    const deviceTypes: DeviceType[] = [];
    for (const entry of json['device_types']) {
        const type = parseDeviceType(entry);
        if (type === null) {
            return null;
        }
        deviceTypes.push(type);
    }
    return { devices, deviceTypes, placeOf, places, wearersWithout };
}

/** GET assignments[?device_type_id&spec_id] (Bereich devices Ansehen). */
export function fetchAssignments(
    filter: { readonly deviceTypeId?: number; readonly specId?: number },
    fetchFn?: typeof fetch,
): Promise<ApiResult<AssignmentOverview>> {
    const search = new URLSearchParams();
    if (filter.deviceTypeId !== undefined) {
        search.set('device_type_id', String(filter.deviceTypeId));
    }
    if (filter.specId !== undefined) {
        search.set('spec_id', String(filter.specId));
    }
    const query = search.toString();
    return apiRequest(`assignments${query === '' ? '' : `?${query}`}`, parseAssignmentOverview, {
        ...(fetchFn && { fetchFn }),
    });
}
