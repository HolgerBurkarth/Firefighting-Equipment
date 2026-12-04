import type { Page } from '@playwright/test';
import { expect, HTTP_ERROR_CONSOLE, test, type MockRequest, type MockResponse } from './fixtures';
import { barcode, cameraCounts, cameraReleased, fakeCamera, showCode } from './support/camera';
import { horizontalOverflow, smallTargets } from './support/layout';

/**
 * Rückgabe ohne Anmeldung (Phase 2, P2.6): Der QR-Code des Aushangs führt zu `rueckgabe#schluessel=…`.
 * Die Seite braucht keine Sitzung (kein `auth/me`), liest den Schlüssel aus dem Fragment und sendet nur
 * an `returns/check`, `returns/suggest` und `returns`. Der Schlüssel steht in keiner angefragten Adresse.
 */

const KEY = 'Sk1_aus-dem-Aushang_0123456789abcdefghijklmnop';

const UNKNOWN =
    'Diese Nummer kennen wir nicht oder die Ausrüstung ist nicht verliehen. Bitte schreiben Sie sie so wie auf dem Etikett, z. B. HRT 14.';

function invalid(message: string): MockResponse {
    return { status: 400, body: { error: 'invalid_request', message } };
}

/** Alle Adressen, die die Seite anfragt (der Schlüssel darf in keiner stehen). */
function recordUrls(page: Page): string[] {
    const urls: string[] = [];
    page.on('request', (request) => urls.push(request.url()));
    return urls;
}

const checks: unknown[] = [];
const returns: unknown[] = [];
const suggests: unknown[] = [];
/** Nummern, deren nächstes `POST returns` einmal scheitert. */
const failOnce = new Set<string>();

const LENT: Record<string, string> = { 'HRT 16': 'Atemschutzgerät', 'HRT 17': 'Atemschutzmaske' };

/** GS1-Scan-Code des Etiketts von HRT 17 (Charge, dann GS, dann Seriennummer). */
const GS1_HRT_17 = '0104006381333931' + '10A1' + '' + '21HRT17';

function answer(request: MockRequest): MockResponse {
    checks.push(request.body);
    const { code: sent } = request.body as { code: string };
    const code = sent === GS1_HRT_17 ? 'HRT 17' : sent;
    const type = LENT[code];
    return type !== undefined
        ? {
              status: 200,
              body: { identifier: code, device_type: type, location: 'Rückgabe' },
          }
        : code === 'HRT 14'
          ? {
                status: 400,
                body: {
                    error: 'invalid_request',
                    message: 'HRT 14 wurde bereits zurückgegeben. Sie müssen nichts weiter tun.',
                    details: { identifier: 'HRT 14', returned_at: '2026-11-12T10:02:00Z' },
                },
            }
          : invalid(UNKNOWN);
}

function give(request: MockRequest): MockResponse {
    returns.push(request.body);
    const { code } = request.body as { code: string };
    if (failOnce.delete(code)) {
        return {
            status: 409,
            body: { error: 'rule_violation', message: `${code} lässt sich gerade nicht buchen.` },
        };
    }
    return {
        status: 200,
        body: {
            identifier: code,
            device_type: LENT[code] ?? 'Atemschutzgerät',
            location: 'Rückgabe',
            status_label: 'defekt',
            returned_at: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
        },
    };
}

function suggest(request: MockRequest): MockResponse {
    suggests.push(request.body);
    const { q } = request.body as { q: string };
    const hits = Object.entries(LENT)
        .filter(([identifier]) => identifier.replace(/ /g, '').includes(q.replace(/ /g, '')))
        .map(([identifier, type]) => ({
            identifier,
            device_type: type,
            tier: identifier.endsWith(` ${q}`) ? 2 : 4,
        }));
    return { status: 200, body: { suggestions: hits } };
}

test.beforeEach(() => {
    checks.length = 0;
    returns.length = 0;
    suggests.length = 0;
    failOnce.clear();
});

