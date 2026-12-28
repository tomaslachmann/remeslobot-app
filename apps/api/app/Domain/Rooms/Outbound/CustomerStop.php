<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Stops\InitiatedActs;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zastaví zprávu nastavení zákazníka místnosti? Jedno místo pravidel pro zařazení (`QueueMessage`, odmítnutí
 * s kódem, {@see self::queued()}) i převzetí k odeslání ({@see ClaimMessage}, stažení s důvodem), takže zpráva
 * zařazená před změnou neodejde, ať má jakýkoli původ:
 * - zákaz kontaktu (#1038, {@see self::refusal()}): zákazník řekl „nepište mi“ a zprávu s původem, který zákaz
 *   drží ({@see MessageOrigin::stoppedByContactRefusal()}), nedostane v žádném kanálu. Otázka řemeslníkovi k ní
 *   není, „Poslat i tak?“ by ji stáhlo znovu; převzetí ho proto kontroluje hned, před stářím, přeověřením
 *   a tichými hodinami, které by se řemeslníka ptaly zbytečně;
 * - režim „mluvím jen já“ (#1175, {@see self::silent()}): zpráva, která v něm ven nesmí (`allowed_when_silent`),
 *   se stáhne s otázkou téhož jména; převzetí ho kontroluje až po přeověření, ať se kartou nestane zpráva,
 *   kterou by přeověření tiše zahodilo.
 *
 * - dohoda „nikdy nezahajuj“ (#260, {@see self::agreement()}): zahajovanou zprávu, kterou platná dohoda pro zákazníka
 *   zakazuje, zákazník nedostane; kód {@see ClaimMessage::AGREEMENT_FORBIDS}, bez otázky řemeslníkovi (dohodu dal on).
 *   Převzetí ji kontroluje hned po zákazu kontaktu, ať se řemeslník na zprávu, která odejít nemůže, neptá.
 *
 * Vedle člověka místnosti drží zprávu stejnými pravidly i lidé v `$also` ({@see StopPeople}, #137): kontaktní osoba, které
 * zpráva v místnosti zákazníka jde, a zákazník, za kterého příjemce píše.
 *
 * Zákaz má přednost: šablona předání, kterou režim pouští, zákazníkovi se zákazem neodejde. Místnost bez člověka
 * (skryté číslo) nastavení nemá; dohodu pro celou firmu ano.
 *
 * Zprávu, kterou zahajuje Bára sama (`held_as_assistant`, i na pokyn řemeslníka nebo schválenou na kartě, #2064), drží
 * zákaz kontaktu a dohoda jako původ `assistant` při zařazení i převzetí ({@see self::rulesOrigin()}); tiché hodiny a strop
 * se dál řídí jejím původem. Když zákazy řemeslníka pustilo jeho „ano“ k téhle jedné zprávě ({@see self::released()}),
 * dohoda ani „mluvím jen já“ ji nedrží, zákaz kontaktu od zákazníka ano, až do převzetí.
 */
final readonly class CustomerStop
{
    private function __construct(
        /** Kód odmítnutí při zařazení a důvod stažení při převzetí. */
        public string $reason,
        /** Modul otázky řemeslníkovi, kterou stažení zakládá, nebo `null`. */
        public ?string $ask,
        public string $text,
        /** Kanonická věta dohody, která zprávu zastavila, nebo `null`. */
        public ?string $sentence = null,
        /** Čí zákaz to je: člověk místnosti, nebo někdo z `$also`; `null` u místnosti bez člověka. */
        public ?string $personId = null,
    ) {}

    /**
     * Pravidla pro zařazení zprávy se šablonou `$template` a tématem `$topic` (`QueueMessage`): jedna definice pro
     * zařazení, schválení karty i kartu, která ukazuje, kudy zpráva půjde (#788). Dohoda rozhoduje podle tématu jen u šablony.
     * `$origin` je původ zprávy; původ pravidel z něj a z `$heldAsAssistant` určí {@see self::rulesOrigin()}. Vstup `$replyToId`
     * určuje příjemce, a tak i to, čí zákazy zprávu drží ({@see InitiatedActs::queued()}). `$jobId` je zakázka, kterou zpráva
     * ponese, takže zařazení rozhodne stejně jako převzetí ({@see self::forbidding()}, #137).
     *
     * @throws ModelNotFoundException
     */
    public static function queued(string $roomId, MessageOrigin $origin, bool $heldAsAssistant, bool $allowedWhenSilent, ?string $template, ?string $topic, ?string $replyToId, ?string $jobId = null): ?self
    {
        $act = app(InitiatedActs::class)->queued($roomId, $replyToId, $heldAsAssistant, $template, self::storedTopic($template, $topic), $jobId);

        return self::stopping($roomId, self::rulesOrigin($origin, $heldAsAssistant), $act, $heldAsAssistant, $allowedWhenSilent)
            ?? (self::released($heldAsAssistant, $allowedWhenSilent) ? null : self::silent($roomId, $allowedWhenSilent, $act->others));
    }

    /**
     * Totéž pro zprávu s úkonem `$act`, který složil volající ({@see InitiatedActs::ownText()}): schválení karty
     * s vlastním textem rozhoduje nad týmž úkonem jako nástroj, který kartu založil. Zprávu zahajuje Bára.
     *
     * @throws ModelNotFoundException
     */
    public static function ofAct(string $roomId, Act $act, bool $allowedWhenSilent): ?self
    {
        return self::stopping($roomId, app(MessageOrigins::class)->of(InitiatedBy::Assistant), $act, true, $allowedWhenSilent)
            ?? self::silent($roomId, $allowedWhenSilent, $act->others);
    }

    /**
     * Pustilo zákazy řemeslníka (dohodu „nikdy nezahajuj“ a „mluvím jen já“) jeho „ano“ k téhle zprávě (#2064; zakladatel
     * 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“)? Pozná se podle dvou údajů zprávy naráz: drží se podle pravidel
     * Báry, a přesto smí ven v „mluvím jen já“. Jiný obsah oba nemá ({@see ApprovedReply::allowedWhenSilent()}).
     */
    private static function released(bool $heldAsAssistant, bool $allowedWhenSilent): bool
    {
        return $heldAsAssistant && $allowedWhenSilent;
    }

    /** Téma zprávy (#260), které zařazení uloží: téma šablony, jinak téma označené Bárou. */
    public static function storedTopic(?string $template, ?string $topic): ?string
    {
        return $template === null ? $topic : self::topicOf($template);
    }

    /**
     * Původ, podle kterého o zprávě rozhodne zákaz kontaktu a dohoda „nikdy nezahajuj“: u zprávy, kterou zahajuje Bára sama
     * (`$heldAsAssistant`, {@see OutboundContent::heldAsAssistant()}), `assistant`, jako když ji píše bez pokynu
     * (stejné pravidlo jako pojistky tahu řemeslníka a schválení vlastního textu, #2064); jinak původ zprávy `$origin`.
     */
    public static function rulesOrigin(MessageOrigin $origin, bool $heldAsAssistant): MessageOrigin
    {
        return $heldAsAssistant ? app(MessageOrigins::class)->of(InitiatedBy::Assistant) : $origin;
    }

    /**
     * Zákaz kontaktu a dohoda „nikdy nezahajuj“, jak drží zprávu `$message` ve frontě s původem `$origin` (#2064): jedna
     * definice pro převzetí ({@see ClaimMessage}) i výčet zpráv, které po zákazu neodejdou ({@see Stops\StoppedQueue}).
     *
     * @throws ModelNotFoundException
     */
    public static function forbidding(RoomMessage $message, MessageOrigin $origin): ?self
    {
        return self::stopping($message->room_id, self::rulesOrigin($origin, $message->held_as_assistant), self::actOf($message), $message->held_as_assistant, $message->allowed_when_silent);
    }

    /**
     * Zákaz kontaktu a zákaz z dohod pro zprávu s úkonem `$act` ({@see InitiatedActs}) a původem pravidel `$rules`, ve
     * stejném pořadí při zařazení i převzetí. Lidé vedle člověka místnosti jsou lidé úkonu.
     *
     * @throws ModelNotFoundException
     */
    private static function stopping(string $roomId, MessageOrigin $rules, Act $act, bool $heldAsAssistant, bool $allowedWhenSilent): ?self
    {
        return self::refusal($roomId, $rules, $act->others)
            ?? self::agreement($rules, self::released($heldAsAssistant, $allowedWhenSilent) ? $act->withMemberRelease() : $act);
    }

    /** Úkon uložené zprávy ({@see InitiatedActs::queued()}); nese i lidi, kteří ji drží vedle člověka místnosti. */
    private static function actOf(RoomMessage $message): Act
    {
        return app(InitiatedActs::class)->queued($message->room_id, $message->reply_to_id, $message->held_as_assistant, $message->template, $message->topic, $message->job_id);
    }

    /**
     * Lidé `$also` ve stejném pořadí: příjemce je první, takže dohoda pro celou firmu patří jemu, ne zákazníkovi místnosti.
     *
     * @param  list<string>  $also
     * @return list<Person>
     */
    private static function people(array $also): array
    {
        return $also === [] ? [] : array_values(Person::query()->whereIn('id', $also)->get()->sortBy(fn (Person $person): int|false => array_search($person->id, $also, true))->all());
    }

    /** „Mluvím jen já“ pro zprávu ve frontě, u které se ptá převzetí ({@see self::silent()}). */
    public static function silencing(RoomMessage $message): ?self
    {
        return self::silent($message->room_id, $message->allowed_when_silent, self::actOf($message)->others);
    }

    /**
     * Dohoda „odpovědi mi napřed ukaž“ (#1446) uzavřená, když odpověď už čekala ve frontě s původem `$origin`. Drží jen volnou
     * odpověď Báry: šablonu, zprávu, kterou zahajuje sama, ani text, který řemeslník viděl na kartě (`allowed_when_silent`)
     * nebo potvrdil („Poslat i tak“), ne.
     *
     * @throws ModelNotFoundException
     */
    public static function unshown(RoomMessage $message, MessageOrigin $origin): ?self
    {
        if (! $origin->answersCustomer() || $message->template !== null || $message->held_as_assistant || $message->allowed_when_silent || $message->confirmed_at !== null) {
            return null;
        }

        return self::shownFirst($message->room_id, $message->reply_to_id);
    }

    /**
     * Chce řemeslník Bářinu odpověď na vstup `$replyToId` v místnosti `$roomId` nejdřív vidět (#1446)? Jedna definice pro bránu
     * tahu, která ji pošle na kartu, i pro frontu ({@see self::unshown()}). Rozhodují dohody ({@see Authorization}) pro
     * příjemce (kontaktní osobu, {@see StopPeople}) i zákazníka místnosti; větu „proč“ dává dohoda, která rozhodla.
     *
     * @throws ModelNotFoundException
     */
    public static function shownFirst(string $roomId, ?string $replyToId): ?self
    {
        $also = app(StopPeople::class)->ofQueued($roomId, $replyToId, heldAsAssistant: false);
        $decision = app(Authorization::class)->decide(Act::reply(RoomCustomer::of($roomId), $also));
        $asks = $decision->execution === Execution::RequireApproval ? $decision->reason(Execution::RequireApproval) : null;

        return $asks === null ? null
            : new self(ClaimMessage::REPLY_SHOWN_FIRST, ClaimMessage::REPLY_SHOWN_FIRST, "Odpověď chce řemeslník nejdřív vidět: {$asks->rule->sentence}", $asks->rule->sentence, $asks->personId);
    }

    /**
     * @param  list<string>  $also
     *
     * @throws ModelNotFoundException
     */
    public static function refusal(string $roomId, MessageOrigin $origin, array $also = []): ?self
    {
        $refusing = $origin->stoppedByContactRefusal() ? array_find([...$also, RoomCustomer::of($roomId)], fn (?string $id): bool => $id !== null && RoomCustomer::personRefused($id)) : null;

        return $refusing === null ? null
            : new self(ClaimMessage::CONTACT_REFUSED, null, 'Zákazník nechce, aby mu parťák sám psal: odpoví mu, jen když napíše nebo zavolá sám.', personId: $refusing);
    }

    /**
     * Zákaz z dohod (#260) pro zprávu s úkonem `$act`, který ze zprávy složí {@see InitiatedActs}: téma, zakázka, lidé,
     * jistota rozsahu i puštění řemeslníkem ({@see Act::$releasedByMember}, {@see self::released()}) jsou v něm. Týká se
     * jen zprávy s původem, který dohoda drží ({@see MessageOrigin::stoppedByAgreement()}): té, kterou parťák zahajuje;
     * odpověď, předání a zprávu řemeslníka nedrží. Rozhodují dohody na jednom místě ({@see Authorization}); větu „proč“
     * dává dohoda, která zakázala. Zprávu bez známého tématu drží každý zákaz (orchestrátor 22. 11. 2026: „Při
     * pochybnosti se zpráva zastaví“), vlastní text bez zakázky i zákaz na kterékoli otevřené zakázce zákazníka
     * (ADR 0051, invariant 2).
     */
    public static function agreement(MessageOrigin $origin, Act $act): ?self
    {
        return $origin->stoppedByAgreement() ? self::forbidden(app(Authorization::class)->decide($act)) : null;
    }

    /**
     * Zastavení zprávy, kterou rozhodnutí dohod `$decision` zakazuje, nebo `null`: pro toho, kdo o zprávě rozhodl sám nad
     * celým úkonem (vlastní text Báry, `OwnTextAgreement`). Větu „proč“ dává první dohoda, která zakázala.
     */
    public static function forbidden(Decision $decision): ?self
    {
        $forbids = $decision->denial();

        return $forbids === null ? null
            : new self(ClaimMessage::AGREEMENT_FORBIDS, null, "Tomuhle zákazníkovi parťák sám nepíše, řemeslník to s ním má domluvené: {$forbids->rule->sentence}", $forbids->rule->sentence, $forbids->personId);
    }

    /**
     * Jméno oblasti zprávy se šablonou `$template` ({@see MessageTemplate::topic()}), nebo `null`: zpráva bez šablony,
     * šablona bez tématu a šablona, kterou registr nezná (převzetí kvůli ní nespadne).
     */
    public static function topicOf(?string $template): ?string
    {
        $topic = $template === null ? null : app(MessageTemplates::class)->find($template)?->topic();

        return $topic === null ? null : app(TemplateAreas::class)->ofClass($topic)?->name();
    }

    /**
     * @param  list<string>  $also
     *
     * @throws ModelNotFoundException
     */
    public static function silent(string $roomId, bool $allowedWhenSilent, array $also = []): ?self
    {
        $people = $allowedWhenSilent ? [] : [...self::people($also), RoomCustomer::person($roomId)];
        $silent = array_find($people, fn (?Person $person): bool => $person !== null && RoomCustomer::silentPerson($person));

        return $silent === null ? null
            : new self(ClaimMessage::SILENT_MODE, ClaimMessage::SILENT_MODE, 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.', personId: $silent->id);
    }
}
