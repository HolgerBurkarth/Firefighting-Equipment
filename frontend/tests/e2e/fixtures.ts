import { readFileSync } from 'node:fs';
import { test as base, expect, type Page, type Route } from '@playwright/test';
import { isAbortedFontDownload } from './support/consoleErrors';
import { startPhpServer, workerPorts, type PhpServer } from './support/phpServer';

/** Antwort von GET api/v1/tenant wie im Backend (TenantHandler). */
export interface TenantResponse {
    readonly status: number;
    readonly body: Record<string, unknown>;
}

export const TEST_TENANT: TenantResponse = {
    status: 200,
    body: {
        slug: 'test',
        name: 'Feuerwehr Test',
        accent_color: '#b71c1c',
        accent_color_is_default: true,
        logo_url: null,
        logo_urls: null,
    },
};

/** Antwort einer simulierten API-Route; `abort` simuliert einen Netzwerkfehler. */
export type MockResponse =
    | {
          readonly status: number;
          readonly body?: unknown;
          readonly headers?: Readonly<Record<string, string>>;
          /** Antwort ohne JSON (z. B. ein CSV-Download): `text` unverändert mit `contentType`. */
          readonly text?: string;
          readonly contentType?: string;
      }
    | 'abort';

/** Anfrage an eine simulierte Route (Bereich, JSON-Body, vollständige Adresse). */
export interface MockRequest {
    readonly area: string;
    readonly method: string;
    readonly path: string;
    readonly url: string;
    readonly body: unknown;
}

/**
 * Simulierte API-Routen, Schlüssel "METHODE pfad" relativ zum Bereich, z. B.
 * "POST api/v1/auth/login". Eine Funktion kann je Anfrage anders antworten.
 */
export type ApiMocks = Readonly<
    Record<string, MockResponse | ((request: MockRequest) => MockResponse)>
>;

/** Antwort von auth/me bzw. auth/login wie AuthJson::me in PHP. */
/** Vertragsnummer der App (gemeinsame Datei mit PHP, CLAUDE.md "Versionierung der API"). */
const CLIENT_API = String(
    (
        JSON.parse(
            readFileSync(new URL('../../../resources/client-api.json', import.meta.url), 'utf8'),
        ) as { client_api: number }
    ).client_api,
);

/** Rechte-Katalog wie GET permission-catalog (gemeinsame Datei mit PHP). */
const CATALOG = JSON.parse(
    readFileSync(
        new URL('../../../tests/Fixtures/permission-catalog.json', import.meta.url),
        'utf8',
    ),
) as {
    areas: { key: string; levels: string[] }[];
    action_groups: { actions: { key: string }[] }[];
};

/** `permissions` wie AuthJson::permissions (Bereich → Stufe, Aktionen, Datenfilter). */
export function permissionsJson(
    areas: Readonly<Record<string, 'read' | 'write'>>,
    actions: readonly string[] = [],
    filtered = false,
    restrictions: readonly string[] = [],
): Record<string, unknown> {
    return { areas, actions, restrictions, filtered, version: `v-${JSON.stringify(areas)}` };
}

/** Rechte der Standard-Rollen, wie der Server sie in auth/me sendet (Admin: alles). */
export const ADMIN_RIGHTS = permissionsJson(
    Object.fromEntries(
        // Wartung und Verleih gibt es nur in Städten mit den Aufgaben (Phase 2, P2.4/P2.5).
        CATALOG.areas
            .filter((area) => area.key !== 'maintenance' && area.key !== 'loans')
            .map((area) => [area.key, area.levels.includes('write') ? 'write' : 'read']),
    ),
    CATALOG.action_groups.flatMap((group) => group.actions.map((action) => action.key)),
);
export const USER_RIGHTS = permissionsJson({ search: 'read', due: 'read' }, [
    'book.move',
    'book.status',
]);

/**
 * Antwort von auth/me bzw. auth/login wie AuthJson::me; `permissions` ohne Angabe die der
 * Standard-Rolle der Kontoart (unter `service` null), wie der Server sie sendet.
 */