test.describe('Mit Schlüssel', () => {
    test.use({
        allowedConsoleError: HTTP_ERROR_CONSOLE,
        api: {
            'POST api/v1/returns/check': answer,
            'POST api/v1/returns': give,
            'POST api/v1/returns/suggest': suggest,
        },
    });

    for (const width of [390, 768, 1024]) {
        test(`Bildliche Anleitung (Runde 14): vier Schritte bei ${String(width)} px ohne Überstand`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 900 });
            await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
            await page.getByTestId('return-steps').locator('summary').click();
            const steps = page.getByTestId('return-page').getByTestId('how-to-step');
            await expect(steps).toHaveCount(4);
            await expect(steps.first()).toContainText('QR-Code scannen');
            await expect(steps.nth(3)).toContainText('Ablegen');
            await expect(steps.first().getByRole('img')).toBeVisible();
            expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        });
    }

    test('eine Nummer: hinzufügen, Name und Zustand, zurückgeben, Beleg, weitere Ausrüstung', async ({
        page,
    }) => {
        const urls = recordUrls(page);
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Ausrüstung zurückgeben' }),
        ).toBeVisible();
        await expect(page).not.toHaveURL(/schluessel/);

        await page.getByTestId('return-code').fill('HRT 99');
        await page.getByTestId('return-check').click();
        await expect(page.getByTestId('return-problem')).toHaveText(UNKNOWN);
        await expect(page.getByTestId('return-row')).toHaveCount(0);

        await page.getByTestId('return-code').fill('HRT 16');
        await page.getByTestId('return-code').press('Enter');
        await expect(page.getByTestId('return-found')).toContainText('HRT 16 · Atemschutzgerät');
        await expect(page.getByTestId('return-found')).toContainText('„Rückgabe“');
        await expect(page.getByTestId('return-row')).toHaveCount(1);
        await expect(page.getByTestId('return-code')).toHaveValue('');
        await expect(page.getByTestId('return-submit')).toHaveText('Zurückgeben');

        await page.getByTestId('return-submit').click();
        await expect(page.getByTestId('return-problem')).toHaveText(
            'Bitte geben Sie Ihren Namen ein.',
        );
        await page.getByTestId('return-name').fill('Herr Maier');
        await page.getByLabel('Defekt').check();
        await page.getByLabel('Hinweis (optional)').fill('Sprung im Visier');
        await page.getByTestId('return-submit').click();

        // U1: Beleg mit Nummer, Zustand, Hinweis, Zeit und dem Satz, dass nichts weiter zu tun ist.
        const receipt = page.getByTestId('return-done');
        await expect(receipt).toContainText('Ihre Rückgabe ist angekommen');
        await expect(page.getByTestId('return-receipt')).toContainText('HRT 16 (Atemschutzgerät)');
        await expect(page.getByTestId('return-receipt')).toContainText('Defekt');
        await expect(page.getByTestId('return-receipt')).toContainText('heute');
        await expect(receipt).toContainText('Hinweis: Sprung im Visier');
        await expect(receipt).toContainText('„Rückgabe“');
        await expect(receipt).toContainText('Sie müssen nichts weiter tun');
        expect(returns).toEqual([
            {
                key: KEY,
                code: 'HRT 16',
                name: 'Herr Maier',
                condition: 'defective',
                comment: 'Sprung im Visier',
            },
        ]);
        expect(checks.at(-1)).toEqual({ key: KEY, code: 'HRT 16' });

        await page.getByTestId('return-next').click();
        // U22: der Fokus steht wieder im Nummernfeld, der Name bleibt.
        await expect(page.getByTestId('return-code')).toBeFocused();
        await expect(page.getByTestId('return-code')).toHaveValue('');
        await expect(page.getByTestId('return-name')).toHaveValue('Herr Maier');
        await expect(page.getByTestId('return-row')).toHaveCount(0);
        expect(urls.filter((url) => url.includes(KEY))).toEqual([]);
        expect(urls.some((url) => url.includes('auth/me'))).toBe(false);
    });

    test('mehrere: Vorschläge, Zustand für alle und je Zeile, eine scheitert und bleibt', async ({
        page,
    }) => {
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-name').fill('Frau Weber');
        await page.getByTestId('return-code').fill('1');
        const suggestions = page.getByTestId('return-suggestion');
        await expect(suggestions).toHaveCount(2);
        await expect(suggestions.first()).toHaveText(/HRT 16\s*Atemschutzgerät/);
        expect(suggests.at(-1)).toEqual({ key: KEY, q: '1' });
        await suggestions.first().click();
        await expect(page.getByTestId('return-row')).toHaveCount(1);
        await page.getByTestId('return-code').fill('HRT');
        // Schon in der Liste: nur noch HRT 17 als Vorschlag.
        await expect(suggestions).toHaveCount(1);
        await suggestions.first().click();
        const rows = page.getByTestId('return-row');
        await expect(rows).toHaveCount(2);

        await page.getByLabel('Benutzt').check();
        await expect(rows.nth(0).getByRole('button', { name: 'Benutzt' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await rows.nth(1).getByRole('button', { name: 'Defekt' }).click();
        await expect(page.getByTestId('return-submit')).toHaveText('Alle zurückgeben (2)');

        failOnce.add('HRT 17');
        await page.getByTestId('return-submit').click();
        await expect(page.getByTestId('return-done')).toContainText(
            'Angekommen – die übrigen bitte erneut senden',
        );
        await expect(page.getByTestId('receipt-row')).toHaveCount(1);
        await expect(rows).toHaveCount(1);
        await expect(rows.first().getByTestId('return-row-error')).toHaveText(
            'HRT 17 lässt sich gerade nicht buchen.',
        );
        await page.getByTestId('return-submit').click();

        await expect(page.getByTestId('return-done')).toContainText('Ihre Rückgabe ist angekommen');
        await expect(page.getByTestId('receipt-row')).toHaveCount(2);
        await expect(page.getByTestId('receipt-row').first()).toContainText('Benutzt');
        await expect(page.getByTestId('receipt-row').nth(1)).toContainText('Defekt');
        expect(returns).toEqual([
            { key: KEY, code: 'HRT 16', name: 'Frau Weber', condition: 'used' },
            { key: KEY, code: 'HRT 17', name: 'Frau Weber', condition: 'defective' },
            { key: KEY, code: 'HRT 17', name: 'Frau Weber', condition: 'defective' },
        ]);
    });

    test('Enter mit einem Teil der Nummer: einziger Treffer wird genommen, sonst antippen', async ({
        page,
    }) => {
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-code').fill('16');
        await page.getByTestId('return-code').press('Enter');
        await expect(page.getByTestId('return-list')).toContainText('HRT 16');
        await expect(page.getByTestId('return-code')).toHaveValue('');

        await page.getByTestId('return-code').fill('1');
        await page.getByTestId('return-check').click();
        // Nur noch HRT 17 offen (HRT 16 steht in der Liste) → genommen.
        await expect(page.getByTestId('return-row')).toHaveCount(2);

        await page
            .getByTestId('return-row')
            .first()
            .getByRole('button', { name: 'Entfernen' })
            .click();
        await page
            .getByTestId('return-row')
            .first()
            .getByRole('button', { name: 'Entfernen' })
            .click();
        await page.getByTestId('return-code').fill('HRT');
        await page.getByTestId('return-check').click();
        await expect(page.getByTestId('return-problem')).toHaveText(
            '2 Ausrüstungen passen zu „HRT“ – bitte unten antippen.',
        );
        await expect(page.getByTestId('return-suggestion')).toHaveCount(2);
    });

    test('mit der Kamera mehrere Codes nacheinander', async ({ page }) => {
        await fakeCamera(page, {
            kind: 'codes',
            symbols: [await barcode('HRT 16', 'Code128'), await barcode('HRT 17', 'Code128')],
        });
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-scan').click();
        const scanner = page.getByTestId('code-scanner');
        const message = scanner.getByTestId('scanner-message');
        await expect(message).toHaveText('HRT 16 (Atemschutzgerät) hinzugefügt.');
        await showCode(page, 1);
        await expect(message).toHaveText('HRT 17 (Atemschutzmaske) hinzugefügt.');
        await showCode(page, 0);
        await expect(message).toHaveText('HRT 16 steht schon in der Liste.');
        await scanner.getByRole('button', { name: 'Fertig' }).click();
        await expect(scanner).toHaveCount(0);
        await expect(page.getByTestId('return-row')).toHaveCount(2);
        await expect(page.getByTestId('return-code')).toBeFocused();
        expect(await cameraCounts(page)).toEqual(cameraReleased(1));
    });

    test('Kamera (Wunsch Phil, 04.12.2026): QR-Code mit Nummer und GS1-DataMatrix mit Scan-Code', async ({
        page,
    }) => {
        await fakeCamera(page, {
            kind: 'codes',
            symbols: [await barcode('HRT 16', 'QRCode'), await barcode(GS1_HRT_17, 'DataMatrix')],
        });
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-scan').click();
        const scanner = page.getByTestId('code-scanner');
        const message = scanner.getByTestId('scanner-message');
        await expect(message).toHaveText('HRT 16 (Atemschutzgerät) hinzugefügt.');
        await showCode(page, 1);
        await expect(message).toHaveText('HRT 17 (Atemschutzmaske) hinzugefügt.');
        await scanner.getByRole('button', { name: 'Fertig' }).click();
        await expect(page.getByTestId('return-row')).toHaveCount(2);
        // Der Scan-Code geht mit dem Trennzeichen GS unverändert an den Server.
        expect(checks).toContainEqual({ key: KEY, code: GS1_HRT_17 });
        expect(await cameraCounts(page)).toEqual(cameraReleased(1));
    });

    test('U1: schon zurückgegebene Nummer sagt das mit Uhrzeit, ein Tippfehler etwas anderes', async ({
        page,
    }) => {
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-code').fill('HRT 14');
        await page.getByTestId('return-check').click();
        await expect(page.getByTestId('return-already')).toContainText(
            'HRT 14 wurde bereits zurückgegeben',
        );
        await expect(page.getByTestId('return-already')).toContainText(
            'Sie müssen nichts weiter tun',
        );
        await expect(page.getByTestId('return-problem')).toHaveCount(0);
        await page.getByTestId('return-code').fill('HRT 99');
        await expect(page.getByTestId('return-already')).toHaveCount(0);
        await page.getByTestId('return-check').click();
        await expect(page.getByTestId('return-problem')).toHaveText(UNKNOWN);
        await expect(page.getByTestId('return-already')).toHaveCount(0);
    });

    test('U22: Formular steht vor den Bildern, Knopf „Hinzufügen“, Zustand mit großen Zielen', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 700 });
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        const form = await page.getByTestId('return-code').boundingBox();
        const steps = await page.getByTestId('return-steps').boundingBox();
        expect(form?.y ?? Infinity).toBeLessThan(steps?.y ?? 0);
        // Das Formular samt Knopf liegt ohne Scrollen im Bild.
        const button = page.getByRole('button', { name: 'Hinzufügen' });
        await expect(button).toBeInViewport();
        await page.getByTestId('return-code').fill('HRT 16');
        await button.click();
        await page.getByTestId('return-code').fill('HRT 17');
        await button.click();
        await expect(page.getByTestId('return-row')).toHaveCount(2);
        // U3: jede Zustandsfläche ist mindestens 44 px hoch und breit.
        expect(await smallTargets(page)).toEqual([]);
    });

    test('übersteht ein Neuladen (Schlüssel im Tab gemerkt)', async ({ page }) => {
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await expect(page.getByTestId('return-code')).toBeVisible();
        await page.reload();
        await expect(page.getByTestId('return-code')).toBeVisible();
        await expect(page.getByTestId('return-key-missing')).toHaveCount(0);
    });

    test('Handy-Breite: kein waagerechter Überstand', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 740 });
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        for (const code of ['HRT 16', 'HRT 17']) {
            await page.getByTestId('return-code').fill(code);
            await page.getByTestId('return-check').click();
            await expect(page.getByTestId('return-list')).toContainText(code);
        }
        expect(await horizontalOverflow(page)).toBe(0);
    });
});

