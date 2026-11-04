<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;

/**
 * Testovací závazek, který nedeklaruje zákazníka ani výslovně žádného (review #348 S3): pod
 * stropem z brány povolení oblasti nedostane (fail-closed) a architektonický test ho chytí.
 */
final readonly class UndeclaredCommit implements Action, ConfirmUntilGranted
{
    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class];
    }
}
