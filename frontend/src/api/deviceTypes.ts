import { apiRequest, isRecord, type ApiResult } from './client';
import { isId } from './devices';

/**
 * Tauschregel eines Merkmals (= SwapRule in PHP, docs/PLAN-MERKMALE.md): `match` „Muss gleich sein“ (Standard),
 * `keep` „Ersatz muss es auch haben“, `any` „Beim Tausch egal“.
 */
export type SwapRule = 'match' | 'keep' | 'any';

export const SWAP_RULES: readonly SwapRule[] = ['match', 'keep', 'any'];

/** Bezeichnungen wie SwapRule::label() (per Test gleich). */
export const SWAP_RULE_LABELS: Readonly<Record<SwapRule, string>> = {
    match: 'Muss gleich sein',
    keep: 'Ersatz muss es auch haben',
    any: 'Beim Tausch egal',
};

export function isSwapRule(value: unknown): value is SwapRule {
    return typeof value === 'string' && (SWAP_RULES as readonly string[]).includes(value);
}

/** Merkmal eines Ausrüstungstyps (früher „Spezifikation“), z. B. „Maskenbrille“. */
export interface DeviceSpec {
    readonly id: number;
    readonly name: string;
    /** Tauschregel; fehlt das Feld (Server vor den Merkmalen): `match`. */
    readonly swapRule: SwapRule;
    /** Nur mit Freigabe am Konto selbst zuordenbar. */
    readonly requiresRelease: boolean;
    /** Deaktiviert = kein neuer Wert; vorhandene Ausrüstung behält ihn. */
    readonly active: boolean;
}

function parseSpecs(json: unknown): readonly DeviceSpec[] | null {
    if (json === undefined) {
        return [];
    }
    if (!Array.isArray(json)) {
        return null;
    }
    const specs: DeviceSpec[] = [];
    for (const entry of json) {
        if (
            !isRecord(entry) ||
            !isId(entry['id']) ||
            typeof entry['name'] !== 'string' ||
            typeof entry['requires_release'] !== 'boolean' ||
            typeof entry['active'] !== 'boolean' ||
            (entry['swap_rule'] !== undefined && !isSwapRule(entry['swap_rule']))
        ) {
            return null;
        }
        specs.push({
            id: entry['id'],
            name: entry['name'],
            swapRule: isSwapRule(entry['swap_rule']) ? entry['swap_rule'] : 'match',
            requiresRelease: entry['requires_release'],
            active: entry['active'],
        });
    }
    return specs;
}

/** Gerätetyp der Stadt (DeviceTypeJson). */
export interface DeviceType {
    readonly id: number;
    readonly name: string;
    /** Deaktiviert = kein Ziel für neue Geräte oder einen Typwechsel; vorhandene behalten ihn. */
    readonly active: boolean;
    /** Nicht ausgesonderte Geräte dieses Typs. */
    readonly deviceCount: number;
    /** Einmalgerät: wird nach dem Einsatz ersetzt statt gewartet (Phase 2, P2.3); fehlt = nein. */
    readonly singleUse?: true;
    /** Persönlich zuordenbar („Mir zuordnen“, Maskenverwaltung M3); fehlt = nein. */
    readonly personal?: true;
    /** Spezifikationen nach Name; fehlt = keine. */
    readonly specs?: readonly DeviceSpec[];
}

export function parseDeviceType(json: unknown): DeviceType | null {
    if (!isRecord(json)) {
        return null;
    }
    const { id, name, active } = json;
    const deviceCount = json['device_count'];
    const specs = parseSpecs(json['specs']);
    if (
        specs === null ||
        !isId(id) ||
        typeof name !== 'string' ||
        typeof active !== 'boolean' ||
        typeof deviceCount !== 'number' ||
        !Number.isSafeInteger(deviceCount) ||
        deviceCount < 0
    ) {
        return null;
    }
    return {
        id,
        name,
        active,
        deviceCount,
        ...(json['single_use'] === true && { singleUse: true as const }),
        ...(json['personal'] === true && { personal: true as const }),
        ...(specs.length > 0 && { specs }),
    };
}

