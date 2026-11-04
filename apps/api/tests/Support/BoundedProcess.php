<?php

namespace Tests\Support;

use LogicException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Podproces testu s jednou horní mezí běhu (#407). Platí pro všechny podprocesy testů: procesy
 * aplikace z {@see AppProcess::start()} (souběh, workery, scheduler), artisan i PHPStan. Jinak
 * podproces v testech vzniknout nesmí (hlídá `tests/Arch/TestProcessesTest.php`).
 *
 * Výchozích 60 s ze Symfony nestačí: PHPStan nad fixtures v `CheckedExceptionsTest` trval
 * v paralelním běhu Unit, Feature a Arch pod zátěží CPU 25–91 s, ve dvou ze šesti měření přes
 * 60 s (Docker se 7 CPU, 4. 11. 2026). 300 s je víc než trojnásobek nejdelšího naměřeného
 * běhu. Mez ale zůstává konečná: zaseknutý proces test shodí, místo aby visel až do timeoutu
 * jobu v CI. Překročení ohlásí výjimka s příkazem a celým výstupem procesu.
 *
 * Mez je zároveň rozpočtem CI (rozhodnutí manažera, review #412): job `api` má
 * `timeout-minutes: 25` a Integration běží sériově, takže regrese, která zasekne podprocesy
 * ve víc testech, nechá CI skončit zhruba po čtyřech až pěti z nich, dřív než Pest vypíše
 * detaily a souhrn. Je to přijatelné: jeden zaseknutý proces CI nezablokuje (300 s ≪ 25 min),
 * zrušený job je sám o sobě jasný signál regrese a detail dá lokální běh dotčeného testu.
 * Menší mez jen pro procesy aplikace by znamenala druhou mez vedle téhle, tedy kopii, kterou
 * #407 zakazuje.
 */
final class BoundedProcess extends Process
{
    public const TIMEOUT = 300;

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $env
     */
    public function __construct(array $command, ?string $cwd = null, ?array $env = null)
    {
        parent::__construct($command, $cwd, $env, timeout: self::TIMEOUT);
    }

    /**
     * Zděděná továrna by `$input` i `$timeout` tiše zahodila: volá konstruktor, který je nebere.
     * Podproces testu se proto zadává jen polem argumentů.
     *
     * @param  array<string, string>|null  $env
     */
    public static function fromShellCommandline(string $command, ?string $cwd = null, ?array $env = null, mixed $input = null, ?float $timeout = 60): static
    {
        throw new LogicException('Podproces testu se zadává polem argumentů (new BoundedProcess([...])), ne příkazovou řádkou shellu.');
    }

    public function checkTimeout(): void
    {
        try {
            parent::checkTimeout();
        } catch (ProcessTimedOutException $e) {
            throw new RuntimeException(sprintf(
                "Proces nedoběhl do %s s: %s\nVýstup procesu:\n%s",
                $e->getExceededTimeout(), $this->getCommandLine(), AppProcess::output($this),
            ), previous: $e);
        }
    }
}
