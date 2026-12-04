import type { Page } from '@playwright/test';
import {
    expect,
    HTTP_ERROR_CONSOLE,
    NETWORK_ERROR_CONSOLE,
    meBody,
    permissionsJson,
    test,
    type MockRequest,
    type MockResponse,
} from './fixtures';
import { barcode, cameraCounts, cameraReleased, fakeCamera, showCode } from './support/camera';
import { deviceJson, devicesEndpoint, locationJson } from './support/devices';
import { horizontalOverflow, unreachableControls } from './support/layout';

/**
 * Sammeltausch auf „Suchen“ (Plan docs/PLAN-SAMMELTAUSCH.md, 04.12.2026): Knopf „Tauschen“ öffnet `?tauschen=1`.
 * Erfasste Ausrüstung kommt selbst in „heraus“ (Fahrzeug), „Ersatz“ (Lager) oder „nicht tauschbar“; Paare nur aus
 * gleichem Typ und gleicher Spezifikation; „Jetzt tauschen“ erst ohne Ausrüstung ohne Partner, dann je Paar
 * POST devices/swap. Geht eine Zuordnung über, nennen Paar, Rückfrage und Beleg die Person.
 */

const SEARCH = { search: 'read' } as const;
const YELLOW = { id: 9, name: 'Gelbe Maske' };
const ANNA = { id: 3, name: 'Anna Träger' };
const LAGER = { id: 30, name: 'Lager', path: 'Lager' };

const M1 = deviceJson(1, { identifier: 'M1', assigned_to: ANNA });
const G2 = deviceJson(2, {
    identifier: 'G2',
    spec: YELLOW,
    location: { id: 10, name: 'HLF 20', path: 'HLF 20' },
});
const L3 = deviceJson(3, { identifier: 'L3', spec: YELLOW, location: LAGER });
const L4 = deviceJson(4, { identifier: 'L4', location: LAGER });
const X5 = deviceJson(5, {
    identifier: 'X5',
    status: 'used',
    status_label: 'benutzt',
    location: { id: 40, name: 'Kleiderkammer', path: 'Kleiderkammer' },
});
const L6 = deviceJson(6, { identifier: 'L6', spec: YELLOW, location: LAGER });
const ALL = [M1, G2, L3, L4, X5, L6];

const LOCATIONS = {
    'GET api/v1/locations': {
        status: 200,
        body: {
            locations: [
                locationJson(10, 'HLF 20', [{ id: 11, name: 'G1', count: 1 }]),
                { ...locationJson(30, 'Lager', [], 'room', 3), task: 'store' },
                { ...locationJson(40, 'Kleiderkammer', [], 'room', 1), task: 'collection' },
            ],
        },
    },
} as const;

function me(actions: readonly string[]) {
    return {
        status: 200,
        body: meBody('user', 'Gerd', permissionsJson(SEARCH, actions, false)),
    } as const;
}

function byId(id: number): Record<string, unknown> {
    const found = ALL.find((device) => device['id'] === id);
    if (found === undefined) {
        throw new Error(`Unbekannte ID ${String(id)}`);
    }
    return found;
}

/** POST devices/swap: Ersatz an den Platz der alten, Zuordnung geht über. */
function swapped(request: MockRequest): MockResponse {
    const body = request.body as { out: { id: number }; in: { id: number } };
    const out = byId(body.out.id);
    return {
        status: 200,
        body: {
            out: { ...out, version: 2, status: 'defective', assigned_to: null },
            in: {
                ...byId(body.in.id),
                version: 2,
                location: out['location'],
                ...(out['assigned_to'] !== undefined && { assigned_to: out['assigned_to'] }),
            },
            swap_id: 'a'.repeat(32),
        },
    };
}

async function openSwap(page: Page): Promise<void> {
    await page.goto('/firefighting/test/suchen');
    await page.getByTestId('bulk-swap-open').click();
    await expect(page).toHaveURL(/\/suchen\?tauschen=1$/);
    await expect(page.getByRole('heading', { level: 1, name: 'Tauschen' })).toBeVisible();
    await expect(page.getByTestId('bulk-swap-code')).toBeFocused();
}

async function add(page: Page, text: string): Promise<void> {
    const field = page.getByTestId('bulk-swap-code');
    await field.fill(text);
    await field.press('Enter');
    await expect(field).toHaveValue('');
}

