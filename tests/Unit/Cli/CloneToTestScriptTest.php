<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Unit\Cli;

use FirefightingEquipment\Cli\CloneToTestCommand;
use FirefightingEquipment\Tenant\Clone\TenantCloner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Aufruf von bin/clone-to-test.php ohne Datenbank: Optionen, Ziel fest „test“, Skript als eigener Prozess.
 */
#[CoversClass(CloneToTestCommand::class)]
final class CloneToTestScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../../bin/clone-to-test.php';

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidCalls(): iterable
    {
        yield 'ohne Quelle' => [[], '--from=KÜRZEL fehlt'];
        yield 'Quelle ist das Ziel' => [['--from=test'], 'nicht die Test-Stadt selbst'];
        yield 'doppelt' => [['--from=a', '--from=b'], '--from ist doppelt angegeben.'];
        yield 'leer' => [['--from='], '--from= braucht einen Wert.'];
        yield 'Ziel wählbar?' => [['--from=immendingen', '--to=hattingen'], 'Unbekannte Option: --to=hattingen'];
        yield 'Slug-Option' => [['--from=immendingen', '--slug=hattingen'], 'Unbekannte Option: --slug=hattingen'];
        yield 'Argument' => [['--from=immendingen', 'run'], 'Unerwartetes Argument: run'];
        yield 'execute doppelt' => [['--from=immendingen', '--execute', '--execute'], '--execute ist doppelt angegeben.'];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('invalidCalls')]
    public function testInvalidCallsExitWith2BeforeConnecting(array $args, string $message): void
    {
        [$exitCode, $stdout, $stderr] = self::runScript([...$args, '--config=gibt-es-nicht.php']);

        self::assertSame(CloneToTestCommand::EXIT_USAGE, $exitCode, $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString($message, $stderr);
    }

    public function testValidCallsAreParsed(): void
    {
        self::assertSame(
            ['help' => false, 'from' => 'immendingen', 'execute' => false, 'config' => null],
            CloneToTestCommand::parseArguments(['--from=immendingen']),
        );
        self::assertSame(
            ['help' => false, 'from' => 'immendingen', 'execute' => true, 'config' => 'x.php'],
            CloneToTestCommand::parseArguments(['--execute', '--from=immendingen', '--config=x.php']),
        );
    }

    public function testTargetIsFixed(): void
    {
        self::assertSame('test', TenantCloner::TARGET_SLUG);
    }

    public function testMissingConfigExitCodeIs1(): void
    {
        [$exitCode, $stdout, $stderr] = self::runScript(['--from=immendingen', '--config=gibt-es-nicht.php']);

        self::assertSame(CloneToTestCommand::EXIT_ERROR, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('FEHLER: Konfigurationsdatei nicht gefunden oder nicht lesbar: gibt-es-nicht.php', $stderr);
    }

    public function testHelpAndCliOnly(): void
    {
        [$exitCode, $stdout] = self::runScript(['--help']);

        self::assertSame(CloneToTestCommand::EXIT_OK, $exitCode);
        self::assertStringContainsString('php bin/clone-to-test.php --from=KÜRZEL', $stdout);
        self::assertStringContainsString("PHP_SAPI !== 'cli'", (string) file_get_contents(self::SCRIPT));
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string, string}
     */
    private static function runScript(array $args): array
    {
        $process = proc_open(
            [PHP_BINARY, self::SCRIPT, ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
