<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;

/**
 * Testovací akce zápisového nástroje: kolikrát se opravdu provedla, je v `$executed`
 * (přehraný výsledek `Actions::run` ji neprovede). Text {@see self::REJECTED} akce odmítne.
 */
final class WriteNote implements Action, Free
{
    /** @var list<string> */
    public static array $executed = [];

    public function __construct(public readonly string $text) {}

    /** Text poznámky, kterou akce odmítne (`rejected`). */
    public const string REJECTED = 'odmítnout';

    public function handle(ActionContext $context): array
    {
        if ($this->text === self::REJECTED) {
            throw new Rejection('test_rejected', 'Poznámku teď nejde zapsat.');
        }
        self::$executed[] = $this->text;

        return ['note' => $this->text];
    }
}
