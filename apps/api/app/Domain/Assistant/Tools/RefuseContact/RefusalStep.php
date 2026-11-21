<?php

namespace App\Domain\Assistant\Tools\RefuseContact;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Throwable;

/**
 * Zapnutí a zrušení zákazu kontaktu (#1038) jako krok „udělal“ v deníku, stejně jako zpráva parťáka
 * ({@see MessageSteps}): řemeslník v přihrádce Co udělala Bára vidí, že zákazník
 * Báře psát zakázal nebo dovolil, u které místnosti a z kterého tahu. Původ nese tah a volání akce, výsledek
 * jen místnost a změnu ({@see StepChange}), ne text zákazníka. Krok vzniká jen při změně stavu; místo
 * v rozhovoru má toho, za koho Bára v tahu jednala, v tahu strany zákazníka vlastníka firmy
 * ({@see StepEntries::place()}). Deník je stopa, ne podmínka tahu: když zápis selže, zaloguje se a tah jde dál.
 */
final readonly class RefusalStep
{
    public function __construct(private Steps $steps, private StepEntries $entries) {}

    public function record(ToolRun $run, bool $refused, Result $result): void
    {
        if (! $result->ok() || ($result->data['changed'] ?? false) !== true) {
            return;
        }
        try {
            $this->write($run, $refused ? StepChange::ContactRefused : StepChange::ContactAllowed, $result);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function write(ToolRun $run, StepChange $change, Result $result): void
    {
        $turn = $run->turn;
        $step = $this->steps->record(Actor::system($turn->companyId), new RecordStep(
            StepKind::Did,
            result: ['room_id' => $turn->subjectId, 'change' => $change->value],
            actionInvocationId: $result->invocationId,
            turnId: $turn->id,
        ), "{$run->idempotencyKey}:step");
        $stepId = $step->data['step_id'] ?? null;
        $member = $run->actor()->assistsUser() ? $run->actor()->id : null;

        if (is_string($stepId)) {
            $this->entries->place($turn->companyId, $member, $stepId, $member === null ? null : $turn->id);
        }
    }
}
