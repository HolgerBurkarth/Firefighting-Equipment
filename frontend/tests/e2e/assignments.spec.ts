import type { Page } from '@playwright/test';
import { expect, meBody, permissionsJson, test, type MockRequest } from './fixtures';
import { ADMIN_OVERVIEW, userJson } from './support/admin';
import {
    deviceDetail,
    deviceJson,
    devicesEndpoint,
    eventsEndpoint,
    fullDevice,
    LOCATIONS,
} from './support/devices';
import { deviceTypeJson, locationServer } from './support/masterData';

/**
 * Zuordnung Ausrüstung → Person (Maskenverwaltung, M4, Wunsch Phil): „Mir zuordnen“ am Handy,
 * „Zugeordnet an“ im Fenster „Bearbeiten“ des Admins und die Übersicht „Zuordnungen“.
 */

const MASK = { id: 1, name: 'Atemschutzmaske', personal: true };
const ANNA = { id: 7, name: 'Anna' };
const BEN = { id: 8, name: 'Ben Kurz' };

/** M4 gehört Anna (dem angemeldeten Konto), M5 frei, M6 gehört Ben, M7 frei aber defekt. */
const M4 = deviceJson(4, { device_type: MASK, assigned_to: ANNA });
const M5 = deviceJson(5, { device_type: MASK });
const M6 = deviceJson(6, { device_type: MASK, assigned_to: BEN });
const M7 = deviceJson(7, { device_type: MASK, status: 'defective', status_label: 'defekt' });

const WEARER = permissionsJson({ search: 'read' }, [
    'book.move',
    'book.status',
    'device.assign_self',
]);

async function openFromSearch(page: Page, term: string): Promise<void> {
    await page.goto('/firefighting/test/suchen');
    await page.getByRole('searchbox', { name: 'Ausrüstung suchen' }).fill(term);
    await page.getByTestId('device-card').first().click();
    await expect(
        page.getByRole('heading', { level: 1, name: `${term} · Atemschutzmaske` }),
    ).toBeVisible();
}

function posts(requests: readonly MockRequest[], path: string): unknown[] {
    return requests
        .filter((request) => request.method === 'POST' && request.path === path)
        .map((request) => request.body);
}

test.describe('Mir zuordnen (Geräteträger)', () => {
    test.use({
        api: {
            'GET api/v1/auth/me': { status: 200, body: meBody('user', 'Anna', WEARER) },
            'GET api/v1/devices': devicesEndpoint([M4, M5, M6, M7]),
            ...deviceDetail(M4),
            ...deviceDetail(M5),
            ...deviceDetail(M6),
            ...deviceDetail(M7),
            ...LOCATIONS,
            'POST api/v1/devices/5/assign-self': {
                status: 200,
                body: {
                    device: fullDevice({ ...M5, assigned_to: ANNA, version: 2 }),
                    previous: fullDevice({
                        ...M4,
                        assigned_to: null,
                        status: 'used',
                        status_label: 'benutzt',
                        version: 2,
                    }),
                },
            },
        },
    });

    test('ersetzt die bisherige Maske nach Rückfrage', async ({ page, apiRequests }) => {
        await openFromSearch(page, 'M5');
        await expect(page.getByTestId('assignment')).toContainText('Niemandem zugeordnet.');
        await page.getByTestId('assign-self').click();
        const dialog = page.getByTestId('confirm-dialog');
        await expect(dialog).toContainText('M5 Ihnen zuordnen?');
        await expect(dialog).toContainText(
            'M5 ersetzt Ihre bisherige Atemschutzmaske M4; M4 wird dabei als benutzt gemeldet.',
        );
        await expect(dialog.getByRole('button', { name: 'Abbrechen' })).toBeFocused();
        await dialog.getByRole('button', { name: 'Mir zuordnen' }).click();

        await expect(page).toHaveURL(/\/firefighting\/test\/suchen$/);
        await expect(page.getByTestId('booking-notice')).toContainText(
            'M5 ist jetzt Ihnen zugeordnet · M4 als benutzt gemeldet',
        );
        expect(posts(apiRequests, 'api/v1/devices/5/assign-self')).toEqual([{ version: 1 }]);
    });

    test('eigene, fremde und defekte Maske: kein Knopf', async ({ page }) => {
        await openFromSearch(page, 'M4');
        await expect(page.getByTestId('assigned-to-me')).toHaveText('Ihnen zugeordnet.');
        await expect(page.getByTestId('assign-self')).toHaveCount(0);

        await openFromSearch(page, 'M6');
        await expect(page.getByTestId('assigned-other')).toContainText('Zugeordnet an Ben Kurz.');
        await expect(page.getByTestId('assign-self')).toHaveCount(0);

        await openFromSearch(page, 'M7');
        await expect(page.getByTestId('assignment')).toContainText(
            'Zuordnen lässt sich nur einsatzbereite Ausrüstung.',
        );
        await expect(page.getByTestId('assign-self')).toHaveCount(0);
    });
});

