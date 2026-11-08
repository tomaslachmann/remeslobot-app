<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Throwable;

/**
 * Job tahu parťáka nad subjektem ve frontě `assistant` (návrh §1.3, souběh H4; #118).
 *
 * - Pro jeden subjekt firmy běží nejvýš jeden job ({@see SubjectLock}). Druhý podnět čeká:
 *   job se vrátí do fronty a zkusí to znovu, nezahodí se.
 * - Opakuje se podle `retryUntil()`, ne podle počtu pokusů: pád workeru (SIGKILL, OOM) pokus
 *   spotřebuje, ale tah má pokračovat. Výjimky (selhání modelu) drží `#[MaxExceptions]`
 *   a backoff fronty, aby se placené volání neopakovalo dokola.
 * - Vlastní timeout nemá, platí timeout fronty `assistant`. Bez `#[FailOnTimeout]`: tah, který
 *   timeout přerušil, další pokus obnoví od posledního kroku.
 * - Po vyčerpání pokusů ({@see failed()}) uklidí job {@see RecoverAssistantTurn} pod stejným
 *   zámkem: selhaný tah (z {@see TurnFailed}) ukončí zálohou jen tento a jen v tomtéž pokusu;
 *   bez tahu (vypršel ve frontě) nechá běžící tah převzít, poprvé zapamatuje hranici vstupů
 *   a zkusí nový tah, podruhé předá řemeslníkovi vstupy do hranice. Řetěz selhání počítá
 *   `$round` a má strop.
 *
 * Jeden job je jeden tah. Když po něm zůstaly nezodpovězené vstupy (přišly během tahu),
 * odešle job pro další tah.
 *
 * S `$followUpOf` job nejdřív založí navazující tah k návrhu ({@see CustomerFollowUp}). Když na
 * subjektu běží jiný tah, dokončí ten a pošle se znovu, navazující tah se neztratí.
 */
#[MaxExceptions(3)]
final class RunAssistantTurn implements ShouldQueue
{
    use Queueable;

    /** Jak dlouho od odeslání smí job čekat a opakovat se. */
    public const int RETRY_MINUTES = 10;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
        /** Kolo řetězu selhání ({@see RecoverAssistantTurn}); nový podnět začíná od nuly. */
        public int $round = 0,
        /** Hranice vstupů z prvního vypršení ({@see RecoverAssistantTurn}); nový podnět ji nemá. */
        public ?string $untilInputId = null,
        /** Návrh, na který má navázat tah pro zákazníka ({@see CustomerFollowUp}). */
        public ?string $followUpOf = null,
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
        return now()->addMinutes(self::RETRY_MINUTES);
    }

    public function handle(AssistantTurns $turns): void
    {
        $waiting = $this->followUpOf !== null && ! app(CustomerFollowUp::class)->start($this->companyId, $this->mode, $this->subjectType, $this->subjectId, $this->followUpOf);
        $more = $turns->run($this->companyId, $this->subjectType, $this->subjectId, $this->mode);

        if ($waiting) {
            dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode, followUpOf: $this->followUpOf));
        } elseif ($more) {
            dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
        }
    }

    /**
     * Vyčerpané pokusy: úklid předá samostatný job. Selhal-li tah, nese jeho ID a pokus; jinak
     * (`MaxAttemptsExceededException` po čekání ve frontě nebo na zámek, pád před založením
     * tahu) žádný tah neukončí. Navazující tah, který ani nezačal, zkusí další kolo se zpožděním:
     * žádný vstup subjektu ho nedrží, úklid by o něm nevěděl.
     */
    public function failed(?Throwable $exception = null): void
    {
        $turn = $exception instanceof TurnFailed ? $exception : null;

        if ($turn === null && $this->followUpOf !== null && $this->round < RecoverAssistantTurn::ROUNDS) {
            $next = $this->round + 1;
            dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $next, followUpOf: $this->followUpOf))->delay(RecoverAssistantTurn::delayAfter($next));

            return;
        }

        dispatch(new RecoverAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turn?->turnId, $turn?->attempt, $this->round, $this->untilInputId));
    }
}
