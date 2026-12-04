import { apiRequest, isRecord, type ApiResult } from './client';
import { parseDeviceListItem, type DeviceListItem } from './devices';
import { parseDeviceType, type DeviceType } from './deviceTypes';

/** Antwort von GET assignments (Maskenverwaltung, M3, AssignmentListHandler). */
export interface AssignmentOverview {
    /** Zugeordnete Ausrüstung, nach Konto und Nummer; jede hat `assignedTo`. */
    readonly devices: readonly DeviceListItem[];
    /** Persönlich zuordenbare Ausrüstungstypen samt Spezifikationen (für die Filter). */
    readonly deviceTypes: readonly DeviceType[];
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
    for (const entry of json['devices']) {
        const device = parseDeviceListItem(entry);
        if (device?.assignedTo === undefined) {
            return null;
        }
        devices.push(device);
    }
    const deviceTypes: DeviceType[] = [];
    for (const entry of json['device_types']) {
        const type = parseDeviceType(entry);
        if (type === null) {
            return null;
        }
        deviceTypes.push(type);
    }
    return { devices, deviceTypes };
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
