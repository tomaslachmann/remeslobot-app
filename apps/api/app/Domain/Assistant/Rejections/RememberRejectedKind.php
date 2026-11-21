<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\PreparesCue;
use App\Domain\Events\StoredEvent;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use RuntimeException;

/**
 * Řemeslník zahodil třetí návrh téhož druhu k témuž zákazníkovi za sebou: kód zapíše paměť s původem `observed`
 * „nenavrhovat tohle“ (#228, ADR 0044; nahrazuje samovypnutí pravidla po třech zahozeních z ADR 0032). Kód jen
 * pozná řadu a zapíše; kdy a jak se Bára řemeslníkovi ozve, posuzuje model v myslícím tahu nad vyřízením karty:
 * paměť je v jeho složce a instrukce říká, že to má řemeslníkovi jednou větou říct (`Watcher/instructions.md`).
 *
 * Běží jako příprava složky (`PreparesCue`) uvnitř spouštěče podnětů (`CueTrigger`), ve stejné transakci jako založení podnětu
 * a před probuzením tahu: tah paměť ve složce vždy najde, bez ohledu na pořadí konzumentů, workerů nebo odložení.
 *
 * Řada se počítá od zamítnutého návrhu, o jehož událost jde ({@see RejectionStreak::of()}), takže nezáleží na tom,
 * kdy se událost zpracuje. Paměť se zapíše, kdykoli je řada aspoň tři a stejná paměť zrovna neplatí: po zapomenutí
 * („už to neplatí“) se při dalším zamítnutí zapíše znovu, platná paměť se nezdvojí. Paměť nese český popis druhu
 * ({@see LabelsKind}), řemeslník ji vidí v Šuplíku; druh bez popisu paměť nezaloží.
 *
 * Paměť patří zákazníkovi subjektu návrhu; subjekt bez zákazníka (rozhovor řemeslníka) žádnou nezapíše.
 *
 * Okraj: karta z rozhovoru řemeslníka, která spustí tah tam (#761), myslící tah nezaloží, takže řemeslník větu
 * uslyší až později; paměť se zapíše vždy.
 */
final readonly class RememberRejectedKind implements PreparesCue
{
    /** Kolik zamítnutí za sebou se zapamatuje. */
    public const int THRESHOLD = 3;

    public function __construct(private RejectionStreak $streak, private ProposalSubjects $subjects, private Actions $actions) {}

    public function prepare(StoredEvent $event): void
    {
        /** @var array{outcome?: string} $payload */
        $payload = $event->payload;
        if (! $event->is(ProposalSettled::class) || ($payload['outcome'] ?? null) !== SettlementOutcome::Declined->value) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        $kind = $proposal === null ? null : $this->streak->kindOf($proposal);
        $label = $proposal === null ? null : $this->streak->labelOf($proposal);
        $personId = $proposal === null ? null : $this->subjects->get($proposal->subject_type)->customerId($proposal->subject_id);
        if ($proposal === null || $kind === null || $label === null || $personId === null) {
            return;
        }
        $text = self::text($label);

        if ($this->streak->of($proposal, $event, $kind) >= self::THRESHOLD && ! $this->remembered($personId, $text)) {
            $result = $this->actions->run(Actor::system($event->companyId), new RememberMemory(
                MemorySubject::Person->value, $personId, MemoryKind::Preference->value, $text, MemoryOrigin::Observed->value, originRef: $proposal->id,
            ), "rejected-kind:{$proposal->id}");

            // Odmítnutá akce nesmí zastavit podněty firmy (výjimka by to udělala), ale nesmí zmizet bez stopy.
            if (! $result->ok()) {
                report(new RuntimeException("Paměť o zahozeném druhu návrhu {$proposal->id} se nezapsala: {$result->reason}"));
            }
        }
    }

    /** Věta paměti; popis druhu je text modulu příkazu, ne volný text. */
    public static function text(string $label): string
    {
        return "Nenavrhovat {$label}: řemeslník u tohoto zákazníka třikrát za sebou zahodil takový návrh.";
    }

    private function remembered(string $personId, string $text): bool
    {
        return HeldMemories::for(MemoryAudience::firm())->where('person_id', $personId)->where('origin', MemoryOrigin::Observed)->where('text', $text)->exists();
    }
}
