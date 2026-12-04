import type { DeviceListItem } from '../api/devices';
import type { Loan, LoanPlace, LoanState } from '../api/loans';
import { daysBetween, localDateKey } from './changeTime';
import { rankDevices } from './deviceSearch';
import type { DashboardTile } from './dashboard';

/** `2026-11-12` → `12.11.2026`. */
export function germanDate(iso: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
    return match === null ? iso : `${match[3] ?? ''}.${match[2] ?? ''}.${match[1] ?? ''}`;
}

/** „Rückgabe bis 12.11.2026“, überfällig „seit 3 Tagen überfällig (bis 09.11.2026)“, ohne Frist „keine Frist“. */
export function dueText(loan: Pick<Loan, 'dueBackOn' | 'overdue' | 'daysOverdue'>): string {
    if (loan.dueBackOn === null) {
        return 'keine Frist';
    }
    if (!loan.overdue) {
        return `Rückgabe bis ${germanDate(loan.dueBackOn)}`;
    }
    const days = loan.daysOverdue === 1 ? '1 Tag' : `${String(loan.daysOverdue)} Tagen`;
    return `seit ${days} überfällig (bis ${germanDate(loan.dueBackOn)})`;
}

export interface LoanGroup {
    /** Eindeutig auf der Seite: `b<id>` je Leihnehmer, `a<grund>` je Grund außer Haus. */
    readonly key: string;
    /** Überschrift: Name des Leihnehmers bzw. der Grund. */
    readonly title: string;
    /** Verleih außer Haus (dann ist `title` der Grund und `borrower` der Standort „Außer Haus“). */
    readonly away: boolean;
    readonly borrower: LoanPlace;
    readonly loans: readonly Loan[];
    readonly overdue: number;
}

/** Ohne Grund (z. B. vor dem 04.12.2026 außer Haus verliehen). */
export const NO_REASON = 'ohne Grund';

const collator = new Intl.Collator('de', { numeric: true, sensitivity: 'base' });

/**
 * Übersicht „Unterwegs“ (Wunsch Phil, 04.12.2026): außer Haus nach Grund (natürlich sortiert, vorne), sonst nach
 * Leihnehmer (Reihenfolge des Servers). Gleiche Gründe ohne Rücksicht auf Groß-/Kleinschreibung gehören zusammen.
 */
export function groupLoans(loans: readonly Loan[]): LoanGroup[] {
    const groups: {
        key: string;
        title: string;
        away: boolean;
        borrower: LoanPlace;
        loans: Loan[];
    }[] = [];
    for (const loan of loans) {
        const title = loan.away ? (loan.reason ?? NO_REASON) : loan.borrower.name;
        const key = loan.away
            ? `a${title.toLocaleLowerCase('de')}`
            : `b${String(loan.borrower.id)}`;
        const group = groups.find((entry) => entry.key === key);
        if (group === undefined) {
            groups.push({ key, title, away: loan.away, borrower: loan.borrower, loans: [loan] });
        } else {
            group.loans.push(loan);
        }
    }
    const away = groups
        .filter((group) => group.away)
        .sort((a, b) => collator.compare(a.title, b.title));
    return [...away, ...groups.filter((group) => !group.away)].map((group) => ({
        ...group,
        overdue: group.loans.filter((loan) => loan.overdue).length,
    }));
}

/** „ausgegeben 01.12.2026 · seit 3 Tagen“ (Tage in der Ortszeit; am selben Tag „seit heute“). */
export function lentSinceText(lentAt: string, today: string): string {
    const day = localDateKey(new Date(lentAt));
    const days = Math.max(0, daysBetween(day, today));
    const since =
        days === 0 ? 'seit heute' : days === 1 ? 'seit 1 Tag' : `seit ${String(days)} Tagen`;
    return `ausgegeben ${germanDate(day)} · ${since}`;
}

/** Art des Verleihs im Fenster „Verleihen“. */
export type LendKind = 'place' | 'away';

/** Höchstlänge des Grundes (DeviceText::reason). */
export const REASON_MAX_LENGTH = 100;

/** Problem des Grundes oder null; Pflicht nur beim Verleih außer Haus. */
export function reasonProblem(reason: string, required: boolean): string | null {
    const text = reason.trim();
    if (text === '') {
        return required ? 'Bitte geben Sie den Grund an (z. B. Lehrgang).' : null;
    }
    return Array.from(text).length > REASON_MAX_LENGTH
        ? `Der Grund darf höchstens ${String(REASON_MAX_LENGTH)} Zeichen lang sein.`
        : null;
}

/** Zusammenfassung über der Liste: „7 verliehen, davon 2 überfällig“. */
export function loansSummary(state: Pick<LoanState, 'open' | 'overdue'>): string {
    if (state.open === 0) {
        return 'Zurzeit ist nichts verliehen.';
    }
    const base = `${String(state.open)} verliehen`;
    return state.overdue > 0 ? `${base}, davon ${String(state.overdue)} überfällig` : base;
}

/** Kachel „Verliehen“ des Dashboards. */
export function loansTile(counts: {
    readonly open: number;
    readonly overdue: number;
}): DashboardTile {
    return {
        value: String(counts.open),
        detail:
            counts.open === 0 ? 'Nichts verliehen' : `davon ${String(counts.overdue)} überfällig`,
    };
}