test.describe('Admin', () => {
    let device = fullDevice(M5);

    test.beforeEach(() => {
        device = fullDevice(M5);
    });

    const TYPES = [
        deviceTypeJson(
            1,
            'Atemschutzmaske',
            4,
            true,
            false,
            [
                { id: 4, name: 'Maskenbrille', requiresRelease: true },
                { id: 5, name: 'Standard' },
            ],
            true,
        ),
        deviceTypeJson(2, 'Funkgerät', 1),
    ];

    test.use({
        api: {
            'GET api/v1/auth/me': { status: 200, body: meBody('admin', 'Thomas Keller') },
            ...ADMIN_OVERVIEW,
            ...locationServer([{ id: 10, name: 'HLF 20', children: [{ id: 11, name: 'G1' }] }]).api,
            'GET api/v1/device-types': { status: 200, body: { device_types: TYPES } },
            'GET api/v1/devices/5': () => ({ status: 200, body: { device } }),
            'GET api/v1/devices/5/events': eventsEndpoint([]),
            'GET api/v1/devices/4': { status: 200, body: { device: fullDevice(M4) } },
            'GET api/v1/devices/4/events': eventsEndpoint([]),
            'GET api/v1/users': {
                status: 200,
                body: {
                    users: [
                        userJson(7, { label: 'Anna', status: 'active', status_label: 'aktiv' }),
                        userJson(8, { label: 'Ben Kurz', status: 'active', status_label: 'aktiv' }),
                        userJson(9, { label: 'Gesperrt', status: 'active', locked: true }),
                    ],
                },
            },
            'POST api/v1/devices/5/fields': (request) => {
                const sent = request.body as Record<string, unknown>;
                device = fullDevice({
                    ...M5,
                    assigned_to: sent['assigned_to_id'] === 8 ? BEN : null,
                    version: 2,
                });
                return { status: 200, body: { device } };
            },
            'GET api/v1/assignments': (request) => {
                const params = new URL(request.url).searchParams;
                const list = params.get('spec_id') === '4' ? [] : [M6, M4];
                return {
                    status: 200,
                    body: {
                        devices: list.map((entry) => fullDevice(entry)),
                        device_types: [TYPES[0]],
                    },
                };
            },
        },
    });

    test('„Zugeordnet an“ im Fenster „Bearbeiten“', async ({ page, apiRequests }) => {
        await page.goto('/firefighting/test/geraete/5/details');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('M5');
        await expect(page.getByTestId('master-data')).toContainText('Zugeordnet an');
        await page.getByRole('button', { name: 'Bearbeiten' }).click();
        const dialog = page.getByTestId('form-dialog');
        await dialog.getByRole('combobox', { name: 'Zugeordnet an' }).click();
        await expect(page.getByRole('option')).toHaveText([/^niemand/, 'Anna', 'Ben Kurz']);
        await page.getByRole('option', { name: 'Ben Kurz', exact: true }).click();
        await dialog.getByRole('button', { name: 'Speichern' }).click();
        await expect(page.getByTestId('success-notice')).toBeVisible();
        expect(posts(apiRequests, 'api/v1/devices/5/fields')).toEqual([
            { version: 1, assigned_to_id: 8 },
        ]);
        await expect(page.getByTestId('master-data')).toContainText('Ben Kurz');
    });

    test('Übersicht „Zuordnungen“: je Person, Filter in der Adresse', async ({
        page,
        apiRequests,
    }) => {
        await page.goto('/firefighting/test/zuordnungen');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Zuordnungen');
        await expect(page.getByTestId('assignment-count')).toHaveText(
            '2 zugeordnete Ausrüstungen · 2 Personen',
        );
        await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Anna', 'Ben Kurz']);
        await expect(page.getByTestId('assignment-group-7')).toContainText('M4');

        await page.getByTestId('assignment-search').fill('ben');
        await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Ben Kurz']);
        await page.getByTestId('assignment-search').fill('');

        await page.getByRole('combobox', { name: 'Ausrüstungstyp' }).click();
        await page.getByRole('option', { name: 'Atemschutzmaske', exact: true }).click();
        await expect(page).toHaveURL(/zuordnungen\?typ=1$/);
        await page.getByRole('combobox', { name: 'Spezifikation' }).click();
        await page.getByRole('option', { name: 'Maskenbrille', exact: true }).click();
        await expect(page).toHaveURL(/zuordnungen\?typ=1&spezifikation=4$/);
        await expect(page.getByTestId('assignment-count')).toHaveText('0 zugeordnete Ausrüstungen');
        expect(
            apiRequests
                .filter((request) => request.path === 'api/v1/assignments')
                .map((request) => new URL(request.url).search),
        ).toEqual(['', '?device_type_id=1', '?device_type_id=1&spec_id=4']);

        await page.getByTestId('assignment-group-7').waitFor({ state: 'detached' });
        await page.getByRole('combobox', { name: 'Ausrüstungstyp' }).click();
        await page.getByRole('option', { name: 'Alle Ausrüstungstypen' }).click();
        await page.getByTestId('assignment-group-7').getByRole('link').click();
        await expect(page).toHaveURL(/geraete\/4\/details$/);
    });
});
