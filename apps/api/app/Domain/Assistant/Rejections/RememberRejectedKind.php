<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Řemeslník zahodil třetí návrh téhož druhu k témuž zákazníkovi za sebou: kód zapíše paměť s původem `observed`
 * „nenavrhovat tohle“ (#228, ADR 0044; nahrazuje samovypnutí pravidla po třech zahozeních z ADR 0032). Kód jen
 * pozná řadu a zapíše; kdy a jak se Bára řemeslníkovi ozve, posuzuje model v myslícím tahu nad vyřízením karty:
 * paměť je v jeho složce a instrukce říká, že to má řemeslníkovi jednou větou říct (`Watcher/instructions.md`).
 *
 * Paměť patří zákazníkovi subjektu návrhu; subjekt bez zákazníka (rozhovor řemeslníka) žádnou nezapíše. Čtvrté
 * a další zamítnutí paměť nezdvojí: řada se pozná jen při třetím, a když už stejná paměť platí, nezapíše se znovu.
 * Zapomenutou paměť (řemeslník změnil názor) další tři zamítnutí zapíšou znovu. Konzument logu: klíč zápisu je
 * návrh, opakování události nic nezdvojí.
 *
 * Okraj: karta z rozhovoru řemeslníka, která spustí tah tam (#761), myslící tah nezaloží, takže řemeslník větu
 * uslyší až v dalším rozhovoru; paměť se zapíše vždy.
 */
final readonly class RememberRejectedKind implements Consumer
{
    /** Kolik zamítnutí za sebou se zapamatuje. */
    public const int THRESHOLD = 3;

    public function __construct(private RejectionStreak $streak, private ProposalSubjects $subjects, private Actions $actions) {}

    public function name(): string
    {
        return 'assistant.remember_rejected_kind';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        /** @var array{outcome?: string} $payload */
        $payload = $event->payload;
        if (! $event->is(ProposalSettled::class) || ($payload['outcome'] ?? null) !== SettlementOutcome::Declined->value) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        $kind = $proposal === null ? null : $this->streak->kindOf($proposal);
        $personId = $proposal === null ? null : $this->subjects->get($proposal->subject_type)->customerId($proposal->subject_id);
        if ($proposal === null || $kind === null || $personId === null) {
            return;
        }
        $subject = new SubjectRef($proposal->subject_type, $proposal->subject_id);
        $text = self::text($kind);

        if ($this->streak->of($subject, $proposal->type, $kind) === self::THRESHOLD && ! $this->remembered($personId, $text)) {
            $this->actions->run(Actor::system($event->companyId), new RememberMemory(
                MemorySubject::Person->value, $personId, MemoryKind::Preference->value, $text, MemoryOrigin::Observed->value, originRef: $proposal->id,
            ), "rejected-kind:{$proposal->id}");
        }
    }

    /** Věta paměti; druh je identifikátor příkazu, ne volný text. */
    public static function text(string $kind): string
    {
        return "Nenavrhovat „{$kind}“: řemeslník u tohoto zákazníka třikrát za sebou zahodil návrh tohoto druhu.";
    }

    private function remembered(string $personId, string $text): bool
    {
        return HeldMemories::for(MemoryAudience::firm())->where('person_id', $personId)->where('origin', MemoryOrigin::Observed)->where('text', $text)->exists();
    }
}