/** Eine Ausrüstung im Fenster „Verleihen“. */
export interface LendCandidate {
    readonly id: number;
    readonly version: number;
    readonly identifier: string;
    readonly typeName: string;
}

/** Problem der Eingabe im Fenster „Verleihen“ oder null. */
export function lendProblem(
    candidates: readonly LendCandidate[],
    borrowerId: string,
    contact: string,
): string | null {
    if (candidates.length === 0) {
        return 'Bitte mindestens eine Ausrüstung hinzufügen.';
    }
    if (borrowerId === '') {
        return 'Bitte wählen Sie den Leihnehmer.';
    }
    if (Array.from(contact.trim()).length > 100) {
        return 'Der Ansprechpartner darf höchstens 100 Zeichen lang sein.';
    }
    return null;
}

/**
 * Link im QR-Code des Aushangs der Rückgabe: `…/rueckgabe#schluessel=<Schlüssel>`; der Schlüssel steht nur
 * im Fragment und erreicht so nie die Server-Adresse (wie `#code=` bei der Registrierung).
 */
export function returnLink(key: string, baseUri: string = document.baseURI): string {
    return new URL(`rueckgabe#schluessel=${key}`, baseUri).href;
}

/** Adresse zum Abtippen auf dem Aushang, ohne Schema und Schlüssel. */
export function returnAddress(baseUri: string = document.baseURI): string {
    const url = new URL('rueckgabe', baseUri);
    return `${url.host}${url.pathname}`;
}

/** Zustand beim Zurückgeben, so heißen die Knöpfe auf der öffentlichen Seite. */
export const RETURN_CONDITIONS = [
    { value: 'ok', label: 'In Ordnung' },
    { value: 'used', label: 'Benutzt' },
    { value: 'defective', label: 'Defekt' },
] as const;

/**
 * Problem vor „Alle zurückgeben“ auf der öffentlichen Rückgabeseite oder null: Name fehlt bzw. zu lang, keine
 * Ausrüstung in der Liste.
 */
export function returnProblem(name: string, count: number): string | null {
    if (name.trim() === '') {
        return 'Bitte geben Sie Ihren Namen ein.';
    }
    if (Array.from(name.trim()).length > 100) {
        return 'Der Name darf höchstens 100 Zeichen lang sein.';
    }
    return count === 0 ? 'Bitte fügen Sie mindestens eine Ausrüstung hinzu.' : null;
}

/** Beschriftung des Knopfs zum Senden: „Zurückgeben“ bzw. „Alle zurückgeben (3)“. */
export function returnSubmitLabel(count: number): string {
    return count <= 1 ? 'Zurückgeben' : `Alle zurückgeben (${String(count)})`;
}

/** Bezeichnung eines Zustands wie die Knöpfe der Rückgabeseite. */
export function conditionLabel(value: string): string {
    return RETURN_CONDITIONS.find((entry) => entry.value === value)?.label ?? value;
}

/**
 * Enter mit einer Nummer, die es so nicht gibt (Anmerkung Phil, 01.12.2026: „12“ statt „MA 12“): die Ausrüstung der
 * besten Stufe der gestuften Suche; genau eine → übernehmen, mehrere → antippen lassen, keine → wie bisher.
 */
export function lendBestMatches(
    devices: readonly DeviceListItem[],
    query: string,
    chosenIds: readonly number[],
): DeviceListItem[] {
    const ranked = rankDevices(devices, query).filter(
        (entry) => entry.device.status !== 'retired' && !chosenIds.includes(entry.device.id),
    );
    const best = ranked[0]?.tier;
    return ranked.filter((entry) => entry.tier === best).map((entry) => entry.device);
}

/** Die Vorschläge der besten Stufe (Rückgabeseite, Stufe vom Server). */
export function bestSuggestions<T extends { readonly tier: number }>(list: readonly T[]): T[] {
    const best = Math.min(...list.map((entry) => entry.tier));
    return list.filter((entry) => entry.tier === best);
}

/** Meldung, wenn mehrere Ausrüstungen gleich gut zur Eingabe passen. */
export function chooseText(query: string, count: number): string {
    return `${String(count)} Ausrüstungen passen zu „${query}“ – bitte unten antippen.`;
}

/** Höchstens so viele Vorschläge zeigt „Verleihen“ unter dem Nummernfeld. */
export const LEND_SUGGESTION_LIMIT = 6;

/**
 * Vorschläge beim Tippen der Nummer (Wunsch Feuerwehr, 01.12.2026): gestufte Suche wie „Suchen“
 * (`rankDevices`, „12“ → MA 12, M12 vor HRT 120), ohne Ausrüstung, die schon in der Liste steht.
 */
export function lendSuggestions(
    devices: readonly DeviceListItem[],
    query: string,
    chosenIds: readonly number[],
    limit = LEND_SUGGESTION_LIMIT,
): DeviceListItem[] {
    if (query.trim() === '') {
        return [];
    }
    return rankDevices(devices, query)
        .map((entry) => entry.device)
        .filter((device) => device.status !== 'retired' && !chosenIds.includes(device.id))
        .slice(0, limit);
}
