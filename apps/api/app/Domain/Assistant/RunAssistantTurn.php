<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Throwable;

/**
 * Job tahu parťáka nad subjektem ve frontě režimu ({@see TurnMode::queue()}; návrh §1.3, souběh H4; #118).
 *
 * - Pro jeden subjekt firmy běží nejvýš jeden job ({@see SubjectLock}). Druhý podnět čeká:
 *   job se vrátí do fronty a zkusí to znovu, nezahodí se.
 * - Opakuje se podle `retryUntil()`, ne podle počtu pokusů: pád workeru (SIGKILL, OOM) pokus
 *   spotřebuje, ale tah má pokračovat. Výjimky (selhání modelu) drží `#[MaxExceptions]`
 *   a backoff fronty, aby se placené volání neopakovalo dokola.
 * - Vlastní timeout nemá, platí timeout fronty režimu. Bez `#[FailOnTimeout]`: tah, který
 *   timeout přerušil, další pokus obnoví od posledního kroku.
 * - Po vyčerpání pokusů ({@see failed()}) uklidí job {@see RecoverAssistantTurn} pod stejným
 *   zámkem: selhaný tah (z {@see TurnFailed}) ukončí zálohou jen tento a jen v tomtéž pokusu;
 *   bez tahu (vypršel ve frontě) nechá běžící tah převzít, poprvé zapamatuje hranici vstupů
 *   a zkusí nový tah, podruhé předá řemeslníkovi vstupy do hranice. Řetěz selhání počítá
 *   `$round` a má strop.
 *
 * Jeden job je jeden tah. Když po něm zůstaly nezodpovězené vstupy (přišly během tahu),
 * odešle job pro další tah ({@see RecoverAssistantTurn::next()}: tytéž nezabrané vstupy jako
 * další kolo řetězu).
 *
 * Rozpracovaný tah jiného režimu, o který se stará jeho job ({@see AssistantTurns::foreignRunning()}),
 * job nepřebírá, ať doběhne ve frontě svého režimu s jejím timeoutem a backoffem (#1093): jednou
 * za život jobu pošle job jeho režimu a sám se vrací do fronty jako při obsazeném zámku. Tah, jehož
 * job se déle nevrátil, převezme jako dřív, ať odpověď zákazníkovi nezávisí na workeru Hlídače.
 */
#[MaxExceptions(3)]
final class RunAssistantTurn implements ShouldQueue, SubjectTurnJob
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
    ) {
        $this->onQueue(app(TurnModes::class)->of($mode)->queue());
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
        $foreign = $turns->foreignRunning($this->companyId, $this->subjectType, $this->subjectId, $this->mode);

        if ($foreign !== null) {
            if ($this->attempts() === 1) {
                dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $foreign));
            }
            $this->release(SubjectLock::WAIT);

            return;
        }
        if ($turns->run($this->companyId, $this->subjectType, $this->subjectId, $this->mode)) {
            (new RecoverAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode, round: $this->round, untilInputId: $this->untilInputId))->next();
        }
    }

    /**
     * Vyčerpané pokusy: úklid předá samostatný job. Selhal-li tah, nese jeho ID a pokus; jinak
     * (`MaxAttemptsExceededException` po čekání ve frontě nebo na zámek, pád před založením
     * tahu) žádný tah neukončí.
     */
    public function failed(?Throwable $exception = null): void
    {
        $turn = $exception instanceof TurnFailed ? $exception : null;

        dispatch(new RecoverAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turn?->turnId, $turn?->attempt, $this->round, $this->untilInputId));
    }
}
