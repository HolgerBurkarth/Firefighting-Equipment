import {
    createRouter,
    createWebHistory,
    type RouteLocationNormalized,
    type RouteLocationRaw,
    type Router,
    type RouterHistory,
    type RouteRecordRaw,
} from 'vue-router';
import { setUnauthorizedHandler } from '../api/client';
import type { AuthState, UserRole } from '../api/auth';
import type { Permissions } from '../api/permissions';
import { canOpen, landingRoute } from '../auth/redirect';
import {
    ensureSession,
    onPermissionsChanged,
    onStoredSessionRejected,
    resetSession,
    setLoginNotice,
} from '../auth/session';
import type { AppBase } from '../runtime/appBase';
import { hasUnsavedInput } from '../runtime/unsavedInput';
import { PAGE_RIGHTS } from './pageRights';

declare module 'vue-router' {
    interface RouteMeta {
        /** Ohne Anmeldung erreichbar (kein auth/me). */
        public?: boolean;
        /** Weiche „/“: leitet je nach Sitzung weiter. */
        landing?: boolean;
        /** Rollen, die die Seite öffnen dürfen (nicht öffentliche Seiten). */
        roles?: readonly UserRole[];
        /**
         * Unter einer Stadt zusätzlich die nötigen Rechte der Rolle (src/router/pageRights.ts);
         * ohne Angabe genügt die Rolle (z. B. Profil, Seiten des Super-Admins).
         */
        rights?: (permissions: Permissions) => boolean;
        /**
         * Darstellung (App.vue): ohne Angabe Kopfleiste und Inhalt; `user` Handy-Seiten mit Leiste
         * unten (Suchen, Prüffristen, Profil); `focus` bildschirmfüllend ohne Kopfleiste der App
         * und ohne Leiste, die Seite zeigt ihre eigene Kopfzeile mit Zurück-Knopf; `admin` Seiten
         * der Admin-Konsole bzw. des Super-Admins mit Menü (src/components/AdminMenu.vue).
         */
        layout?: PageLayout;
    }
}

export type PageLayout = 'user' | 'focus' | 'admin';

/**
 * Konten einer Stadt (Kontoart `user` und `admin`); was sie sehen, entscheiden die Rechte der Rolle
 * (`rights`, Plan Phase 1, Schritt 1.7b).
 */
const TENANT_ROLES: readonly UserRole[] = ['user', 'admin'];

