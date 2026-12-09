import type { DeviceFeature, DeviceSummary } from '../api/devices';

/**
 * Merkmale einer Ausrüstung (docs/PLAN-MERKMALE.md): `features` des Servers; fehlt das Feld (Server bzw. Kopie vor den
 * Merkmalen), gilt `spec` als einziges Merkmal mit der Regel „Muss gleich sein“.
 */
export function featuresOf(
    device: Pick<DeviceSummary, 'spec' | 'features'>,
): readonly DeviceFeature[] {
    if (device.features !== undefined) {
        return device.features;
    }
    return device.spec === undefined ? [] : [{ ...device.spec, swapRule: 'match' }];
}

/** „gelb, Maskenbrille“ bzw. leer ohne Merkmale (wie DeviceFeature::text in PHP: nach Name). */
export function featureText(device: Pick<DeviceSummary, 'spec' | 'features'>): string {
    return featuresOf(device)
        .map((feature) => feature.name)
        .sort((a, b) => a.localeCompare(b, 'de', { numeric: true, sensitivity: 'base' }))
        .join(', ');
}

/** IDs der Merkmale (aufsteigend), z. B. für Formulare. */
export function featureIdsOf(device: Pick<DeviceSummary, 'spec' | 'features'>): number[] {
    return featuresOf(device)
        .map((feature) => feature.id)
        .sort((a, b) => a - b);
}

/**
 * Das erste Merkmal, dessen Tauschregel ein Tausch von `out` gegen `inn` verletzt, sonst null (wie
 * DeviceFeature::swapMismatch in PHP: zuerst die Merkmale der herausgehenden, je nach ID). Der Typ wird hier nicht
 * geprüft.
 */
export function swapMismatch(
    out: Pick<DeviceSummary, 'spec' | 'features'>,
    inn: Pick<DeviceSummary, 'spec' | 'features'>,
): DeviceFeature | null {
    const outFeatures = [...featuresOf(out)].sort((a, b) => a.id - b.id);
    const inFeatures = [...featuresOf(inn)].sort((a, b) => a.id - b.id);
    const outIds = new Set(outFeatures.map((feature) => feature.id));
    const inIds = new Set(inFeatures.map((feature) => feature.id));
    const seen = new Set<number>();
    for (const feature of [...outFeatures, ...inFeatures]) {
        if (seen.has(feature.id)) {
            continue;
        }
        seen.add(feature.id);
        const hasOut = outIds.has(feature.id);
        const hasIn = inIds.has(feature.id);
        const ok =
            feature.swapRule === 'any' ||
            (feature.swapRule === 'keep' ? !hasOut || hasIn : hasOut === hasIn);
        if (!ok) {
            return feature;
        }
    }
    return null;
}

/** Passt `inn` als Ersatz für `out`? Gleicher Typ und keine Tauschregel verletzt. */
export function swapFits(out: DeviceSummary, inn: DeviceSummary): boolean {
    return out.deviceType.id === inn.deviceType.id && swapMismatch(out, inn) === null;
}

/** Satz zur verletzten Regel wie die Meldung des Servers (ohne Nummern). */
export function mismatchText(feature: DeviceFeature): string {
    return feature.swapRule === 'keep'
        ? `Der Ersatz muss auch „${feature.name}“ haben.`
        : `Beim Merkmal „${feature.name}“ müssen beide gleich sein.`;
}
