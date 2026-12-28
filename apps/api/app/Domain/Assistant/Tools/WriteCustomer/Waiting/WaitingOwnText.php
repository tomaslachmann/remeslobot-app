<?php

namespace App\Domain\Assistant\Tools\WriteCustomer\Waiting;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\InitiatedMessage\Writing\BanRelease;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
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
use App\Domain\Proposals\RelayedAnswers;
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
 * Stejně ji zastaví odpověď řemeslníka, která se zákazníkovi právě předává, a zpráva, která z ní čeká na řemeslníka, ať ji
 * založil navazující tah, nebo provedení odpovědi (po slevě ťuknutím karta „Poslat nabídku?“): jedna odpověď řemeslníka má
 * k zákazníkovi jednoho odesílatele a ostatní po tu dobu mlčí ({@see AnswerRelay}, #1819; zakladatel 24. 12. 2026: „Ano,
 * opravit hned jako jádro (Doporučeno)“). Živě k jedné slevě čekaly dvě skoro stejné zprávy, jedna z tahu řemeslníka
 * a druhá z navazujícího tahu, nebo zpráva „slevu udělá“ vedle karty s nabídkou.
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

    /**
     * Odpověď řemeslníka se zákazníkovi teprve předává ({@see AnswerRelay::running()}): fakt pro tah řemeslníka i Hlídače,
     * že zpráva chybou nepropadla a odpověď má svého odesílatele (živě po „Nic neodešlo“ Bára řemeslníkovi tvrdila, že ji
     * systém odmítl a neví proč). Znění čeká na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string RELAYING = 'Odpověď řemeslníka tomuhle zákazníkovi předáš sama v samostatné zprávě podle jeho slov. Ta se teprve připravuje a možná počká na řemeslníkův souhlas, takže netvrď, že ji zákazník má. Tahle by byla druhá, proto nevznikla; nic se nepokazilo a znovu ji psát netřeba. Řemeslníkovi stačí říct, že jeho odpověď zákazníkovi předáš, ne že ji má. Jestli mu chtěl napsat ještě něco jiného, to v ní není a samo neodejde: napíšeš to, až bude tahle odpověď vyřízená.';

    /**
     * Čekající zpráva vznikla z odpovědi řemeslníka `%s` a nese ji zákazníkovi: fakt za {@see self::WAITS} (živě Bára
     * o nabídce se slevou, kterou řemeslník ťukl, řekla „sleva v ní není“ a Hlídač se na tu slevu zeptal znovu). Znění čeká
     * na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string FROM_ANSWER = 'Ta zpráva vznikla z odpovědi řemeslníka „%s“: co odpověděl, už v ní je a zákazník to dostane v ní.';

    public function __construct(private ContactThread $thread, private AnswerRelay $relay, private RelayedAnswers $answers) {}

    /**
     * Proč zpráva příjemci `$target` neodejde ani se nepřipraví: pojistky a zákaz z dohod (`$ruling`) modulu psaní `$writing`, pak čekající
     * zpráva; `null`, když smí. Se zákazem `$release`, který smí řemeslník pro tuhle zprávu pustit ({@see CustomerWriting::release()}), zprávu modul psaní nedrží. Čte ve firmě tahu. Pokus odmítnutí nespotřebuje ({@see AttemptFailure::Refusal}).
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string, job_proposed?: bool}  $target
     */
    public function refusal(CustomerWriting $writing, ToolCall $call, ToolRun $run, array $target, OwnTextRuling $ruling, ?BanRelease $release = null): ?ToolOutcome
    {
        $refusal = $release === null ? $writing->refusal($call, $run, $target, $ruling) : null;

        return $refusal === null
            ? $this->waiting($target['room_id'], $target['person_id']) ?? $this->relayed($run, $target['room_id'], $target['person_id'])
            : ToolOutcome::error($refusal)->failedAs(AttemptFailure::Refusal);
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

    /**
     * Fakt o odpovědi řemeslníka zákazníkovi místnosti `$room`: teprve se předává, nebo z ní čeká zpráva na řemeslníka
     * ({@see AnswerRelay}); `null`, když nic takového není. Kontaktní osobě v téže místnosti ta zpráva nejde, tu nedrží.
     */
    private function relayed(ToolRun $run, string $room, ?string $personId): ?ToolOutcome
    {
        if ($this->thread->contact($room, $personId) !== null) {
            return null;
        }
        if ($this->relay->running($run->turn->companyId, $room, AssistantMode::Customer)) {
            return ToolOutcome::error(self::RELAYING)->failedAs(AttemptFailure::Refusal);
        }
        $waiting = $this->relay->waiting($run->turn->companyId, $room)[0] ?? null;
        if ($waiting === null) {
            return null;
        }
        $said = $waiting['answer']->answerWords();

        $fact = sprintf(self::WAITS, (string) $this->answers->messageOf($waiting['card']), WaitingStepNote::sentence($waiting['card']), sprintf(ToolOutcome::CARD_ID, $waiting['card']->id))
            .($said === null ? '' : ' '.sprintf(self::FROM_ANSWER, $said));

        return ToolOutcome::error($fact)->failedAs(AttemptFailure::Refusal)->about($waiting['card']->id);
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