export function meBody(
    role: 'user' | 'admin' | 'superadmin',
    displayName = 'Anna',
    permissions?: Record<string, unknown>,
): Record<string, unknown> {
    return {
        user: {
            id: 7,
            email: 'anna@example.org',
            name: 'Anna Beispiel',
            display_name: displayName,
            role,
            role_id: role === 'superadmin' ? null : role === 'admin' ? 1 : 2,
            role_name: role === 'superadmin' ? null : role === 'admin' ? 'Admin' : 'Benutzer',
            protected: false,
            notifications: { device_log: false },
        },
        tenant: role === 'superadmin' ? null : { slug: 'test', name: 'Feuerwehr Test' },
        session: { id: 3, device_label: 'Chrome auf Windows', current: true },
        permissions:
            permissions ??
            (role === 'superadmin' ? null : role === 'admin' ? ADMIN_RIGHTS : USER_RIGHTS),
    };
}

export const NOT_AUTHENTICATED: MockResponse = {
    status: 401,
    body: { error: 'not_authenticated', message: 'Bitte melden Sie sich an.' },
};

export const DATABASE_UNAVAILABLE: MockResponse = {
    status: 503,
    body: { error: 'database_unavailable', message: 'Die Datenbank ist nicht erreichbar.' },
};

/** Meldung der Browser zu 4xx/5xx-Antworten (Chromium, WebKit; Firefox meldet sie nicht). */
export const HTTP_ERROR_CONSOLE = /status of [45]\d\d|Failed to load resource/;

/** Meldung der Browser zu abgebrochenen Anfragen (route.abort) und zu 4xx/5xx-Antworten. */
export const NETWORK_ERROR_CONSOLE =
    /status of [45]\d\d|Failed to load resource|ERR_INTERNET_DISCONNECTED|NetworkError|network connection/i;

/** Antwort von GET api/v1/client-config wie im Backend (ClientConfigHandler), Standardgrenzen. */
export const DEFAULT_CLIENT_CONFIG = {
    server_time: '2026-10-31T12:00:00Z',
    offline: { max_age_days: 7, queue_max_age_days: 7 },
    max_clock_skew_seconds: 300,
};

/** 1 × 1 px, transparent (für die Symbole aus api/v1/app-icon/…). */
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
    'base64',
);

interface Options {
    /** Antwort für GET api/v1/tenant. */
    tenant: TenantResponse;
    /**
     * Erwarteter Konsolenfehler (z. B. die Meldung des Browsers zu einer 404-Antwort). Gilt nie
     * für CSP-Verletzungen oder unbehandelte Fehler im Skript.
     */
    allowedConsoleError: RegExp | null;
    /** Weitere simulierte API-Routen (jede andere Anfrage lässt den Test scheitern). */
    api: ApiMocks;
}

interface Fixtures {
    /** Aufgerufene API-Pfade relativ zum Bereich, z. B. "api/v1/tenant". */
    apiCalls: string[];
    /** Alle Anfragen an simulierte Routen aus `api`, mit Body. */
    apiRequests: MockRequest[];
    guard: undefined;
}

/**
 * Eigene Server je Playwright-Worker (Ports aus `parallelIndex`, tests/e2e/support/phpServer.ts):
 * `php -S` beantwortet Anfragen nacheinander; ein gemeinsamer Server bremste mehrere Worker aus und
 * wies unter Last Verbindungen ab.
 */
interface WorkerFixtures {
    /** public/index.php wie auf dem Server; `baseURL` aller Tests. */
    appServer: PhpServer;
    /** Update-Testserver (tests/e2e/support/update-server.php), nur für appUpdate.spec.ts. */
    updateServer: PhpServer;
}

const SERVER_START_TIMEOUT_MS = 90_000;

function requestBody(route: Route): unknown {
    const text = route.request().postData();
    if (text === null) {
        return undefined;
    }
    try {
        return JSON.parse(text) as unknown;
    } catch {
        return text;
    }
}