export function parseDeviceTypeList(json: unknown): readonly DeviceType[] | null {
    if (!isRecord(json) || !Array.isArray(json['device_types'])) {
        return null;
    }
    const types: DeviceType[] = [];
    for (const entry of json['device_types']) {
        const type = parseDeviceType(entry);
        if (type === null) {
            return null;
        }
        types.push(type);
    }
    return types;
}

/** Antwort der ändernden Routen `{"device_type": …}`. */
export function parseDeviceTypeResponse(json: unknown): DeviceType | null {
    return isRecord(json) ? parseDeviceType(json['device_type']) : null;
}

/** GET device-types?include_inactive=1 (nach Name, auch deaktivierte; Verwaltung des Admins). */
export function fetchAllDeviceTypes(
    fetchFn?: typeof fetch,
): Promise<ApiResult<readonly DeviceType[]>> {
    return apiRequest('device-types?include_inactive=1', parseDeviceTypeList, {
        ...(fetchFn && { fetchFn }),
    });
}

/** POST device-types (Admin). Der Name geht unverändert, der Server entfernt Leerraum am Rand. */
export function createDeviceType(
    name: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest('device-types', parseDeviceTypeResponse, {
        method: 'POST',
        body: { name },
        ...(fetchFn && { fetchFn }),
    });
}

/** POST device-types/{id}/rename (Admin). */
export function renameDeviceType(
    id: number,
    name: string,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(`device-types/${String(id)}/rename`, parseDeviceTypeResponse, {
        method: 'POST',
        body: { name },
        ...(fetchFn && { fetchFn }),
    });
}

/** POST device-types/{id}/activate bzw. deactivate (Admin, wiederholbar). */
export function setDeviceTypeActive(
    id: number,
    active: boolean,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(
        `device-types/${String(id)}/${active ? 'activate' : 'deactivate'}`,
        parseDeviceTypeResponse,
        { method: 'POST', ...(fetchFn && { fetchFn }) },
    );
}

/** POST device-types/{id}/specs (Admin): neues Merkmal; Antwort der ganze Typ. */
export function createDeviceSpec(
    typeId: number,
    name: string,
    requiresRelease: boolean,
    swapRule: SwapRule = 'match',
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(`device-types/${String(typeId)}/specs`, parseDeviceTypeResponse, {
        method: 'POST',
        body: { name, requires_release: requiresRelease, swap_rule: swapRule },
        ...(fetchFn && { fetchFn }),
    });
}

/** Änderung einer Spezifikation; nur angegebene Felder. */
export interface DeviceSpecChange {
    readonly name?: string;
    readonly requiresRelease?: boolean;
    readonly active?: boolean;
    readonly swapRule?: SwapRule;
}

/** POST device-types/{id}/specs/{spec} (Admin, wiederholbar). */
export function updateDeviceSpec(
    typeId: number,
    specId: number,
    change: DeviceSpecChange,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(
        `device-types/${String(typeId)}/specs/${String(specId)}`,
        parseDeviceTypeResponse,
        {
            method: 'POST',
            body: {
                ...(change.name !== undefined && { name: change.name }),
                ...(change.requiresRelease !== undefined && {
                    requires_release: change.requiresRelease,
                }),
                ...(change.active !== undefined && { active: change.active }),
                ...(change.swapRule !== undefined && { swap_rule: change.swapRule }),
            },
            ...(fetchFn && { fetchFn }),
        },
    );
}

/** POST device-types/{id}/single-use (Admin, wiederholbar): als Einmalgerät markieren oder nicht. */
export function setDeviceTypeSingleUse(
    id: number,
    singleUse: boolean,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(`device-types/${String(id)}/single-use`, parseDeviceTypeResponse, {
        method: 'POST',
        body: { single_use: singleUse },
        ...(fetchFn && { fetchFn }),
    });
}

/** POST device-types/{id}/personal (Admin, wiederholbar): persönlich zuordenbar oder nicht. */
export function setDeviceTypePersonal(
    id: number,
    personal: boolean,
    fetchFn?: typeof fetch,
): Promise<ApiResult<DeviceType>> {
    return apiRequest(`device-types/${String(id)}/personal`, parseDeviceTypeResponse, {
        method: 'POST',
        body: { personal },
        ...(fetchFn && { fetchFn }),
    });
}
