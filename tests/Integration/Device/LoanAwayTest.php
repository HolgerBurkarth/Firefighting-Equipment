<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\Loans\LoanLendHandler;
use FirefightingEquipment\Api\V1\Loans\LoanListHandler;
use FirefightingEquipment\Api\V1\Loans\LoanReasonHandler;
use FirefightingEquipment\Device\Loan\LoanReasonRepository;
use FirefightingEquipment\Device\Loan\LoanRepository;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Verleih außer Haus und Übersicht „Unterwegs“ (04.12.2026, Wunsch Phil): Standort „Außer Haus“ (is_away), Grund
 * Pflicht, Vorschläge für den Grund, „verliehen“ an der Ausrüstung und in device-summary, direkte Umbuchung beendet
 * den Verleih.
 */
#[CoversClass(LoanLendHandler::class)]
#[CoversClass(LoanListHandler::class)]
#[CoversClass(LoanReasonHandler::class)]
#[CoversClass(LoanReasonRepository::class)]
#[CoversClass(LoanRepository::class)]
final class LoanAwayTest extends DeviceApiTestCase
{
    private int $nachbar;
    private int $away;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nachbar = $this->createLocation($this->tenantId, ['name' => 'Hattingen', 'kind' => 'external']);
        $this->away = $this->createLocation($this->tenantId, ['name' => 'Außer Haus', 'kind' => 'external']);
        $this->insert('fe_tenant_location_tasks', ['tenant_id' => $this->tenantId, 'task' => 'borrower', 'enabled' => 1]);
        $this->pdo()->prepare("UPDATE fe_locations SET task = 'borrower' WHERE id IN (?, ?)")->execute([$this->nachbar, $this->away]);
        $response = $this->api('POST', 'locations/' . $this->away . '/task', ['task' => 'borrower', 'is_away' => true]);
        self::assertSame(200, $response->statusCode(), $response->body());
    }

    /** @param list<array<string, mixed>> $devices */
    private static function entries(array $devices): array
    {
        return array_map(static fn (array $device): array => ['id' => $device['id'], 'version' => $device['version']], $devices);
    }

    public function testAwayFlagIsUniqueAndOnlyForBorrowers(): void
    {
        $location = self::json($this->api('GET', 'locations/' . $this->away))['location'];
        self::assertTrue($location['is_away']);
        self::assertFalse(self::json($this->api('GET', 'locations/' . $this->nachbar))['location']['is_away']);

        // Ein anderer Standort übernimmt das Kennzeichen, der bisherige verliert es.
        self::assertSame(200, $this->api('POST', 'locations/' . $this->nachbar . '/task', ['task' => 'borrower', 'is_away' => true])->statusCode());
        self::assertFalse(self::json($this->api('GET', 'locations/' . $this->away))['location']['is_away']);
        self::assertTrue(self::json($this->api('GET', 'locations/' . $this->nachbar))['location']['is_away']);

        // Ohne Feld bleibt es; die Aufgabe ohne „Ausgeliehen an“ nimmt es weg.
        self::assertSame(200, $this->api('POST', 'locations/' . $this->nachbar . '/task', ['task' => 'borrower'])->statusCode());
        self::assertTrue(self::json($this->api('GET', 'locations/' . $this->nachbar))['location']['is_away']);
        self::assertSame(400, $this->api('POST', 'locations/' . $this->hlf . '/task', ['task' => null, 'is_away' => true])->statusCode());
        self::assertSame(200, $this->api('POST', 'locations/' . $this->nachbar . '/task', ['task' => null])->statusCode());
        self::assertFalse(self::json($this->api('GET', 'locations/' . $this->nachbar))['location']['is_away']);
    }

    public function testAwayLoanNeedsAReasonAndListsItGrouped(): void
    {
        $a = $this->createViaApi('MA 1');
        $b = $this->createViaApi('MA 2');

        $missing = $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->away]);
        self::assertSame(400, $missing->statusCode());
        self::assertStringContainsString('ist ein Grund Pflicht', self::json($missing)['message']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_loans')->fetchColumn());

        $response = $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->away, 'reason' => ' Lehrgang AGT ', 'comment' => 'Bruchsal']);
        self::assertSame(200, $response->statusCode(), $response->body());
        self::assertSame(['id' => $this->away, 'name' => 'Außer Haus'], self::json($response)['borrower']);

        // Verleih an einen Standort: kein Grund nötig.
        self::assertSame(200, $this->api('POST', 'loans', ['devices' => self::entries([$b]), 'borrower_location_id' => $this->nachbar])->statusCode());

        $list = self::json($this->api('GET', 'loans'));
        self::assertSame(['id' => $this->away, 'name' => 'Außer Haus'], $list['away_location']);
        self::assertSame(['Hattingen'], array_column($list['borrowers'], 'name'), 'der Standort „Außer Haus“ steht nicht unter den Leihnehmern');
        $byDevice = array_column($list['loans'], null, 'id');
        $loans = array_values($byDevice);
        $away = array_values(array_filter($loans, static fn (array $l): bool => $l['device']['identifier'] === 'MA 1'))[0];
        $local = array_values(array_filter($loans, static fn (array $l): bool => $l['device']['identifier'] === 'MA 2'))[0];
        self::assertSame([true, 'Lehrgang AGT', 'Bruchsal'], [$away['away'], $away['reason'], $away['comment']]);
        self::assertSame([false, null], [$local['away'], $local['reason']]);
        self::assertTrue($away['device']['on_loan'], 'verliehen');

        $history = self::json($this->api('GET', 'devices/' . $a['id'] . '/events'))['events'];
        self::assertSame(['Verliehen', 'Grund: Lehrgang AGT · Bruchsal', 'Außer Haus'], [$history[0]['type_label'], $history[0]['comment'], $history[0]['location']['to']['name']]);
    }

    public function testReasonOnALocalLoanIsOptionalAndTooLongIsRejected(): void
    {
        $a = $this->createViaApi('MA 1');
        $tooLong = $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->away, 'reason' => str_repeat('x', 101)]);
        self::assertSame(400, $tooLong->statusCode());

        $response = $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->nachbar, 'reason' => 'Übung']);
        self::assertSame(200, $response->statusCode(), $response->body());
        self::assertSame('Übung', self::json($this->api('GET', 'loans'))['loans'][0]['reason']);
    }

    public function testDirectRebookingEndsTheLoanAndCountsReadyAgain(): void
    {
        $a = $this->createViaApi('MA 1');
        $this->createViaApi('MA 2');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->away, 'reason' => 'Übung']);

        $summary = self::json($this->api('GET', 'device-summary'))['devices'];
        self::assertSame([2, 1, 1], [$summary['total'], $summary['on_loan'], $summary['ready_on_loan']]);
        self::assertSame(2, $summary['by_status'][0]['count'], 'by_status bleibt nach Status');

        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];
        self::assertTrue($device['on_loan']);
        $back = $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'location_id' => $this->g1, 'status' => 'used']);
        self::assertSame(200, $back->statusCode(), $back->body());
        self::assertFalse(self::json($back)['device']['on_loan']);

        self::assertNotNull($this->pdo()->query('SELECT returned_at FROM fe_device_loans WHERE device_id = ' . (int) $a['id'])->fetchColumn(), 'der Verleih ist geschlossen');
        self::assertSame(0, self::json($this->api('GET', 'loans'))['summary']['open']);
        $summary = self::json($this->api('GET', 'device-summary'))['devices'];
        self::assertSame([0, 0], [$summary['on_loan'], $summary['ready_on_loan']]);
    }

    public function testStatusChangeAtTheBorrowerKeepsTheLoan(): void
    {
        $a = $this->createViaApi('MA 1');
        $this->api('POST', 'loans', ['devices' => self::entries([$a]), 'borrower_location_id' => $this->away, 'reason' => 'Übung']);
        $device = self::json($this->api('GET', 'devices/' . $a['id']))['device'];

        self::assertSame(200, $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $device['version'], 'status' => 'defective', 'comment' => 'Glas gesprungen'])->statusCode());

        self::assertSame(1, self::json($this->api('GET', 'loans'))['summary']['open']);
    }

    public function testReasonsAreMaintainedByTheAdmin(): void
    {
        $created = $this->api('POST', 'loan-reasons', ['name' => 'Lehrgang']);
        self::assertSame(201, $created->statusCode(), $created->body());
        $id = self::json($created)['reason']['id'];
        $this->api('POST', 'loan-reasons', ['name' => 'Übung']);

        self::assertSame(409, $this->api('POST', 'loan-reasons', ['name' => 'lehrgang'])->statusCode(), 'ohne Groß-/Kleinschreibung');
        self::assertSame(400, $this->api('POST', 'loan-reasons', ['name' => '  '])->statusCode());
        self::assertSame(400, $this->api('POST', 'loan-reasons', ['name' => 'X', 'extra' => 1])->statusCode());

        $updated = self::json($this->api('POST', 'loan-reasons/' . $id, ['name' => 'Lehrgang (LFS)', 'active' => false]))['reason'];
        self::assertSame(['Lehrgang (LFS)', false], [$updated['name'], $updated['active']]);
        self::assertSame(404, $this->api('POST', 'loan-reasons/999999', ['active' => true])->statusCode());

        $list = self::json($this->api('GET', 'loan-reasons'))['reasons'];
        self::assertSame(['Übung', 'Lehrgang (LFS)'], array_column($list, 'name'), 'aktive zuerst');
        self::assertSame(array_column($list, 'name'), array_column(self::json($this->api('GET', 'loans'))['reasons'], 'name'));

        self::assertSame(403, $this->api('POST', 'loan-reasons', ['name' => 'Reparatur'], $this->user)->statusCode());
        self::assertSame(403, $this->api('GET', 'loan-reasons', null, $this->user)->statusCode());
    }
}
