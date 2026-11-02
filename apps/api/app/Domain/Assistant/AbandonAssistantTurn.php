<?php

namespace App\Domain\Assistant;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Throwable;

/**
 * Ukončení běžícího tahu zálohou ve frontě `assistant` (V1 review #157): zákazník dostane od
 * režimu šablonu předání, řemeslník návrh předání s odkazy (co kdo chtěl, co se mělo stát)
 * a tah skončí `failed`. Pod stejným zámkem subjektu jako {@see RunAssistantTurn}; job, který
 * najde tah už skončený, nic neudělá. Po ukončení pošle job na vstupy, které mezitím přišly.
 *
 * Pokusy jako {@see RunAssistantTurn} (čekání na zámek pokus nespotřebuje navždy, výjimky drží
 * `#[MaxExceptions]`). Když selže i záloha (třeba návrh nejde založit), po posledním pokusu
 * tah ukončí bez předání ({@see failed()}), aby místnost nezůstala zablokovaná.
 */
#[MaxExceptions(3)]
final class AbandonAssistantTurn implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
        public FallbackReason $reason,
    ) {
        $this->onQueue('assistant');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new SubjectLock($this->companyId, $this->subjectType, $this->subjectId)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(AssistantTurns $turns): void
    {
        if ($turns->abandon($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->reason)) {
            dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        app(AssistantTurns::class)->end($this->companyId, $this->subjectType, $this->subjectId, $this->reason);
    }
}