/** Pfade relativ zum Basispfad; deutsche Adressen wie die Mail-Links (AppUrls in PHP). */
export function createRoutes(base: AppBase): RouteRecordRaw[] {
    const routes: RouteRecordRaw[] = [
        {
            path: '/',
            name: 'home',
            component: () => import('../pages/HomePage.vue'),
            meta: { landing: true },
        },
        {
            path: '/anmelden',
            name: 'login',
            component: () => import('../pages/LoginPage.vue'),
            meta: { public: true },
        },
        {
            path: '/passwort-vergessen',
            name: 'password-forgot',
            component: () => import('../pages/PasswordForgotPage.vue'),
            meta: { public: true },
        },
        {
            // Name wie AppUrls::PASSWORD_RESET_PAGE (Link in der Mail).
            path: '/passwort-zuruecksetzen',
            name: 'password-reset',
            component: () => import('../pages/PasswordResetPage.vue'),
            meta: { public: true },
        },
        {
            path: '/dashboard',
            name: 'dashboard',
            // Unter einer Stadt die Startseite der Admin-Konsole, unter service die des Super-Admins.
            component: base.isService
                ? () => import('../pages/ServiceDashboardPage.vue')
                : () => import('../pages/AdminDashboardPage.vue'),
            meta: base.isService
                ? { roles: ['superadmin'], layout: 'admin' }
                : { roles: TENANT_ROLES, rights: PAGE_RIGHTS.dashboard, layout: 'admin' },
        },
    ];
    if (base.isService) {
        // Bereich des Super-Admins (KONZEPT.md, "Super-Admin – Entscheidungen"); unter einer Stadt
        // gibt es diese Seiten nicht.
        routes.push({
            path: '/staedte',
            name: 'tenants',
            component: () => import('../pages/TenantsPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
        routes.push({
            // Stadtdetail (Entscheidung 44); ID wie die Platzhalter im Backend.
            path: '/staedte/:id([1-9]\\d{0,17})',
            name: 'tenant',
            component: () => import('../pages/TenantDetailPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
        routes.push({
            // Neue Rolle einer Stadt (Plan Phase 1, Schritt 1.5); exakter Pfad vor :role.
            path: '/staedte/:id([1-9]\\d{0,17})/rollen/neu',
            name: 'role-new',
            component: () => import('../pages/RoleEditPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
        routes.push({
            // Rolle bearbeiten bzw. ansehen (Admin); IDs wie die Platzhalter im Backend.
            path: '/staedte/:id([1-9]\\d{0,17})/rollen/:role([1-9]\\d{0,17})',
            name: 'role',
            component: () => import('../pages/RoleEditPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
        routes.push({
            path: '/super-admins',
            name: 'super-admins',
            component: () => import('../pages/SuperAdminsPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
        routes.push({
            path: '/einstellungen',
            name: 'settings',
            component: () => import('../pages/ServiceSettingsPage.vue'),
            meta: { roles: ['superadmin'], layout: 'admin' },
        });
    }
    if (!base.isService) {
        routes.push({
            // Link im QR-Code des Einladungscodes: registrieren#code=XXXX-XXXX-XXXX.
            path: '/registrieren',
            name: 'register',
            component: () => import('../pages/RegisterPage.vue'),
            meta: { public: true },
        });
        routes.push({
            // Rückgabe ohne Anmeldung (Phase 2, P2.6): Link im QR-Code des Aushangs, rueckgabe#schluessel=….
            path: '/rueckgabe',
            name: 'return',
            component: () => import('../pages/ReturnPage.vue'),
            meta: { public: true },
        });
        routes.push({
            // Name wie AppUrls::VERIFY_EMAIL_PAGE (Link in der Mail).
            path: '/email-bestaetigen',
            name: 'email-verify',
            component: () => import('../pages/EmailVerifyPage.vue'),
            meta: { public: true },
        });
        routes.push({
            // Name wie AppUrls::ACCEPT_INVITATION_PAGE (Link in der Einladungsmail neuer Admins).
            path: '/einladung-annehmen',
            name: 'invitation-accept',
            component: () => import('../pages/InvitationAcceptPage.vue'),
            meta: { public: true },
        });
        routes.push({
            // Name wie OAuthUrls::AUTHORIZE_PAGE (authorization_endpoint des Claude-Zugangs); immer
            // vom Server, nie aus dem Rückfall des Service Workers (navigateFallback.ts).
            path: '/claude-verbinden',
            name: 'claude-connect',
            component: () => import('../pages/ClaudeConnectPage.vue'),
            meta: { public: true },
        });
        routes.push({
            path: '/suchen',
            name: 'search',
            component: () => import('../pages/SearchPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.search, layout: 'user' },
        });
        routes.push({
            // Eigene persönlich zugeordnete Ausrüstung (T31, Geräteträger am Handy).
            path: '/meine-ausruestung',
            name: 'my-equipment',
            component: () => import('../pages/MyEquipmentPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS['my-equipment'], layout: 'user' },
        });
        routes.push({
            path: '/prueffristen',
            name: 'inspections',
            component: () => import('../pages/InspectionsPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.inspections, layout: 'user' },
        });
        routes.push({
            path: '/profil',
            name: 'profile',
            component: () => import('../pages/ProfilePage.vue'),
            meta: { roles: TENANT_ROLES, layout: 'user' },
        });
        routes.push({
            // Filter in der Adresse (src/data/deviceList.ts), z. B. geraete?status=defective.
            path: '/geraete',
            name: 'devices',
            component: () => import('../pages/DevicesPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.devices, layout: 'admin' },
        });
        routes.push({
            // Neues Gerät mit „Speichern und nächstes“ (KONZEPT.md, Entscheidung 32).
            path: '/geraete/neu',
            name: 'device-new',
            component: () => import('../pages/DeviceNewPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS['device-new'], layout: 'admin' },
        });
        routes.push({
            // CSV-Import mit Vorlage und Vorschau (KONZEPT.md, Entscheidung 32).
            path: '/geraete/import',
            name: 'device-import',
            component: () => import('../pages/DeviceImportPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS['device-import'], layout: 'admin' },
        });
        routes.push({
            // Wem persönliche Ausrüstung zugeordnet ist (Maskenverwaltung, M4).
            path: '/zuordnungen',
            name: 'assignments',
            component: () => import('../pages/AssignmentsPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.assignments, layout: 'admin' },
        });
        routes.push({
            path: '/standorte',
            name: 'locations',
            component: () => import('../pages/LocationsPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.locations, layout: 'admin' },
        });
        routes.push({
            path: '/geraetetypen',
            name: 'device-types',
            component: () => import('../pages/DeviceTypesPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS['device-types'], layout: 'admin' },
        });
        routes.push({
            // Sammelstelle und Werkstatt (Phase 2, P2.4).
            path: '/wartung',
            name: 'maintenance',
            component: () => import('../pages/MaintenancePage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.maintenance, layout: 'admin' },
        });
        routes.push({
            // Verleih und Rückgaben (Phase 2, P2.5).
            path: '/verleih',
            name: 'loans',
            component: () => import('../pages/LoansPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.loans, layout: 'admin' },
        });
        routes.push({
            // Nur positive Ganzzahlen ohne führende Null (wie die Platzhalter im Backend).
            path: '/geraete/:id([1-9]\\d{0,17})',
            name: 'device',
            component: () => import('../pages/DevicePage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.device, layout: 'focus' },
        });
        routes.push({
            // Gerätedetail für Admins (KONZEPT.md, "Admin-Konsole – Entscheidungen", 33).
            path: '/geraete/:id([1-9]\\d{0,17})/details',
            name: 'device-details',
            component: () => import('../pages/DeviceDetailPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS['device-details'], layout: 'admin' },
        });
        routes.push({
            // Benutzerverwaltung (Ziel der Mail „Neue Registrierung“, AppUrls::users).
            path: '/benutzer',
            name: 'users',
            component: () => import('../pages/UsersPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.users, layout: 'admin' },
        });
        routes.push({
            // Protokoll: Hinweise zu Offline-Buchungen und Export des Verlaufs (KONZEPT.md,
            // "Hinweise für Admins"); Reiter und Filter in der Adresse.
            path: '/protokoll',
            name: 'notices',
            component: () => import('../pages/NoticesPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.notices, layout: 'admin' },
        });
        routes.push({
            // Einstellungen: Anzeigemodus, Erscheinungsbild der Stadt, Benachrichtigung „Log“,
            // Passwort und angemeldete Geräte (KONZEPT.md, "Bereiche des Admins").
            path: '/einstellungen',
            name: 'settings',
            component: () => import('../pages/SettingsPage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.settings, layout: 'admin' },
        });
        routes.push({
            // Ein Hinweis (Ziel der Hinweis-Mails, AppUrls::notice).
            path: '/protokoll/:id([1-9]\\d{0,17})',
            name: 'notice',
            component: () => import('../pages/NoticePage.vue'),
            meta: { roles: TENANT_ROLES, rights: PAGE_RIGHTS.notice, layout: 'admin' },
        });
    }
    routes.push({
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('../pages/NotFoundPage.vue'),
        meta: { public: true },
    });
    return routes;
}

/**
 * Entscheidung des Wächters bei bekannter Sitzung: true = Seite öffnen, sonst Umleitung. Ohne
 * Sitzung zur Anmeldung (mit Rückkehradresse), ohne passende Rolle bzw. Rechte still zur Startseite
 * der Rolle.
 */
export function guardDecision(
    router: Router,
    to: RouteLocationNormalized,
    state: AuthState | null,
): true | RouteLocationRaw {
    if (to.meta.landing === true) {
        return state === null ? { name: 'login' } : landingRoute(router, state);
    }
    if (state === null) {
        return { name: 'login', query: { weiter: to.fullPath } };
    }
    return canOpen(to.meta, state) ? true : landingRoute(router, state);
}

/**
 * Lädt die Programmteile der Seite unter `location` (relativ zum Basispfad) sofort, ohne auf die
 * Wächter zu warten (Plan Phase 1, Schritt 1.7d „Parallel laden“): Vue Router lädt eine Seite sonst
 * erst nach ihnen, also nach auth/me. Der Router nimmt später dieselben Module aus dem Cache des
 * Browsers. Fehler (z. B. ein fehlender Teil nach einem Deploy) behandelt erst der Router.
 */
export function preloadPage(router: Router, location: string): void {
    for (const record of router.resolve(location).matched) {
        for (const component of Object.values(record.components ?? {})) {
            if (typeof component === 'function') {
                void (component as () => Promise<unknown>)().catch(() => undefined);
            }
        }
    }
}

export function createAppRouter(base: AppBase, history?: RouterHistory): Router {
    const router = createRouter({
        history: history ?? createWebHistory(base.path),
        routes: createRoutes(base),
    });

    router.beforeEach(async (to) => {
        if (to.meta.public === true) {
            return true;
        }
        return guardDecision(router, to, await ensureSession());
    });

    // 401 einer geschützten Anfrage: Sitzung abgelaufen → Anmeldung, danach zurück.
    const toLogin = (): void => {
        const from = router.currentRoute.value;
        resetSession();
        if (from.meta.public === true) {
            return;
        }
        setLoginNotice('session_expired');
        void router.push({ name: 'login', query: { weiter: from.fullPath } });
    };
    setUnauthorizedHandler(toLogin);
    // Offline mit der gespeicherten Sitzung gearbeitet, dann lehnt der Server sie ab: ebenso.
    onStoredSessionRejected(toLogin);

    // Neue Rechte während der Sitzung (Plan Phase 1, Schritt 1.7c): Darf die Rolle die Seite nicht
    // mehr öffnen, still zur Startseite, nur ohne ungespeicherte Eingaben (die bleiben stehen; ein
    // Speichern lehnt der Server dann mit 403 ab).
    onPermissionsChanged((state) => {
        const here = router.currentRoute.value;
        if (here.meta.public === true || here.matched.length === 0 || hasUnsavedInput.value) {
            return;
        }
        const decision = guardDecision(router, here, state);
        if (decision !== true) {
            void router.replace(decision);
        }
    });

    return router;
}
