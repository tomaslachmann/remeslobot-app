<?php

namespace App\Domain\Rooms\Outbound\Questions\Limit;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\Actions\RequeueOverInitiatedLimit;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\RoomMessage;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Strop zahajovaných zpráv stáhl zprávu do místnosti: otázka řemeslníkovi (rozhodnutí
 * zakladatele 3. 11. 2026, bod 3). V jedné místnosti je nejvýš jedna otevřená karta (#685):
 * otevřená karta téhož dne zůstává a míří dál na svou zprávu, karta z dřívějšího dne se stáhne
 * a nahradí ji nová, takže včerejší zpráva už odejít nemůže (stažená karta nemá souhlas,
 * {@see RequeueOverInitiatedLimit}). Moje rozhodnutí (implementace, #685): obyčejné stažení
 * a nová karta, ne {@see Proposals::supersede()}: kartu s příkazem nesmí nahradit otázka parťáka
 * (`QuestionContent::supersedable`). Po odpovědi (#665) dostane další stažení vlastní otázku;
 * klíč za zprávu a pokus drží opakované zpracování téhož stažení na jediné otázce. Den je ten,
 * za který převzetí počítalo strop; nese ho událost stažení (review #186, kolo 3, O2).
 *
 * Karta nese text zprávy (`withdrawal.text`, #685), její kanál (`withdrawal.channel`, #547) a adresu příjemce v něm
 * (`withdrawal.address`, #788, číslo nebo e-mail: stejná cesta jako odeslání, {@see ReachableChannels::addressIn()}),
 * aby řemeslník věděl, s čím a kudy souhlasí. Adresa chybí, když ji kanál nemá nebo ji člověk nemá.
 */
final readonly class LimitQuestion implements WithdrawalQuestion
{
    public const string NAME = InitiatedLimit::NAME;

    public function __construct(private Proposals $proposals, private PendingProposals $pending, private ReachableChannels $reachable) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function keyPrefix(string $messageId): string
    {
        return "outbound:limit:{$messageId}:";
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return new CardsClosedNote;
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result
    {
        $day = $localDate ?? throw new LogicException("Stažení zprávy {$message->id} stropem nenese den.");
        // Zámek na místnost, ne na den: souběžná stažení z různých dnů by jinak nechala dvě karty.
        TransactionLock::acquire('outbound_limit_question', "{$message->company_id}:{$message->room_id}");
        $key = $this->keyPrefix($message->id).$attempt;
        $actor = Actor::assistant($message->company_id);
        $waiting = false;

        foreach ($this->openCards($message->room_id) as $card) {
            if ($card->payload['local_date'] >= $day) {
                $waiting = true;

                continue;
            }
            // Odpověď, která kartu předběhla, stažení odmítne (`already_decided`): karta už otevřená není.
            $this->proposals->withdraw($actor, $card->id, "{$key}:replaces:{$card->id}");
        }
        if ($waiting) {
            return null;
        }

        // TODO(#73): text zprávy v obsahu návrhu i ve vstupu `RaiseProposal` (`action_invocations.input`) smaže až redakce při výmazu člověka.
        return $this->proposals->raise($actor, new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            [
                'kind' => InitiatedLimitContent::NAME,
                'local_date' => $day,
                'limit' => InitiatedLimit::PER_DAY,
                'withdrawal' => ['message_id' => $message->id, 'attempt' => $attempt, 'text' => $message->body, 'channel' => $message->channel, ...$this->address($message)],
            ],
            $key,
        ));
    }

    /** @return list<Proposal> otevřené karty stropu v místnosti */
    private function openCards(string $roomId): array
    {
        $questions = $this->pending->of(new SubjectRef(RoomSubject::NAME, $roomId), QuestionType::NAME);

        return array_values(array_filter($questions, fn (Proposal $question) => ($question->payload['kind'] ?? null) === InitiatedLimitContent::NAME));
    }

    /**
     * Adresa příjemce zprávy v jejím kanálu pro obsah karty; bez adresy prázdné pole, ne `null` (obsah karty
     * `null` u textu nezná).
     *
     * @return array{address?: string}
     */
    private function address(RoomMessage $message): array
    {
        $recipient = Addressee::recipient($message->company_id, $message->room_id, $message->reply_to_id);
        $address = CompanyContext::run($message->company_id, fn (): ?string => $this->reachable->addressIn($message->channel, $recipient));

        return $address === null ? [] : ['address' => $address];
    }
}