test.describe('Sammeltausch', () => {
    test.use({
        api: {
            'GET api/v1/auth/me': me(['book.move', 'book.status', 'device.swap']),
            'GET api/v1/devices': devicesEndpoint(ALL),
            ...LOCATIONS,
            'POST api/v1/devices/swap': swapped,
        },
    });

    test('Gruppen, Paare und Person; „Jetzt tauschen“ bucht je Paar', async ({
        page,
        apiRequests,
    }) => {
        await openSwap(page);
        await add(page, 'M1');
        await expect(page.getByTestId('bulk-swap-added')).toHaveText('M1 → heraus (HLF 20 / G1)');
        await add(page, 'L4');
        await add(page, 'G2');
        await add(page, 'L6');
        await add(page, 'X5');
        await add(page, 'L3');

        const pairs = page.getByTestId('bulk-swap-pair');
        await expect(pairs).toHaveCount(2);
        await expect(pairs.nth(0)).toContainText('M1');
        await expect(pairs.nth(0)).toContainText('L4');
        await expect(pairs.nth(0).getByTestId('bulk-swap-person')).toContainText(
            'Zuordnung geht über: L4 gehört danach Anna Träger',
        );
        await expect(pairs.nth(1)).toContainText('G2');
        await expect(pairs.nth(1)).toContainText('L6');
        await expect(pairs.nth(1)).toContainText('Atemschutzmaske · Gelbe Maske');
        await expect(page.getByTestId('bulk-swap-blocked')).toContainText(
            'X5steht in der Sammelstelle',
        );
        // Gelb nur gegen gelb: L3 hat keinen Partner, „Jetzt tauschen“ ist gesperrt (F1).
        await expect(page.getByTestId('bulk-swap-unpaired')).toContainText(
            'Keine passende Ausrüstung auf einem Fahrzeug: Atemschutzmaske · Gelbe Maske',
        );
        const submit = page.getByTestId('bulk-swap-submit');
        await expect(submit).toBeDisabled();
        await expect(page.getByTestId('bulk-swap-missing')).toContainText('keinen Partner');

        await page.getByRole('button', { name: 'L3 entfernen' }).click();
        await expect(page.getByTestId('bulk-swap-missing')).toHaveText(
            'Bitte wählen Sie den Zustand der alten Ausrüstung.',
        );
        await expect(submit).toBeDisabled();
        await page.getByTestId('bulk-swap-state-defective').click();
        await expect(submit).toHaveText('Jetzt tauschen (2)');
        await submit.click();

        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText('2 Paare werden getauscht');
        await expect(confirm).toContainText('Zuordnung geht über: L4 an Anna Träger (statt M1).');
        await confirm.getByRole('button', { name: 'Jetzt tauschen' }).click();

        const receipt = page.getByTestId('bulk-swap-receipt');
        await expect(receipt).toHaveText([
            'M1 ⇄ L4 · getauscht · L4 jetzt Anna Träger zugeordnet',
            'G2 ⇄ L6 · getauscht',
        ]);
        await expect(page.getByTestId('bulk-swap-result')).toBeFocused();
        // Übrig bleibt nur die nicht tauschbare Ausrüstung.
        await expect(page.getByTestId('bulk-swap-pair')).toHaveCount(0);
        await expect(page.getByTestId('bulk-swap-blocked')).toContainText('X5');

        const sent = apiRequests.filter(
            (r) => r.method === 'POST' && r.path === 'api/v1/devices/swap',
        );
        expect(sent.map((r) => r.body)).toEqual([
            expect.objectContaining({
                out: { id: 1, version: 1 },
                in: { id: 4, version: 1 },
                out_status: 'defective',
            }),
            expect.objectContaining({
                out: { id: 2, version: 1 },
                in: { id: 6, version: 1 },
                out_status: 'defective',
            }),
        ]);

        await page.getByTestId('bulk-swap-close').click();
        await expect(page).toHaveURL(/\/firefighting\/test\/suchen$/);
        await expect(page.getByTestId('bulk-swap-open')).toBeFocused();
    });

    test('doppelt und unbekannt werden gemeldet', async ({ page }) => {
        await openSwap(page);
        await add(page, 'M1');
        const field = page.getByTestId('bulk-swap-code');
        await field.fill('M1');
        await field.press('Enter');
        await expect(page.getByTestId('bulk-swap-problem')).toHaveText(
            'M1 steht schon in der Liste.',
        );
        await field.fill('ZZZ');
        await field.press('Enter');
        await expect(page.getByTestId('bulk-swap-problem')).toHaveText(
            'Keine Ausrüstung mit diesem Code gefunden.',
        );
        await expect(field).toHaveValue('ZZZ');
    });

    test('mit der Kamera mehrere Codes nacheinander', async ({ page }) => {
        await fakeCamera(page, {
            kind: 'codes',
            symbols: [await barcode('M1', 'Code128'), await barcode('L4', 'Code128')],
        });
        await openSwap(page);
        await page.getByTestId('bulk-swap-scan').click();
        const scanner = page.getByTestId('code-scanner');
        const message = scanner.getByTestId('scanner-message');
        await expect(message).toHaveText('M1 → heraus (HLF 20 / G1)');
        await showCode(page, 1);
        await expect(message).toHaveText('L4 → Ersatz (Lager)');
        await scanner.getByRole('button', { name: 'Fertig' }).click();
        await expect(scanner).toHaveCount(0);
        await expect(page.getByTestId('bulk-swap-pair')).toHaveCount(1);
        expect(await cameraCounts(page)).toEqual(cameraReleased(1));
    });

    for (const width of [390, 768, 1024]) {
        test(`Breiten: ${String(width)} px alle Bedienelemente erreichbar`, async ({ page }) => {
            await page.setViewportSize({ width, height: 900 });
            await openSwap(page);
            await add(page, 'M1');
            await add(page, 'L4');
            await add(page, 'X5');
            await expect(page.getByTestId('bulk-swap-pair')).toHaveCount(1);
            expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
            expect(await unreachableControls(page, '[data-testid="bulk-swap-pair"]')).toEqual([]);
            // Die Leiste mit „Jetzt tauschen“ klebt unten: die Zeile erst in die Mitte scrollen.
            await page.getByTestId('bulk-swap-blocked').evaluate((list) => {
                list.scrollIntoView({ block: 'center' });
            });
            expect(await unreachableControls(page, '[data-testid="bulk-swap-blocked"] li')).toEqual(
                [],
            );
        });
    }
});

