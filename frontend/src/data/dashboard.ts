import type { TenantEventEntry } from '../api/deviceEvents';
import type { DeviceSummaryCounts } from '../api/deviceSummary';
import { eventLines } from './eventDisplay';
import { placeSummary, type PlaceCategory } from './assignments';

/** Texte der Kacheln auf dem Dashboard (Mockup „Main“). */
export interface DashboardTile {
    readonly value: string;
    readonly detail: string;
}

function count(n: number, singular: string, plural: string): string {
    return `${String(n)} ${n === 1 ? singular : plural}`;
}

/**
 * „42 von 45“, Anteil 0–100 für den Balken (ohne Geräte 0). Verliehene zählen nicht als einsatzbereit (Wunsch Phil,
 * 04.12.2026).
 */
export function readinessTile(summary: DeviceSummaryCounts): DashboardTile & { percent: number } {
    const ready = Math.max(0, summary.byStatus.ready - summary.readyOnLoan);
    return {
        value: `${String(ready)} von ${String(summary.total)}`,
        detail:
            summary.total === 0 ? 'Noch keine Ausrüstung erfasst' : 'Ausrüstungen einsatzbereit',
        percent: summary.total === 0 ? 0 : Math.round((ready / summary.total) * 100),
    };
}

/** „4“ mit „2 defekt · 1 in Wartung · 1 benutzt · 2 verliehen“ (Teile mit 0 entfallen; verliehen = einsatzbereite). */
export function notReadyTile(summary: DeviceSummaryCounts): DashboardTile {
    const { defective, maintenance, used } = summary.byStatus;
    const lent = summary.readyOnLoan;
    const parts = [
        ...(defective > 0 ? [`${String(defective)} defekt`] : []),
        ...(maintenance > 0 ? [`${String(maintenance)} in Wartung`] : []),
        ...(used > 0 ? [`${String(used)} benutzt`] : []),
        ...(lent > 0 ? [`${String(lent)} verliehen`] : []),
    ];
    return {
        value: String(defective + maintenance + used + lent),
        detail: parts.length === 0 ? 'Alle Ausrüstungen einsatzbereit' : parts.join(' · '),
    };
}

/** „Außer Betrieb“ (T21): Zahl der Standorte unter Sollbestand, „von 3 Standorten mit Sollbestand“. */
export function stockTile(counts: {
    readonly locations: number;
    readonly outOfService: number;
}): DashboardTile {
    const of = count(counts.locations, 'Standort', 'Standorten');
    return {
        value: String(counts.outOfService),
        detail:
            counts.outOfService === 0
                ? `Alle ${of} mit Sollbestand vollständig`
                : `von ${of} mit Sollbestand`,
    };
}

/**
 * „Persönliche Masken“ (T31): Zahl der zugeordneten, darunter die Verteilung „22 Fahrzeug · 6 Lager · 3 Werkstatt“;
 * `warning` nennt die Geräteträger ohne Zuordnung.
 */
export function assignmentsTile(counts: {
    readonly total: number;
    readonly byPlace: Readonly<Record<PlaceCategory, number>>;
    readonly wearersWithout: number;
}): DashboardTile & { readonly warning: string } {
    const summary = placeSummary(counts.byPlace);
    return {
        value: String(counts.total),
        detail: summary === '' ? 'Noch keine Ausrüstung zugeordnet' : summary,
        warning:
            counts.wearersWithout === 0
                ? ''
                : counts.wearersWithout === 1
                  ? '1 Geräteträger ohne Zuordnung'
                  : `${String(counts.wearersWithout)} Geräteträger ohne Zuordnung`,
    };
}

/** „2 überfällig“ mit „4 in den nächsten 30 Tagen“. */
export function inspectionTile(summary: DeviceSummaryCounts): DashboardTile {
    return {
        value: `${String(summary.overdue)} überfällig`,
        detail: `${String(summary.dueSoon)} in den nächsten ${String(summary.dueSoonDays)} Tagen`,
    };
}

/** Offene Hinweise im Protokoll und wartende Freischaltungen zusammen. */
export function openItemsTile(openNotices: number, pendingUsers: number): DashboardTile {
    const parts = [
        ...(openNotices > 0 ? [count(openNotices, 'Hinweis', 'Hinweise')] : []),
        ...(pendingUsers > 0 ? [count(pendingUsers, 'Freischaltung', 'Freischaltungen')] : []),
    ];
    return {
        value: String(openNotices + pendingUsers),
        detail: parts.length === 0 ? 'Nichts zu erledigen' : parts.join(' · '),
    };
}

/** Was ein Eintrag geändert hat, in einer Zeile („Standort: HLF 20 / G1 → Lager · …“). */
export function activityDetail(event: TenantEventEntry, now: Date = new Date()): string {
    return eventLines(event, now)
        .map((line) => `${line.label}: ${line.value}`)
        .join(' · ');
}