test.describe('Aushang an der Sammelstelle (Runde 16)', () => {
    test.use({
        api: {
            'POST api/v1/returns/suggest': { status: 200, body: { suggestions: [] } },
            'POST api/v1/returns/check': (): MockResponse => ({
                status: 200,
                body: {
                    identifier: 'PA07',
                    device_type: 'Atemschutzgerät',
                    location: 'benutzt',
                    conditions: ['used', 'defective'],
                },
            }),
            'POST api/v1/returns': (request: MockRequest): MockResponse => {
                returns.push(request.body);
                return {
                    status: 200,
                    body: {
                        identifier: 'PA07',
                        device_type: 'Atemschutzgerät',
                        location: 'benutzt',
                        status_label: 'benutzt',
                        returned_at: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
                    },
                };
            },
        },
    });

    test('nur „Benutzt“ (vorgewählt) und „Defekt“, kein „In Ordnung“', async ({ page }) => {
        await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
        await page.getByTestId('return-code').fill('PA07');
        await page.getByTestId('return-check').click();
        await expect(page.getByTestId('return-found')).toContainText('„benutzt“');
        await expect(page.getByLabel('In Ordnung')).toHaveCount(0);
        await expect(page.getByLabel('Benutzt')).toBeChecked();
        await expect(page.getByLabel('Defekt')).not.toBeChecked();
        await page.getByTestId('return-name').fill('Herr Maier');
        await page.getByTestId('return-submit').click();
        await expect(page.getByTestId('return-receipt')).toContainText('Benutzt');
        await expect(page.getByTestId('return-done')).toContainText('„benutzt“');
        expect(returns).toEqual([
            { key: KEY, code: 'PA07', name: 'Herr Maier', condition: 'used' },
        ]);
    });
});

