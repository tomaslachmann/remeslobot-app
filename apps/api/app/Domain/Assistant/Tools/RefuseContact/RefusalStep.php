<?php

namespace App\Domain\Assistant\Tools\RefuseContact;

use App\Domain\Actions\Result;
use App\Domain\Assistant\StepLog\TurnSteps;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;

/**
 * Zapnutí a zrušení zákazu kontaktu (#1038) jako krok „udělal“ v deníku, stejně jako zpráva parťáka
 * ({@see MessageSteps}): řemeslník v přihrádce Co udělala Bára vidí, že zákazník Báře psát zakázal nebo dovolil,
 * u které místnosti a z kterého tahu. Původ nese tah a volání akce, výsledek jen místnost a změnu ({@see StepChange}),
 * ne text zákazníka. Krok vzniká jen při změně stavu; zápis, místo v rozhovoru a pojistku řeší {@see TurnSteps}.
 */
final readonly class RefusalStep
{
    public function __construct(private TurnSteps $steps) {}

    public function record(ToolRun $run, bool $refused, Result $result): void
    {
        if (! $result->ok() || ($result->data['changed'] ?? false) !== true) {
            return;
        }
        $turn = $run->turn;
        $change = $refused ? StepChange::ContactRefused : StepChange::ContactAllowed;

        $this->steps->record($turn, $run->actor(), "{$run->idempotencyKey}:step", fn (): RecordStep => new RecordStep(
            StepKind::Did,
            result: ['room_id' => $turn->subjectId, 'change' => $change->value],
            actionInvocationId: $result->invocationId,
            turnId: $turn->id,
        ));
    }
}
