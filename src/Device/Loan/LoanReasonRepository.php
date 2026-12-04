<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Loan;

use FirefightingEquipment\Device\DeviceText;
use FirefightingEquipment\Device\DuplicateDeviceNameException;
use FirefightingEquipment\Device\InvalidDeviceValueException;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Vorschläge für den Grund eines Verleihs außer Haus (fe_loan_reasons, Migration 0076). Name je Stadt eindeutig
 * ohne Groß-/Kleinschreibung (entscheidet der UNIQUE-Index); nie gelöscht, nur deaktiviert.
 */
final readonly class LoanReasonRepository
{
    private const int ER_DUP_ENTRY = 1062;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Alle Gründe der Stadt, aktive zuerst, dann natürlich nach Name.
     *
     * @return list<LoanReason>
     */
    public function list(Tenant $tenant): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, active FROM fe_loan_reasons WHERE tenant_id = ? ORDER BY active DESC, NATURAL_SORT_KEY(name), id');
        $stmt->execute([$tenant->id]);
        $reasons = [];
        foreach ($stmt->fetchAll() as $row) {
            $reasons[] = new LoanReason((int) $row['id'], (string) $row['name'], (int) $row['active'] === 1);
        }

        return $reasons;
    }

    /**
     * @throws InvalidDeviceValueException leer, zu lang, Steuerzeichen
     * @throws DuplicateDeviceNameException
     */
    public function create(Tenant $tenant, string $name): LoanReason
    {
        $name = self::name($name);
        try {
            $this->pdo->prepare('INSERT INTO fe_loan_reasons (tenant_id, name, active, created_at, updated_at) VALUES (?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                ->execute([$tenant->id, $name]);
        } catch (\PDOException $e) {
            throw ($e->errorInfo[1] ?? null) === self::ER_DUP_ENTRY ? DuplicateDeviceNameException::loanReason($name) : $e;
        }

        return $this->find($tenant, (int) $this->pdo->lastInsertId()) ?? throw new \LogicException('Grund nach dem Anlegen nicht gefunden.');
    }

    /**
     * Ändert Name bzw. aktiv (null = unverändert); wiederholbar.
     *
     * @throws LoanReasonNotFoundException
     * @throws InvalidDeviceValueException
     * @throws DuplicateDeviceNameException
     */
    public function update(Tenant $tenant, int $id, ?string $name, ?bool $active): LoanReason
    {
        if ($this->find($tenant, $id) === null) {
            throw LoanReasonNotFoundException::forId($id);
        }
        $set = [];
        $params = [];
        if ($name !== null) {
            $name = self::name($name);
            $set[] = 'name = ?';
            $params[] = $name;
        }
        if ($active !== null) {
            $set[] = 'active = ?';
            $params[] = (int) $active;
        }
        if ($set !== []) {
            try {
                $this->pdo->prepare('UPDATE fe_loan_reasons SET ' . implode(', ', $set) . ', updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                    ->execute([...$params, $id, $tenant->id]);
            } catch (\PDOException $e) {
                throw ($e->errorInfo[1] ?? null) === self::ER_DUP_ENTRY && $name !== null ? DuplicateDeviceNameException::loanReason($name) : $e;
            }
        }

        return $this->find($tenant, $id) ?? throw LoanReasonNotFoundException::forId($id);
    }

    public function find(Tenant $tenant, int $id): ?LoanReason
    {
        $stmt = $this->pdo->prepare('SELECT id, name, active FROM fe_loan_reasons WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenant->id]);
        $row = $stmt->fetch();

        return is_array($row) ? new LoanReason((int) $row['id'], (string) $row['name'], (int) $row['active'] === 1) : null;
    }

    /**
     * @throws InvalidDeviceValueException
     */
    private static function name(string $value): string
    {
        return DeviceText::reason($value) ?? throw new InvalidDeviceValueException('Der Grund darf nicht leer sein.');
    }
}