async function fulfillMock(route: Route, response: MockResponse): Promise<void> {
    if (response === 'abort') {
        await route.abort('internetdisconnected');
        return;
    }
    const json = response.body === undefined ? '' : JSON.stringify(response.body);
    await route.fulfill({
        status: response.status,
        headers: { 'Cache-Control': 'no-store', ...response.headers },
        contentType: response.contentType ?? 'application/json; charset=utf-8',
        body: response.text ?? json,
    });
}

async function fulfillApi(
    route: Route,
    tenant: TenantResponse,
    api: ApiMocks,
    apiRequests: MockRequest[],
    problems: string[],
): Promise<string> {
    // Wie die Routen in PHP (Routes::service/tenant): Unter service gibt es nur das Standard-Symbol,
    // nicht Stadt, Logo oder Manifest.
    const url = route.request().url();
    const match = /^\/firefighting\/([a-z0-9-]+)\/(.*)$/.exec(new URL(url).pathname);
    const area = match?.[1] ?? '';
    const isService = area === 'service';
    const path = match?.[2] ?? '';
    const method = route.request().method();
    const mock = api[`${method} ${path}`];
    // Jeder Aufruf der App (über apiRequest) trägt die Vertragsnummer; Bilder und das Manifest
    // lädt der Browser selbst, ohne den Header.
    const byApp = path.startsWith('api/') && !/^api\/v1\/(app-icon|tenant\/logo)\//.test(path);
    if (byApp && route.request().headers()['x-client-api'] !== CLIENT_API) {
        problems.push(`Ohne X-Client-Api: ${CLIENT_API}: ${method} ${path}`);
    }
    if (mock !== undefined) {
        const request = { area, method, path, url, body: requestBody(route) };
        apiRequests.push(request);
        await fulfillMock(route, typeof mock === 'function' ? mock(request) : mock);
    } else if (path === 'api/v1/tenant' && !isService) {
        await route.fulfill({ status: tenant.status, json: tenant.body });
    } else if (method === 'GET' && path === 'api/v1/client-config' && !isService) {
        // Jede vollständige Synchronisierung liest die Grenzen und die Standorte (KONZEPT.md,
        // "Offline-Modus – Entscheidungen", 49 und 54); ohne eigene Angabe die Standardwerte bzw.
        // keine Standorte. Tests, die sie prüfen, simulieren sie selbst (Option `api`).
        await route.fulfill({ status: 200, json: DEFAULT_CLIENT_CONFIG });
    } else if (method === 'GET' && path === 'api/v1/locations' && !isService) {
        await route.fulfill({ status: 200, json: { locations: [] } });
    } else if (method === 'GET' && path === 'api/v1/stock' && !isService) {
        // „Standorte“ zeigt den Sollbestand (Phase 2, P2.7); ohne eigene Angabe keinen.
        await route.fulfill({
            status: 200,
            json: { locations: [], summary: { locations: 0, out_of_service: 0 } },
        });
    } else if (method === 'GET' && path === 'api/v1/assignments' && !isService) {
        // Das Dashboard liest die Zuordnungen (T31, Kachel „Persönliche Ausrüstung“); ohne eigene
        // Angabe keine persönlich zuordenbaren Typen, also keine Kachel.
        await route.fulfill({
            status: 200,
            json: { devices: [], device_types: [], places: [], wearers_without: [] },
        });
    } else if (method === 'GET' && path === 'api/v1/location-tasks' && !isService) {
        // „Standorte“ des Admins liest die freigeschalteten Aufgaben; ohne eigene Angabe keine.
        await route.fulfill({
            status: 200,
            json: {
                tasks: ['store', 'collection', 'workshop', 'returns', 'borrower'].map((task) => ({
                    task,
                    label: task,
                    default_label: task,
                    enabled: false,
                    locations: 0,
                })),
            },
        });
    } else if (method === 'GET' && path === 'api/v1/auth/claude-connections' && !isService) {
        // „Angemeldete Geräte“ (Profil, Einstellungen) liest neben den Sitzungen die eigenen
        // Claude-Verbindungen; ohne eigene Angabe keine (claudeConnect.spec.ts prüft sie).
        await route.fulfill({ status: 200, json: { connections: [] } });
    } else if (/^api\/v1\/app-icon\/(512|192|180)$/.test(path)) {
        await route.fulfill({ status: 200, contentType: 'image/png', body: PNG });
    } else if (/^api\/v1\/tenant\/logo\/(512|192|180)$/.test(path) && !isService) {
        await route.fulfill({ status: 200, contentType: 'image/png', body: PNG });
    } else if (path === 'manifest.webmanifest' && !isService) {
        await route.fulfill({
            status: 200,
            contentType: 'application/manifest+json; charset=utf-8',
            json: {
                name: 'Feuerwehr Test – Ausrüstungsverwaltung',
                start_url: '.',
                display: 'standalone',
            },
        });
    } else {
        problems.push(`Unerwartete Anfrage: ${method} ${path}`);
        await route.fulfill({ status: 404, json: { error: 'not_found', message: 'Test.' } });
    }
    return path;
}

