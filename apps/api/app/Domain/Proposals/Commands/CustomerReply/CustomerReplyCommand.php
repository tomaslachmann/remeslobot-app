<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Proposals\Commands\ActsUnderAgreement;
use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\CustomerReply\Contents\GrantedContent;
use App\Domain\Proposals\Commands\CustomerReply\Contents\LiftsBans;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContent;
use App\Domain\Proposals\Commands\CustomerReply\Contents\ReplyContents;
use App\Domain\Proposals\Commands\DecisionWords;
use App\Domain\Proposals\Commands\DescribesDecision;
use App\Domain\Proposals\Commands\FailureFactsCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Commands\ReleasesBans;
use App\Domain\Proposals\Commands\RoutesMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\TypeAuthorization;
use App\Support\Json\JsonObjects;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Odpověď zákazníkovi ke schválení (návrh §1.4, §2.4): po souhlasu ji exekutor předá odchozí
 * zprávě do místnosti, které návrh patří, s původem `initiated_by` určeným při vzniku návrhu
 * (rozhovor se zákazníkem `reply`, řemeslník, Hlídač i karta od kódu `tradesman`). Původ
 * je v obsahu návrhu, takže ho kryje otisk i podpis a po vzniku se změnit nedá. Odesílá
 * parťák (`Actor::assistant`), schvalující řemeslník je v datech zprávy.
 *
 * Původ z obsahu je jen tvrzení parťáka. Platí, jen když ho dovolí tah, který návrh založil
 * ({@see TurnOrigins}; u karty od kódu obsah, {@see ReplyRoute::origin()}), a `reply` navíc jen s `reply_to_input_id`; jinak se zpráva bere jako
 * `assistant` (zeď 22–06, tiché hodiny, strop). Rozhodnutí zakladatele 3. 11. 2026 (review
 * #186): „Kód podle vzniku“.
 *
 * Nepovinný `channel` je kanál na přání zákazníka nebo řemeslníka („napište mi SMS“, #1593); pozná to model,
 * návrh ho jen nese a karta ho ukáže. Odejde jen jím, a jen když jím jde zprávu při odeslání doručit (`$reachableOnly`),
 * jinak hranice vrátí odmítnutí `unreachable_channel` a návrh skončí `failed`.
 *
 * Zprávu předá stejnou hranicí jako tah ({@see CustomerOutbox}): kanál, persona a oznámení AI
 * platí i pro schválenou odpověď. Vstup místnosti, na který odpověď odpovídá
 * (`reply_to_input_id`, z tahu, který návrh založil), určí kanál; `null` (Hlídač, diktát bez
 * vstupu zákazníka) = kanál poslední příchozí zprávy. Zmizí-li vstup do provedení (výmaz člověka,
 * #73), hranice vrátí odmítnutí `input_gone` (bez příchozí zprávy `no_reply_channel`) a návrh
 * skončí `failed`. Zpráva bez vstupu a bez kanálu jde člověku, který ještě nenapsal, na jeho zapsaný kontakt
 * ({@see PersonContact::firstChannel()}, #1926, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl
 * jinak.“), když její původ karta dokládá: za řemeslníka i od Hlídače (#1936, zakladatel: „Ano, stejná pravidla jako vždy (Doporučeno)“). Původ, který
 * karta nedoložila (text parťáka bez tahu, z tahu zákazníka nebo cizí firmy), první zprávu nepošle. Odchozí zprávy (#36) v transakci exekutora zprávu jen zařadí, odešle ji
 * dispečer po commitu (kontrakt {@see DeferredCommand::execute()}).
 *
 * Co odpověď nese, je obsah z registru ({@see ReplyContents}, #227) podle nepovinného `content`; bez něj je to
 * napsaná odpověď (`written`), jak ji karta nesla vždy. Obsah ověří odpověď při vzniku karty a před odesláním
 * řekne, jestli to, o co se opírá, pořád platí: odpověď s tvrzeními (karta z `reply_customer`, #630) i zpráva ze
 * šablony z myšlení se ověří znovu. Když něco přestalo platit, zpráva neodejde, příkaz vrátí odmítnutí
 * `claims_changed` s důvodem, návrh skončí „neprovedeno“ a schvalujícímu se Bára ozve v jeho rozhovoru (#823).
 * Registr se bere z kontejneru až tady: ověření sahá na scoped služby a příkaz drží registr, který žije celý běh
 * workeru (`TurnToolsGraphTest`).
 *
 * V noci nabídne vedle „Poslat“ i „Ráno v …“ ({@see OffersMorning}, #465): odpověď pak počká na začátek
 * okna zpráv firmy jako držená tichými hodinami a do té doby jde vrátit. Ráno odejde, i když
 * zákazník mezitím napsal (rozhodnutí zakladatele 18. 11. 2026: „Nepřeověřovat“); s cenou nabídky, která už neplatí, ne
 * (25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“).
 */
final readonly class CustomerReplyCommand implements ActsUnderAgreement, AnswersCustomerMessage, CarriesMessageText, DescribesDecision, FailureFactsCommand, GrantedByAgreement, InformsCustomer, LabelsKind, OffersAutonomy, OffersMorning, ReleasesBans, RoutesMessage
{
    public const string NAME = 'customer_reply';

    /** Kód odmítnutí odpovědi, jejíž tvrzení mezi kartou a schválením přestala platit (#630). */
    public const string CLAIMS_CHANGED = 'claims_changed';

    /** Obsah odpovědi bez `content`: napsaná odpověď (text, případně s tvrzeními). */
    public const string WRITTEN = 'written';

    public function __construct(private CustomerOutbox $outbox, private Channels $channels, private MessageOrigins $messageOrigins, private ReplyRoute $replyRoute) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'odpověď zákazníkovi';
    }

    /**
     * Příkaz pro odpověď na kartě: jediné místo, kde se skládá jeho vstup. UUID v tvrzeních ukládá malými písmeny
     * jako odchozí zprávy, aby čekající kartu s tvrzením šlo najít přesnou shodou (#793).
     *
     * @param  array<string, mixed>  $reply  odpověď v tvaru obsahu `$content` (bez něj v tvaru `reply_customer`)
     * @param  string|null  $content  obsah odpovědi z registru ({@see ReplyContents}); `null` = napsaná odpověď
     * @param  string|null  $channel  kanál na přání (#1593); `null` = výchozí pravidlo kanálu
     */
    public static function call(InitiatedBy $initiatedBy, array $reply, ?string $replyToInputId, ?string $content = null, ?string $channel = null): CommandCall
    {
        $claims = JsonObjects::listed($reply['claims'] ?? null);
        $stored = $claims === [] ? $reply : [...$reply, 'claims' => JsonObjects::canonicalUuids($claims)];

        return new CommandCall(self::NAME, ['initiated_by' => $initiatedBy->value, 'reply' => $stored, 'reply_to_input_id' => $replyToInputId, ...($content === null ? [] : ['content' => $content]), ...($channel === null ? [] : ['channel' => $channel])]);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['initiated_by', 'reply', 'reply_to_input_id'], ['channel', 'content'], 'invalid_payload');
        if (array_key_exists('channel', $input)) {
            PayloadFields::oneOf($input, 'channel', $this->channels->names(), 'invalid_payload');
        }
        if (array_key_exists('content', $input)) {
            PayloadFields::oneOf($input, 'content', app(ReplyContents::class)->names(), 'invalid_payload');
        }
        PayloadFields::id($input, 'reply_to_input_id', 'invalid_payload', nullable: true);
        PayloadFields::oneOf($input, 'initiated_by', array_column(InitiatedBy::cases(), 'value'), 'invalid_payload');
        $reply = PayloadFields::object($input, 'reply', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Odpověď zákazníkovi patří do místnosti.');
        }
        $replyTo = $input['reply_to_input_id'];

        if (is_string($replyTo) && ! $this->outbox->canReplyTo($subject->id, $replyTo)) {
            throw new Rejection('invalid_payload', 'Vstup, na který odpověď odpovídá, není příchozí zpráva místnosti.');
        }
        self::content($input)->validate($reply, is_string($replyTo) ? $replyTo : null);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    /** Vstup odpovědi z rozhovoru (`reply`); u zprávy, kterou zahajujeme, určuje vstup jen příjemce (kontaktní osoba, #137), odpovědí není. */
    public function customerInputId(array $input): ?string
    {
        /** @var string|null validate() hlídá UUID */
        return ($input['initiated_by'] ?? null) === InitiatedBy::Reply->value ? $input['reply_to_input_id'] ?? null : null;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::assistant($command->companyId);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{initiated_by: string, reply: array<string, mixed>, reply_to_input_id: string|null, channel?: string, content?: string} $input */
        $input = $command->input;
        $content = self::content($input);
        $refusal = $content->refusal($command, $input['reply'], $input['reply_to_input_id']);

        if ($refusal !== null) {
            return new Result(Outcome::Rejected, null, ['code' => self::CLAIMS_CHANGED], $refusal);
        }

        return $content instanceof GrantedContent && $content->grantedActions($input['reply']) !== []
            ? $this->sendGranted($actor, $command, $content, $input['reply'])
            : $this->send($actor, $command, $content, $input['reply']);
    }

    /** @param  array<string, mixed>  $reply  odpověď, jak má odejít */
    private function send(Actor $actor, ApprovedCommand $command, ReplyContent $content, array $reply): Result
    {
        /** @var array{initiated_by: string, reply: array<string, mixed>, reply_to_input_id: string|null, channel?: string, content?: string} $input */
        $input = $command->input;
        $turnId = Proposal::query()->find($command->proposalId)?->turn_id;
        $origin = $this->replyRoute->origin($input, $turnId) ?? InitiatedBy::Assistant;
        $delivery = $content->delivery($command, $reply);
        $via = $this->replyRoute->via($input, $command->subject->id, $turnId, $origin);
        $consent = Answer::byAgreement($command->answer) ? Consent::Agreement : $delivery['consent'] ?? Consent::Member;

        return $this->outbox->send(
            $actor,
            $command->subject->id,
            new ApprovedReply($command->proposalId, $reply, $command->approvedBy, $content->writtenByTradesman($this->messageOrigins->of($origin)), $delivery['valid_until'], $delivery['held_as_assistant'] ?? false, $delivery['released_by_tradesman'] ?? false),
            $origin, $consent,
            $delivery['key'],
            $input['reply_to_input_id'],
            $via,
            reachableOnly: $via !== null,
            waitsForWindow: ($command->answer[self::ANSWER] ?? false) === true,
            jobId: $this->replyRoute->jobId($input, $turnId),
            jobConfirmed: ReplyRoute::jobConfirmed($input, $consent),
        );
    }

    /**
     * Zpráva, před kterou příkaz za řemeslníka, který kartu schválil, provede akce obsahu (dokument #2288). Všechno je
     * v jednom uloženém bodě: odmítne-li zprávu akce nebo hranice odchozích zpráv, vrátí se i vydaný odkaz do portálu,
     * jinak by platil, i když nic neodešlo (stejné pravidlo má {@see PortalMessages}).
     *
     * @param  array<string, mixed>  $reply  ověřená odpověď
     */
    private function sendGranted(Actor $actor, ApprovedCommand $command, GrantedContent $content, array $reply): Result
    {
        $passed = fn (Result $result): Result => $result->ok() ? $result
            : throw new Rejection($result->rejectionCode($result->outcome->value), $result->reason ?? 'Zpráva neodešla.', $result->data);

        DB::beginTransaction();
        try {
            foreach ($content->grantedActions($reply) as $at => $action) {
                $passed(app(Actions::class)->run(Actor::onBehalfOfTradesman($command->companyId, $command->approvedBy), $action, "{$command->idempotencyKey}:granted:{$at}"));
            }
            $sent = $passed($this->send($actor, $command, $content, $content->released($command, $reply)));
            DB::commit();

            return $sent;
        } catch (Rejection $rejection) {
            DB::rollBack();

            return Result::rejected($rejection);
        } catch (Throwable $failure) {
            DB::rollBack();

            throw $failure;
        }
    }

    public function unseenBans(array $input, Proposal $proposal): array
    {
        $content = self::content($input);

        return $content instanceof LiftsBans ? $content->unseenBans($input, $proposal->subject_id, $proposal->turn_id) : [];
    }

    /**
     * Kudy by odpověď odešla teď ({@see ReplyRoute::of()}), a tím kanál a adresu na kartě (#788); `null` i tehdy, když by
     * ji schválení odmítlo už podle obsahu ({@see ReplyRoute::delivery()}).
     */
    public function route(array $input, Proposal $proposal): ?MessageRoute
    {
        $outgoing = $this->outgoing($input, $proposal);

        return $outgoing === null ? null : $this->replyRoute->of($input, $proposal, ...$outgoing);
    }

    /**
     * Zpráva, akce obsahu před ní (poslání dokumentu) a údaje, o kterých mluví (částka faktury): o každém rozhoduje dohoda
     * zvlášť. `null`, když by ji schválení odmítlo už podle obsahu. Zprávu, kterou řemeslník pouští proti vlastní dohodě,
     * by žádná dohoda sama neposlala: karta se ptá jen na ni, důvod má ve své větě a trvalé povolení nenabízí.
     */
    public function acts(array $input, Proposal $proposal): ?array
    {
        $outgoing = $this->outgoing($input, $proposal);
        if ($outgoing === null) {
            return null;
        }
        [$reply, $consent] = $outgoing;
        if ($consent === Consent::MemberException) {
            return [];
        }
        $types = app(TypeAuthorization::class);
        /** @var array{reply: array<string, mixed>} $input ověřený vstup */
        $claims = app(ApprovedClaims::class)->acts(JsonObjects::listed($input['reply']['claims'] ?? null), RoomCustomer::of($proposal->subject_id));

        return array_values(array_filter([$this->replyRoute->act($input, $proposal, $reply, $proposal->subject_id, topic: is_string($input['reply']['topic'] ?? null) ? $input['reply']['topic'] : null), ...array_map(fn (Action $action): ?Act => $types->actOf($action), $this->grantedActions($input)), ...$claims]));
    }

    /**
     * Zpráva a souhlas, jak by je schválení teď předalo odchozím zprávám; `null`, když by ji odmítlo podle obsahu ({@see ReplyRoute::delivery()}).
     *
     * @param  array<string, mixed>  $input
     * @return array{ApprovedReply, Consent}|null
     */
    private function outgoing(array $input, Proposal $proposal): ?array
    {
        $delivery = $this->replyRoute->delivery($input, $proposal);

        return $delivery === null ? null : [new ApprovedReply($proposal->id, $delivery['reply'], '', heldAsAssistant: $delivery['held_as_assistant'] ?? false, releasedByTradesman: $delivery['released_by_tradesman'] ?? false), $delivery['consent'] ?? Consent::Member];
    }

    /**
     * Ráno jen u odpovědi, kterou tiché hodiny samy nedrží (odpověď zákazníkovi, zpráva na pokyn
     * řemeslníka, i z myšlení): zprávu s původem `assistant` drží i bez volby, „Poslat“ by tedy znamenalo totéž. Ani u zprávy, která
     * ráno už neplatí (`valid_until` obsahu, #2064): zrušení termínu na 7:00 by v 8:00 přišlo pozdě.
     * Původ se určí stejně jako při odeslání ({@see ReplyRoute::origin()}). Okno je okno schválené odpovědi. Výpočet
     * se bere z kontejneru až tady: sahá na svátky, scoped službu, a příkaz drží registr celý běh workeru.
     */
    public function morning(array $input, Proposal $proposal): ?CarbonImmutable
    {
        $origin = $this->replyRoute->origin($input, $proposal->turn_id);
        $at = app(MorningSend::class)->forCompany($proposal->company_id, ApprovedReply::WINDOW);
        if ($at === null || $origin === null || $this->messageOrigins->of($origin)->heldByQuietHours()) {
            return null;
        }

        return MorningSend::tooLate($at, $this->replyRoute->validUntil($input, $proposal)) ? null : $at;
    }

    /**
     * Kdy odejde odpověď, kterou karta s odpovědí `$answer` pošle jako následek svého úkonu bez volby „Ráno v …“ (krok
     * řetězu, {@see MorningSend::followUpAt()}); `null` = hned. Okno je okno schválené odpovědi, se kterým ji tenhle příkaz zařadí.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function followUpAt(string $companyId, array $answer): ?CarbonImmutable
    {
        return app(MorningSend::class)->followUpAt($companyId, ApprovedReply::WINDOW, Answer::byAgreement($answer));
    }

    public function ensureMorningPossible(array $input, Proposal $proposal): void
    {
        app(MorningSend::class)->ensureOpen($proposal->company_id, ApprovedReply::WINDOW, $this->replyRoute->validUntil($input, $proposal));
    }

    /** Odpověď nese ID návrhu (`proposal_id`), čeká-li ještě na okno zpráv. */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable
    {
        return app(ApprovedMessages::class)->heldUntil($proposal->id);
    }

    public function failureFacts(array $calls): array
    {
        $rooms = RoomCustomer::ofRooms(array_values(array_unique(array_map(
            fn (array $call): string => $call['subject']->id,
            $calls,
        ))));
        $facts = [];
        foreach ($calls as $id => $call) {
            $customer = $rooms[$call['subject']->id]['customer'] ?? null;
            $name = $customer?->shownName();
            $text = $this->messageText($call['input']);
            $approved = $text === null ? null : CustomerMessages::shortened($text, ApprovedMessages::MAX_LENGTH);
            $facts[$id] = [
                ...($name === null ? [] : ['customer' => $name]),
                ...($approved === null ? [] : ['approved_message' => $approved]),
                // Zkrácený text Bára nesmí převyprávět jako celý.
                ...($approved !== null && $approved !== $text ? ['approved_message_truncated' => true] : []),
            ];
        }

        return $facts;
    }

    /** O kartě smí rozhodnout dohoda, jen když obsah před zprávou provede akci (dokument #2288). */
    public function grantedActions(array $input): array
    {
        /** @var array{reply: array<string, mixed>} $input ověřený vstup */
        $content = self::content($input);

        return $content instanceof GrantedContent ? $content->grantedActions($input['reply']) : [];
    }

    public function messageWindows(array $input): array
    {
        return [ApprovedReply::WINDOW];
    }

    /** Karta, kterou smí vyřídit dohoda ({@see self::grantedActions()}), nese vlastní text Báry a ten platnost nemá. */
    public function mustKnowBy(array $input): array
    {
        return [];
    }

    /** „Příště se neptat“ říká obsah odpovědi (#488). */
    public function offeredAutonomy(array $input): ?array
    {
        /** @var array{reply: array<string, mixed>} $input ověřený vstup */
        $content = self::content($input);

        return $content instanceof OffersAutonomy ? $content->offeredAutonomy($input['reply']) : null;
    }

    /** Napsaný text odpovědi (`message_if_approved`, #1990); odpověď šablonou ani poškozený vstup text nemají. */
    public function messageText(array $input): ?string
    {
        return is_array($input['reply'] ?? null) && is_string($text = $input['reply']['text'] ?? null) && trim($text) !== '' ? $text : null;
    }

    /** Tvary jména jsou data od modelu; bez 4. pádu jméno stojí samo v závorce a nic se neskloňuje. */
    public function decisionWords(SubjectRef $subject): DecisionWords
    {
        $customer = RoomCustomer::ofRooms([$subject->id])[$subject->id]['customer'] ?? null;
        $name = $customer?->shownName();
        $whom = $customer?->name_forms['accusative'] ?? ($name === null ? 'zákazníka' : "zákazníka ({$name})");

        return new DecisionWords("Odpověď pro {$whom}", 'schválenou', 'zamítnutou', 'zrušenou', 'odeslat se ji nepovedlo');
    }

    /**
     * Obsah odpovědi podle `content` vstupu, bez něj napsaná odpověď; neznámý obsah odmítne už `validate()`.
     *
     * @param  array<string, mixed>  $input
     */
    public static function content(array $input): ReplyContent
    {
        $content = $input['content'] ?? self::WRITTEN;

        return app(ReplyContents::class)->get(is_string($content) ? $content : self::WRITTEN);
    }
}