test.describe('Sammeltausch: gescheitertes Paar bleibt', () => {
    test.use({
        api: {
            'GET api/v1/auth/me': me(['book.move', 'book.status', 'device.swap']),
            'GET api/v1/devices': devicesEndpoint(ALL),
            ...LOCATIONS,
            'POST api/v1/devices/swap': (request) => {
                const body = request.body as { out: { id: number } };
                return body.out.id === 2
                    ? {
                          status: 409,
                          body: {
                              error: 'rule_violation',
                              message: 'G2 lässt sich nicht ersetzen.',
                          },
                      }
                    : swapped(request);
            },
        },
        allowedConsoleError: HTTP_ERROR_CONSOLE,
    });

    test('Fehler des Servers am Paar, das andere ist getauscht', async ({ page }) => {
        await openSwap(page);
        for (const text of ['M1', 'L4', 'G2', 'L6']) {
            await add(page, text);
        }
        await page.getByTestId('bulk-swap-state-used').click();
        await page.getByTestId('bulk-swap-submit').click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Jetzt tauschen' }).click();

        await expect(page.getByTestId('bulk-swap-receipt')).toHaveText([
            'M1 ⇄ L4 · getauscht · L4 jetzt Anna Träger zugeordnet',
        ]);
        const pair = page.getByTestId('bulk-swap-pair');
        await expect(pair).toHaveCount(1);
        await expect(pair.getByTestId('bulk-swap-pair-error')).toHaveText(
            'G2 lässt sich nicht ersetzen.',
        );
    });
});

test.describe('Sammeltausch: keine Verbindung', () => {
    test.use({
        api: {
            'GET api/v1/auth/me': me(['book.move', 'book.status', 'device.swap']),
            'GET api/v1/devices': devicesEndpoint(ALL),
            ...LOCATIONS,
            'POST api/v1/devices/swap': 'abort',
        },
        allowedConsoleError: NETWORK_ERROR_CONSOLE,
    });

    test('jedes Paar kommt in die Warteschlange, die Person wird genannt', async ({ page }) => {
        await openSwap(page);
        for (const text of ['M1', 'L4']) {
            await add(page, text);
        }
        await page.getByTestId('bulk-swap-state-used').click();
        await page.getByTestId('bulk-swap-submit').click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Jetzt tauschen' }).click();

        await expect(page.getByTestId('bulk-swap-receipt')).toHaveText([
            'M1 ⇄ L4 · gespeichert, wird gesendet, sobald eine Verbindung besteht · L4 jetzt Anna Träger zugeordnet',
        ]);
        await page.getByTestId('bulk-swap-close').click();
        await expect(page.getByTestId('booking-queue')).toContainText('M1');
    });
});

test.describe('Sammeltausch: ohne Recht', () => {
    test.use({
        api: {
            'GET api/v1/auth/me': me(['book.move', 'book.status']),
            'GET api/v1/devices': devicesEndpoint(ALL),
            ...LOCATIONS,
        },
    });

    test('kein Knopf, die Adresse zeigt „Suchen“', async ({ page }) => {
        await page.goto('/firefighting/test/suchen?tauschen=1');
        await expect(page.getByRole('searchbox', { name: 'Ausrüstung suchen' })).toBeVisible();
        await expect(page.getByTestId('bulk-swap-open')).toHaveCount(0);
        await expect(page.getByTestId('bulk-swap')).toHaveCount(0);
    });
});