/**
 * Sammelt Konsolenfehler, Skriptfehler und CSP-Verletzungen. Ausgenommen sind nur `allowed` und für
 * alle Tests abgebrochene Schrift-Downloads in Firefox (isAbortedFontDownload: nur Dateien aus
 * assets/ des eigenen Testservers `origin`).
 */
async function watchProblems(
    page: Page,
    problems: string[],
    allowed: RegExp | null,
    browserName: string,
    origin: string,
): Promise<void> {
    page.on('console', (message) => {
        const text = message.text();
        if (
            message.type() === 'error' &&
            allowed?.test(text) !== true &&
            !isAbortedFontDownload(text, browserName, origin)
        ) {
            problems.push(`Konsolenfehler: ${text}`);
        }
    });
    page.on('pageerror', (error) => {
        problems.push(`Skriptfehler: ${error.message}`);
    });
    await page.exposeFunction('__ffReportCsp', (violation: string) => {
        problems.push(`CSP-Verletzung: ${violation}`);
    });
    await page.addInitScript(() => {
        document.addEventListener('securitypolicyviolation', (event) => {
            const report = (window as unknown as { __ffReportCsp: (v: string) => void })
                .__ffReportCsp;
            report(`${event.effectiveDirective} ${event.blockedURI}`);
        });
    });
}

export const test = base.extend<Options & Fixtures, WorkerFixtures>({
    appServer: [
        async ({}, use, workerInfo) => {
            const server = await startPhpServer(
                workerPorts(workerInfo.parallelIndex).app,
                'public/index.php',
            );
            await use(server);
            await server.stop();
        },
        { scope: 'worker', timeout: SERVER_START_TIMEOUT_MS },
    ],
    updateServer: [
        async ({}, use, workerInfo) => {
            const server = await startPhpServer(
                workerPorts(workerInfo.parallelIndex).update,
                'frontend/tests/e2e/support/update-server.php',
            );
            await use(server);
            await server.stop();
        },
        { scope: 'worker', timeout: SERVER_START_TIMEOUT_MS },
    ],
    baseURL: async ({ appServer }, use) => {
        await use(appServer.origin);
    },
    tenant: [TEST_TENANT, { option: true }],
    allowedConsoleError: [null, { option: true }],
    api: [{}, { option: true }],
    apiCalls: async ({}, use) => {
        await use([]);
    },
    apiRequests: async ({}, use) => {
        await use([]);
    },
    guard: [
        async (
            { page, browserName, baseURL, tenant, allowedConsoleError, api, apiCalls, apiRequests },
            use,
        ) => {
            const problems: string[] = [];
            // baseURL ist der Origin des Testservers (appServer bzw. updateServer).
            await watchProblems(page, problems, allowedConsoleError, browserName, baseURL ?? '');
            await page.route(
                /\/firefighting\/[a-z0-9-]+\/(api\/|manifest\.webmanifest)/,
                async (route) => {
                    apiCalls.push(await fulfillApi(route, tenant, api, apiRequests, problems));
                },
            );
            await use(undefined);
            expect(problems, 'Konsolenfehler, CSP-Verletzungen oder unerwartete Anfragen').toEqual(
                [],
            );
        },
        { auto: true },
    ],
});

export { expect };