test.describe('Ohne oder mit ungültigem Schlüssel', () => {
    test('ohne Schlüssel: Hinweis, kein Formular', async ({ page }) => {
        await page.goto('/firefighting/test/rueckgabe');
        await expect(page.getByTestId('return-key-missing')).toContainText(
            'Dieser Link ist unvollständig.',
        );
        await expect(page.getByTestId('return-code')).toHaveCount(0);
    });

    test.describe('Schlüssel widerrufen', () => {
        test.use({
            allowedConsoleError: HTTP_ERROR_CONSOLE,
            api: {
                'POST api/v1/returns/suggest': () =>
                    invalid(
                        'Dieser Rückgabe-Link gilt nicht (mehr). Bitte den aktuellen Aushang verwenden.',
                    ),
                'POST api/v1/returns/check': () =>
                    invalid(
                        'Dieser Rückgabe-Link gilt nicht (mehr). Bitte den aktuellen Aushang verwenden.',
                    ),
            },
        });

        test('der Server lehnt ab: Formular weg, Meldung bleibt', async ({ page }) => {
            await page.goto(`/firefighting/test/rueckgabe#schluessel=${KEY}`);
            await page.getByTestId('return-code').fill('HRT 16');
            await page.getByTestId('return-check').click();
            await expect(page.getByTestId('return-key-missing')).toContainText(
                'Dieser Rückgabe-Link gilt nicht (mehr).',
            );
            await expect(page.getByTestId('return-code')).toHaveCount(0);
        });
    });
});
