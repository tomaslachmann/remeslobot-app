<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Podproces testu s horní mezí běhu sdílenou všemi podprocesy testů (#407), i těmi
 * z {@see AppProcess::start()}.
 *
 * Výchozích 60 s ze Symfony nestačí: PHPStan nad fixtures v `CheckedExceptionsTest` trval
 * v paralelním běhu Unit, Feature a Arch pod zátěží CPU 25–91 s, ve dvou ze šesti měření přes
 * 60 s (Docker se 7 CPU, 4. 11. 2026). 300 s je víc než trojnásobek nejdelšího naměřeného
 * běhu. Mez ale zůstává konečná: zaseknutý proces test shodí, místo aby visel až do timeoutu
 * jobu v CI. Překročení ohlásí výjimka s příkazem a celým výstupem procesu.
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
