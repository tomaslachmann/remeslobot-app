<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Waiting;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Vlastní zpráva Báry, která příjemci čeká na ano řemeslníka z dřívějšího tahu, zastaví každou další témuž příjemci (#2064,
 * review #2172 kolo 3 S1): po „ukaž mi to nejdřív“ a pak „radši v devět“ by jinak nová zpráva odešla hned a stará s osmou
 * by zůstala ke schválení. Platí bez ohledu na dohodu, režim i cestu: ptá se jí nový text ({@see WriteCustomerTool}) i nedoručená
 * zpráva jiným kanálem ({@see UndeliveredResend}), obě přes {@see refusal()}. Druhé volání v témž tahu hlídá modul psaní.
 *
 * Zákazník a jeho kontaktní osoba v téže místnosti (#137) jsou dva příjemci: čekající zpráva jednoho druhého nezastaví.
 *
 * Model dostane fakt: co čeká, na co a id, kterým to vyřídí (jeho odpověď, nebo stažení); potom další zpráva projde.
 * Odmítnutí čekající zprávu řemeslníkovi předkládá ({@see ToolOutcome::about()}): Bára po něm mluví o ní, takže jeho „Ano.“
 * v další větě patří jí. Živé přehrání #2311 k6: bez toho „Ano.“ odmítla hranice odpovědi větou a řemeslník souhlasil třikrát.
 */
final readonly class WaitingOwnText
{
    /** `%1$s` je znění čekající zprávy, `%2$s` na co čeká ({@see WaitingStepNote::sentence()}), `%3$s` id. TODO(#746): bez evalu. */
    public const string WAITS = 'Nic neodešlo. Tomuhle zákazníkovi už je připravená zpráva „%1$s“ a ta ještě neodešla. %2$s Dokud se nevyřídí, další zpráva mu neodejde. %3$s';

    public function __construct(private ContactThread $thread) {}

    /**
     * Proč zpráva příjemci `$target` neodejde ani se nepřipraví: pojistky a dohoda modulu psaní `$writing`, pak čekající
     * zpráva; `null`, když smí. Čte ve firmě tahu. Pokus odmítnutí nespotřebuje ({@see AttemptFailure::Refusal}).
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     */
    public function refusal(CustomerWriting $writing, ToolCall $call, ToolRun $run, array $target, ?string $topic): ?ToolOutcome
    {
        $refusal = $writing->refusal($call, $run, $target, $topic);

        return $refusal === null ? $this->waiting($target['room_id'], $target['person_id']) : ToolOutcome::error($refusal)->failedAs(AttemptFailure::Refusal);
    }

    /**
     * Zamítl už řemeslník znovu poslat zprávu `$message` (karta s jejím zněním `$text` založená po ní)? Z vlastní iniciativy
     * mu ji Bára podruhé nepředloží ani nepošle; na jeho pokyn (`tradesman`) může. Porovnává se celý text, ne jazyk.
     */
    public function declined(RoomMessage $message, string $roomId, string $text): bool
    {
        return self::ownTexts($roomId)->where('payload->command->input->reply->text', $text)
            ->where('outcome', SettlementOutcome::Declined)->where('created_at', '>=', $message->created_at)->exists();
    }

    /** Zpráva, na kterou text karty `$card` odpovídá a která určuje příjemce ({@see ContactThread}); `null` = člověk místnosti. */
    public static function replyTo(Proposal $card): ?string
    {
        $input = data_get($card->payload, 'command.input.reply_to_input_id');

        return is_string($input) ? $input : null;
    }

    /**
     * Nejnovější karta s vlastním textem Báry příjemci `$personId` v místnosti `$room`, čekající i vyřízená, která splní
     * `$which`; `null`, když taková není.
     *
     * @param  Closure(Proposal): bool  $which
     */
    public function latest(string $room, ?string $personId, Closure $which): ?Proposal
    {
        return self::ownTexts($room)->orderByDesc('created_at')->orderByDesc('id')->get()
            ->first(fn (Proposal $card): bool => $which($card) && $this->thread->goesTo($room, self::replyTo($card), $personId));
    }

    /**
     * Fakt o nejstarší čekající vlastní zprávě příjemci `$personId` v místnosti `$room` (i v místnostech s ní sloučených),
     * u kontaktní osoby i v její vlastní, nebo `null`.
     */
    private function waiting(string $room, ?string $personId): ?ToolOutcome
    {
        $own = $this->thread->contact($room, $personId) === null ? null : RoomCustomer::roomIdOfPerson((string) $personId);
        $card = $this->oldest($room, $personId) ?? ($own === null ? null : $this->oldest($own, $personId));
        if ($card === null) {
            return null;
        }
        /** @var array{command: array{input: array{reply: array{text: string}}}} $payload tvar hlídá {@see OwnTextReply::validate()} */
        $payload = $card->payload;

        return ToolOutcome::error(sprintf(self::WAITS, $payload['command']['input']['reply']['text'], WaitingStepNote::sentence($card), sprintf(ToolOutcome::CARD_ID, $card->id)))
            ->failedAs(AttemptFailure::Refusal)->about($card->id);
    }

    /** Nejstarší čekající vlastní zpráva příjemci `$personId` v místnosti `$room`. */
    private function oldest(string $room, ?string $personId): ?Proposal
    {
        return self::ownTexts($room)->whereIn('status', ProposalStatus::open())->orderBy('created_at')->orderBy('id')->get()
            ->first(fn (Proposal $card): bool => $this->thread->goesTo($room, self::replyTo($card), $personId));
    }

    /**
     * Karty s vlastním textem Báry v místnosti `$room` (i sloučených), čekající i vyřízené.
     *
     * @return Builder<Proposal>
     */
    private static function ownTexts(string $room): Builder
    {
        return RoomSubject::in($room)->where('payload->command->type', CustomerReplyCommand::NAME)->where('payload->command->input->content', OwnTextReply::NAME);
    }
}
