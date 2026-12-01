<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\Loans\LoanLendHandler;
use FirefightingEquipment\Api\V1\Loans\LoanListHandler;
use FirefightingEquipment\Device\Loan\LoanRepository;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Verleih (Phase 2, P2.5): POST loans und GET loans. Rechte der Routen: TenantRoutePermissionsTest.
 */
#[CoversClass(LoanLendHandler::class)]
#[CoversClass(LoanListHandler::class)]
#[CoversClass(LoanRepository::class)]
final class LoanTest extends DeviceApiTestCase
{
    use FilteredRoles;

    private int $nachbar;
    private int $schule;
    private int $returnPoint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nachbar = $this->createLocation($this->tenantId, ['name' => 'FF Nachbar', 'kind' => 'external']);
        $this->schule = $this->createLocation($this->tenantId, ['name' => 'Schule', 'kind' => 'external']);
        $this->returnPoint = $this->createLocation($this->tenantId, ['name' => 'Rückgabe', 'kind' => 'room']);
    }

    private function enableTasks(): void
    {
        foreach (['borrower', 'returns'] as $task) {
            $this->insert('fe_tenant_location_tasks', ['tenant_id' => $this->tenantId, 'task' => $task, 'enabled' => 1]);
        }
        $this->pdo()->prepare("UPDATE fe_locations SET task = 'borrower' WHERE id IN (?, ?)")->execute([$this->nachbar, $this->schule]);
        $this->pdo()->prepare("UPDATE fe_locations SET task = 'returns' WHERE id = ?")->execute([$this->returnPoint]);
    }

    /** @param list<array<string, mixed>> $devices */
    private static function entries(array $devices): array
    {
        return array_map(static fn (array $device): array => ['id' => $device['id'], 'version' => $device['version']], $devices);
    }

    private static function day(string $offset): string
    {
        return new \DateTimeImmutable($offset, new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }

    public function testAreaExistsOnlyWithBorrowerOrReturnsTask(): void
    {
        self::assertSame(403, $this->api('GET', 'loans')->statusCode());
        self::assertArrayNotHasKey('loans', (array) self::json($this->api('GET', 'auth/me'))['permissions']['areas']);

        $this->enableTasks();

        self::assertSame(200, $this->api('GET', 'loans')->statusCode());
        self::assertSame('write', ((array) self::json($this->api('GET', 'auth/me'))['permissions']['areas'])['loans']);
        self::assertSame(403, $this->api('GET', 'loans', null, $this->user)->statusCode());
        self::assertSame(403, $this->api('POST', 'loans', ['devices' => []], $this->user)->statusCode());
    }

    public function testRoleWithDataFilterHasNoAccess(): void
    {
        $this->enableTasks();
        $this->filteredAccount('filter@example.org', ['filter_locations' => 1, 'filter_device_types' => 0], [$this->hlf], [], ['loans' => 'write']);

        self::assertSame(403, $this->api('GET', 'loans', null, $this->loginCookie('immendingen', 'filter@example.org'))->statusCode(), 'F3');
    }

    public function testLendBooksToTheBorrowerAndListsTheLoan(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('HRT 20');
        $b = $this->createViaApi('HRT 3', ['status' => 'maintenance']);

        $response = $this->api('POST', 'loans', [
            'devices' => self::entries([$a, $b]),
            'borrower_location_id' => $this->nachbar,
            'contact' => 'Herr Maier',
            'due_back_on' => self::day('+10 days'),
            'comment' => 'Übung',
        ]);

        self::assertSame(200, $response->statusCode(), $response->body());
        $body = self::json($response);
        self::assertSame(['total' => 2, 'applied' => 2, 'unchanged' => 0, 'errors' => 0], $body['summary']);
        self::assertSame(['id' => $this->nachbar, 'name' => 'FF Nachbar'], $body['borrower']);
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        self::assertSame(['FF Nachbar', 'ready', 2], [$device['location']['name'], $device['status'], $device['version']]);
        self::assertSame('maintenance', self::json($this->api('GET', 'devices/' . $b['id']))['device']['status'], 'der Status bleibt');
        $events = $this->events($a['id']);
        self::assertSame(['state_changed', $this->g1, $this->nachbar, 'Übung'], [...array_slice(self::state($events[1]), 0, 1), ...array_slice(self::state($events[1]), 2, 2), self::state($events[1])[6]]);

        $history = self::json($this->api('GET', 'devices/' . $a['id'] . '/events'))['events'];
        self::assertSame(['Verliehen', 'Angelegt'], array_column($history, 'type_label'), 'eigene Bezeichnung für den Verleih');
        $log = self::json($this->api('GET', 'device-events'))['events'];
        self::assertContains('Verliehen', array_column($log, 'type_label'), 'auch in den Letzten Aktivitäten');

        $list = self::json($this->api('GET', 'loans'));
        self::assertSame(['open' => 2, 'overdue' => 0], $list['summary']);
        self::assertSame(['HRT 20', 'HRT 3'], array_map(static fn (array $l): string => $l['device']['identifier'], $list['loans']), 'gleicher Leihnehmer, kein Datum: in der Reihenfolge des Verleihs');
        self::assertSame(['Herr Maier', 'Übung'], [$list['loans'][0]['contact'], $list['loans'][0]['comment']]);
    }

    public function testLentKeepsItsLabelWhenTheTaskIsSwitchedOffAndOldEntriesAreRebookings(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('HRT 20');
        self::assertSame(200, $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar])->statusCode());
        $stored = $this->pdo()->query("SELECT action FROM fe_device_events WHERE device_id = " . (int) $a['id'] . " AND event_type = 'state_changed'")->fetchColumn();
        self::assertSame('lent', $stored, 'der Verleih wird am Ereignis gespeichert');

        // Ein Eintrag aus der Zeit vor der Spalte: gleiche Art Buchung, aber ohne gespeicherten Wert.
        $this->insert('fe_device_events', [
            'tenant_id' => $this->tenantId, 'device_id' => $a['id'], 'event_type' => 'state_changed', 'user_id' => $this->adminId,
            'from_location_id' => $this->nachbar, 'to_location_id' => $this->schule,
        ]);

        // Die Stadt schaltet die Aufgabe ab (und nimmt sie den Standorten).
        $this->pdo()->prepare("UPDATE fe_locations SET task = NULL WHERE id IN (?, ?)")->execute([$this->nachbar, $this->schule]);
        $this->pdo()->prepare("DELETE FROM fe_tenant_location_tasks WHERE tenant_id = ? AND task = 'borrower'")->execute([$this->tenantId]);

        $history = self::json($this->api('GET', 'devices/' . $a['id'] . '/events'))['events'];
        self::assertSame(['Umgebucht', 'Verliehen', 'Angelegt'], array_column($history, 'type_label'));
        $log = self::json($this->api('GET', 'device-events'))['events'];
        self::assertContains('Verliehen', array_column($log, 'type_label'));

        $csv = self::responseBody($this->sendAny('GET', self::url('immendingen', 'device-events/export'), cookie: $this->admin));
        self::assertStringContainsString(';Verliehen;', $csv);
        self::assertStringContainsString(';Umgebucht;', $csv);
    }

    public function testLogMailCallsALendingLent(): void
    {
        $this->enableTasks();
        $this->account(null, 'chef@example.org', ['notify_device_log' => 1]);
        $a = $this->createViaApi('HRT 20');
        $b = $this->createViaApi('HRT 3');
        $c = $this->createViaApi('HRT 4');
        $this->mailer->sent = [];

        self::assertSame(200, $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar])->statusCode());
        self::assertCount(1, $this->mailer->sent);
        self::assertStringContainsString('HRT 20 verliehen', $this->mailer->sent[0]->subject);
        self::assertStringContainsString('Vorgang: Verliehen', $this->mailer->sent[0]->text);

        $this->mailer->sent = [];
        self::assertSame(200, $this->api('POST', 'loans', ['devices' => self::entries([$b, $c]), 'borrower_location_id' => $this->schule])->statusCode());
        self::assertStringContainsString('(verliehen)', $this->mailer->sent[0]->text);
    }

    public function testListOrdersByBorrowerThenDueDateAndCountsOverdue(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $b = $this->createViaApi('B-2');
        $c = $this->createViaApi('C-3');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->schule, 'due_back_on' => self::day('-3 days')]);
        $this->api('POST', 'loans', ['devices' => self::entries([$b]), 'borrower_location_id' => $this->nachbar]);
        $this->api('POST', 'loans', ['devices' => self::entries([$c]), 'borrower_location_id' => $this->nachbar, 'due_back_on' => self::day('+1 day')]);

        $list = self::json($this->api('GET', 'loans'));

        self::assertSame(['C-3', 'B-2', 'A-1'], array_map(static fn (array $l): string => $l['device']['identifier'], $list['loans']), 'Leihnehmer, dann Datum, ohne Datum zuletzt');
        self::assertSame(['open' => 3, 'overdue' => 1], $list['summary']);
        self::assertSame([false, false, true], array_column($list['loans'], 'overdue'));
        self::assertSame(3, $list['loans'][2]['days_overdue']);
        self::assertSame([$this->nachbar, $this->schule], array_column($list['borrowers'], 'id'));
        self::assertSame([$this->returnPoint], array_column($list['returns'], 'id'));
    }

    public function testAlreadyLentDeviceIsAnErrorOfThatEntryOnly(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $b = $this->createViaApi('B-2');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar]);
        $a = self::json($this->api('GET', 'devices/' . $a['id']))['device'];

        $body = self::json($this->api('POST', 'loans', ['devices' => self::entries([$a, $b]), 'borrower_location_id' => $this->schule]));

        self::assertSame(['error', 'applied'], array_column($body['results'], 'outcome'));
        self::assertSame('rule_violation', $body['results'][0]['error']['error']);
        self::assertStringContainsString('schon verliehen', $body['results'][0]['error']['message']);
        self::assertSame($this->nachbar, (int) self::json($this->api('GET', 'devices/' . $a['id']))['device']['location']['id']);
    }

    public function testLendingAgainAfterAManualRebookClosesTheOldLoan(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar]);
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        $back = self::json($this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'location_id' => $this->g1]))['device'];

        self::assertSame(['open' => 0, 'overdue' => 0], self::json($this->api('GET', 'loans'))['summary'], 'von Hand zurückgebucht: nicht mehr verliehen');

        $again = self::json($this->api('POST', 'loans', ['devices' => self::entries([$back]), 'borrower_location_id' => $this->schule]));

        self::assertSame(1, $again['summary']['applied']);
        self::assertSame(1, self::json($this->api('GET', 'loans'))['summary']['open']);
        self::assertSame(2, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
    }

    /** @return array<string, mixed> */
    private function loanRow(int $deviceId): array
    {
        $stmt = $this->pdo()->prepare('SELECT borrower_location_id, contact, due_back_on, comment, lent_by, returned_at FROM fe_device_loans WHERE device_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$deviceId]);
        $row = $stmt->fetch();
        self::assertIsArray($row, 'kein Verleih');

        return $row;
    }

    public function testBookingToABorrowerCreatesTheLoan(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');

        $response = $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $a['version'], 'location_id' => $this->nachbar]);

        self::assertSame(200, $response->statusCode(), $response->body());
        $row = $this->loanRow($a['id']);
        self::assertSame($this->nachbar, (int) $row['borrower_location_id']);
        self::assertNull($row['contact']);
        self::assertNull($row['due_back_on']);
        self::assertNull($row['comment']);
        self::assertNull($row['returned_at']);
        $list = self::json($this->api('GET', 'loans'));
        self::assertSame(['open' => 1, 'overdue' => 0], $list['summary']);
        self::assertSame('FF Nachbar', $list['loans'][0]['borrower']['name']);
        $events = self::json($this->api('GET', 'devices/' . $a['id'] . '/events'))['events'];
        self::assertSame('Verliehen', $events[0]['type_label']);

        // Weiter an einen anderen Leihnehmer: der alte Verleih ist zu, ein neuer offen.
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'location_id' => $this->schule]);
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans WHERE returned_at IS NULL')->fetchColumn());
        self::assertSame($this->schule, (int) $this->loanRow($a['id'])['borrower_location_id']);

        // Zurück ins Fahrzeug: nicht mehr verliehen, kein neuer Eintrag.
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'location_id' => $this->g1]);
        self::assertSame(0, self::json($this->api('GET', 'loans'))['summary']['open']);
        self::assertSame(2, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
    }

    public function testBookingToAFachOfABorrowerAndOnlyAStatusChangeLeaveNoDoubleLoan(): void
    {
        $this->enableTasks();
        $fach = $this->createSubLocation($this->tenantId, $this->nachbar, ['name' => 'Kiste', 'kind' => 'external']);
        $a = $this->createViaApi('A-1');

        $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $a['version'], 'location_id' => $fach]);
        $list = self::json($this->api('GET', 'loans'));
        self::assertSame(1, $list['summary']['open']);
        self::assertSame('FF Nachbar / Kiste', $list['loans'][0]['borrower']['name']);

        // Nur der Status ändert sich: der Verleih bleibt, kein zweiter.
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'status' => 'defective', 'comment' => 'Riss im Glas']);
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
        self::assertSame(1, self::json($this->api('GET', 'loans'))['summary']['open']);

        // Die Aufgabe lässt sich nicht entfernen, solange im Fach etwas verliehen ist.
        self::assertSame(409, $this->api('POST', 'locations/' . $this->nachbar . '/task', ['task' => null])->statusCode());
    }

    public function testBulkBookingToABorrowerLendsEachDevice(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $b = $this->createViaApi('B-2');

        $body = self::json($this->api('POST', 'devices/bulk/state', ['devices' => [
            ['id' => $a['id'], 'version' => $a['version'], 'location_id' => $this->nachbar],
            ['id' => $b['id'], 'version' => $b['version'], 'location_id' => $this->nachbar],
        ]]));

        self::assertSame(2, $body['summary']['applied']);
        self::assertSame(2, self::json($this->api('GET', 'loans'))['summary']['open']);
    }

    public function testSwapAtABorrowerLendsTheReplacement(): void
    {
        $this->enableTasks();
        $out = $this->createViaApi('A-1');
        $in = $this->createViaApi('B-2');
        $this->api('POST', 'loans', ['devices' => self::entries([$out]), 'borrower_location_id' => $this->nachbar]);
        $out = self::json($this->api('GET', 'devices/' . $out['id']))['device'];

        $response = $this->api('POST', 'devices/swap', [
            'out' => ['id' => $out['id'], 'version' => $out['version']],
            'in' => ['id' => $in['id'], 'version' => $in['version']],
            'out_status' => 'defective',
            'comment' => 'Riss im Glas',
        ]);

        self::assertSame(200, $response->statusCode(), $response->body());
        $row = $this->loanRow($in['id']);
        self::assertSame($this->nachbar, (int) $row['borrower_location_id']);
        self::assertNull($row['returned_at']);
    }

    public function testLendViaLoansStillCreatesExactlyOneLoanWithItsDetails(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');

        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar, 'contact' => 'Herr Maier']);

        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
        self::assertSame('Herr Maier', $this->loanRow($a['id'])['contact']);
    }

    public function testWithoutTheTaskABookingStaysAPlainRebooking(): void
    {
        $a = $this->createViaApi('A-1');

        $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $a['version'], 'location_id' => $this->nachbar]);

        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
        self::assertSame('Umgebucht', self::json($this->api('GET', 'devices/' . $a['id'] . '/events'))['events'][0]['type_label']);
    }

    public function testRejectsBadRequestsWithoutChangingAnything(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $before = $this->deviceSnapshot();
        $entries = self::entries([$a]);

        foreach ([
            ['devices' => $entries],
            ['devices' => $entries, 'borrower_location_id' => $this->hlf],
            ['devices' => $entries, 'borrower_location_id' => $this->returnPoint],
            ['devices' => $entries, 'borrower_location_id' => 999999],
            ['devices' => $entries, 'borrower_location_id' => $this->nachbar, 'due_back_on' => '31.12.2026'],
            ['devices' => $entries, 'borrower_location_id' => $this->nachbar, 'contact' => str_repeat('x', 101)],
            ['devices' => $entries, 'borrower_location_id' => $this->nachbar, 'status' => 'defective'],
            ['devices' => [], 'borrower_location_id' => $this->nachbar],
            ['devices' => [...$entries, ...$entries], 'borrower_location_id' => $this->nachbar],
        ] as $body) {
            self::assertSame(400, $this->api('POST', 'loans', $body)->statusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
        $this->pdo()->prepare('UPDATE fe_locations SET active = 0 WHERE id = ?')->execute([$this->nachbar]);
        self::assertSame(400, $this->api('POST', 'loans', ['devices' => $entries, 'borrower_location_id' => $this->nachbar])->statusCode(), 'gesperrt');
        self::assertSame($before, $this->deviceSnapshot());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
    }

    public function testVersionConflictAndUnknownDeviceAreErrorsOfTheirEntries(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $foreign = $this->createDevice($this->otherTenantId, $this->otherTypeId, $this->otherLocation);

        $body = self::json($this->api('POST', 'loans', [
            'devices' => [['id' => $a['id'], 'version' => 99], ['id' => $foreign, 'version' => 1]],
            'borrower_location_id' => $this->nachbar,
        ]));

        self::assertSame(['error', 'error'], array_column($body['results'], 'outcome'));
        self::assertSame(['version_conflict', 'not_found'], array_map(static fn (array $r): string => $r['error']['error'], $body['results']));
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());
    }

    public function testTaskOfTheBorrowerCannotBeRemovedWhileEquipmentIsLent(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar]);

        $blocked = $this->api('POST', 'locations/' . $this->nachbar . '/task', ['task' => null]);

        self::assertSame(409, $blocked->statusCode(), $blocked->body());
        self::assertStringContainsString('1 Ausrüstung', self::json($blocked)['message']);
        self::assertSame(200, $this->api('POST', 'locations/' . $this->schule . '/task', ['task' => null])->statusCode(), 'ohne Verleih geht es');
    }

    public function testRetiredDeviceIsNotListedAndNotLendable(): void
    {
        $this->enableTasks();
        $a = $this->createViaApi('A-1');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar]);
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        $this->api('POST', 'devices/' . $a['id'] . '/retire', ['version' => $device['version']]);

        self::assertSame(0, self::json($this->api('GET', 'loans'))['summary']['open']);
    }
}
