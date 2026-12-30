<?php

namespace App\Domain\Assistant\Modes\Watcher\Answers;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\AnsweredCards;
use App\Domain\Assistant\Modes\Watcher\WatcherMode;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerCuesThinkingType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Člen firmy, jehož odpověď na kartu Hlídače je pokynem pro tenhle myslící tah (#1927, návrh v #1914; zakladatel
 * 11. 12. 2026: „ty asi nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“). Tah Hlídače
 * čte i text zákazníka, takže jedná na straně zákazníka ({@see WatcherMode::actor()}); pokynem člena v něm je jen jeho
 * odpověď na vlastní kartu. Ověřuje to kód, ne model (model jen tvrdí, na kterou kartu navazuje):
 *
 * - podnět karty vzal právě tenhle tah ({@see AnsweredCards}, `assistant_cues.turn_id`), výsledek je `answered`;
 * - kartu založil myslící tah a je to druh, jehož odpověď myšlení čeká ({@see AnswerCuesThinkingType});
 * - odpověděl člověk (`answered_by`), ne dohoda za něj ({@see Answer::BY_AGREEMENT});
 * - karta je nad zakázkou volání, nebo nad místností jejího zákazníka; u dokladu bez zakázky (ADR 0002, #1520) nad
 *   místností zákazníka z volání.
 *
 * Členství ověří až `Actions::run` (`not_a_member`): mezi odpovědí a tahem mohl člen odejít.
 */
final readonly class AnsweringMember
{
    public function __construct(private AnsweredCards $answered, private ProposalTypes $types, private ProposalSubjects $subjects, private TurnOrigins $origins) {}

    /**
     * ID člena, za kterého smí volání nad zakázkou `$jobId` (bez zakázky nad zákazníkem `$personId`) po odpovědi na kartu
     * `$cardId` jednat, nebo `null`.
     */
    public function of(AssistantTurn $turn, string $cardId, string $jobId, ?string $personId = null): ?string
    {
        $concerns = match (true) {
            Str::isUuid($jobId) => fn (Proposal $card): bool => $this->concernsJob($card, strtolower($jobId)),
            $jobId === '' && $personId !== null && Str::isUuid($personId) => fn (Proposal $card): bool => $this->concernsPerson($card, $personId),
            default => null,
        };
        if (! Str::isUuid($cardId) || $concerns === null) {
            return null;
        }

        // Brána i provedení se ptají mimo kontext firmy; RLS by karty i podněty schovala.
        return CompanyContext::run($turn->companyId, function () use ($turn, $cardId, $concerns): ?string {
            foreach ($this->answered->of($turn->id) as $card) {
                if (strtolower($card->id) === strtolower($cardId) && $this->answeredByMember($card) && $concerns($card)) {
                    return $card->answered_by;
                }
            }

            return null;
        });
    }

    /**
     * ID člena, jehož odpověď na kartu Hlídače nad místností `$roomId` (nebo nad subjektem s toutéž místností zákazníka,
     * třeba zakázkou) tenhle tah vzal, nebo `null`. Vlastní text zákazníkovi v takovém tahu předává pokyn nebo slova
     * člena, ne zprávu, kterou Bára zahajuje sama (#2023): dohoda „zeptej se“ ho nedrží a člen ho ví, takže oznámení
     * nedostane. Ověřuje totéž co {@see of()}, jen bez karty a zakázky z argumentů volání.
     */
    public function ofRoom(AssistantTurn $turn, string $roomId): ?string
    {
        return CompanyContext::run($turn->companyId, fn (): ?string => $this->answeredIn($turn, $roomId)[0]->answered_by ?? null);
    }

    /**
     * Zakázka, nad kterou Bára položila otázku, jejíž odpověď tenhle tah vzal ({@see self::ofRoom()}): říká ji záznam karty,
     * takže slova člena jsou o ní. `null`, když otázka nad zakázkou nebyla, nebo jsou odpovědi o různých.
     */
    public function jobOfRoom(AssistantTurn $turn, string $roomId): ?string
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $roomId): ?string {
            $jobs = array_values(array_unique(array_map(
                fn (Proposal $card): ?string => self::ownJob($card) ?? $this->origins->jobOf((string) $card->turn_id),
                $this->answeredIn($turn, $roomId),
            )));

            return count($jobs) === 1 ? $jobs[0] : null;
        });
    }

    /** @return list<Proposal> karty nad místností `$roomId`, jejichž odpověď od člena tah vzal */
    private function answeredIn(AssistantTurn $turn, string $roomId): array
    {
        return array_values(array_filter($this->answered->of($turn->id), function (Proposal $card) use ($roomId): bool {
            $room = $this->subjects->find($card->subject_type)?->roomIds([$card->subject_id])[$card->subject_id] ?? null;

            return $this->answeredByMember($card) && $room !== null && strtolower($room) === strtolower($roomId);
        }));
    }

    private function answeredByMember(Proposal $card): bool
    {
        return $card->outcome === SettlementOutcome::Answered
            && $this->types->find($card->type) instanceof AnswerCuesThinkingType
            && $card->answered_by !== null
            && ! Answer::byAgreement($card->answer ?? [])
            && $card->turn_id !== null && $this->origins->fromThinking($card->turn_id);
    }

    /**
     * Karta nad místností zákazníka `$personId`; staré ID sloučeného člověka vede na výsledného, stejně jako zápis
     * (`PersonTargets::byId()`).
     */
    private function concernsPerson(Proposal $card, string $personId): bool
    {
        if ($card->subject_type !== RoomSubject::NAME) {
            return false;
        }
        $owner = Room::query()->whereKey($card->subject_id)->value('person_id');

        return is_string($owner) && strtolower($owner) === strtolower(PersonMerge::currentId($personId));
    }

    private static function ownJob(Proposal $card): ?string
    {
        return $card->subject_type === JobSubject::NAME ? strtolower($card->subject_id) : null;
    }

    /** Karta nad zakázkou `$jobId`, nebo nad místností jejího zákazníka (zákazník bez místnosti ji nemá). */
    private function concernsJob(Proposal $card, string $jobId): bool
    {
        $own = self::ownJob($card);
        if ($own !== null) {
            return $own === $jobId;
        }
        $room = $this->subjects->get(JobSubject::NAME)->roomIds([$jobId])[$jobId] ?? null;

        return $card->subject_type === RoomSubject::NAME && $room !== null && strtolower($room) === strtolower($card->subject_id);
    }
}
