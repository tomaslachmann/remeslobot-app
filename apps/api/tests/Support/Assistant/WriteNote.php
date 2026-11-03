<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Testovací akce zápisového nástroje: kolikrát se opravdu provedla, je v `$executed`
 * (přehraný výsledek `Actions::run` ji neprovede).
 */
final class WriteNote implements Action, Free
{
    /** @var list<string> */
    public static array $executed = [];

    public function __construct(public readonly string $text) {}

    public function handle(ActionContext $context): array
    {
        self::$executed[] = $this->text;

        return ['note' => $this->text];
    }
}
