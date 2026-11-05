<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use Tests\Support\Risk\RiskActions;

/**
 * Společné tělo testovacích příkazů z tabulky #275, které v aplikaci ještě nejsou: podepisuje se
 * otisk obsahu návrhu a provedení si pamatuje {@see RiskActions}.
 */
trait SignedTestCommand
{
    public function __construct(public readonly string $contentHash = 'content-a') {}

    public function signedMessage(Actor $actor): string
    {
        return self::class.':'.$this->contentHash;
    }

    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}
