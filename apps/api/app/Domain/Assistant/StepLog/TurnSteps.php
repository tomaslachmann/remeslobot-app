<?php

namespace App\Domain\Assistant\StepLog;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\Steps;
use Closure;
use Throwable;

/**
 * Krok v deníku, který zapisuje tah (CONTEXT: Krok, Deník): jedno místo pro zápis s původem a pro místo kroku
 * v rozhovoru. Krok zapíše systém firmy tahu pod klíčem `$key` jednou: obnovený tah ho najde pod klíčem a nepřepíše
 * (manažer v #291, 1. kolo recenze #984). Místo v rozhovoru má ten, za koho Bára v tahu jednala; v tahu bez člena
 * (rozhovor se zákazníkem) vlastník firmy bez odkazu na tah ({@see StepEntries::place()}). Deník je stopa, ne podmínka
 * tahu: když zápis selže, zaloguje se a tah jde dál.
 */
final readonly class TurnSteps
{
    public function __construct(private Steps $steps, private StepEntries $entries) {}

    /**
     * Krok z `$step` (bez něj, když vrátí `null`, nic) pod klíčem `$key` za tah `$turn`, ve kterém jednal aktér `$actor`.
     * Krok se skládá až uvnitř pojistky, takže ani chyba při jeho skládání tah nezastaví.
     *
     * @param  Closure(): ?RecordStep  $step
     */
    public function record(AssistantTurn $turn, Actor $actor, string $key, Closure $step): void
    {
        try {
            $this->write($turn, $actor, $key, $step);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  Closure(): ?RecordStep  $step */
    private function write(AssistantTurn $turn, Actor $actor, string $key, Closure $step): void
    {
        $system = Actor::system($turn->companyId);
        $stepId = $this->steps->recordedUnder($system, $key);

        if ($stepId === null) {
            $record = $step();
            $stepId = $record === null ? null : $this->steps->record($system, $record, $key)->data['step_id'] ?? null;
        }
        $member = $actor->assistsUser() ? $actor->id : null;

        if (is_string($stepId)) {
            $this->entries->place($turn->companyId, $member, $stepId, $member === null ? null : $turn->id);
        }
    }
}
