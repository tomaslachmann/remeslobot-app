<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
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
 * s kódem, {@see self::of()}) i převzetí k odeslání ({@see ClaimMessage}, stažení s důvodem), takže zpráva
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
     * Všechna pravidla pro zařazení, zákaz první; `$topic` je téma zprávy ({@see self::agreement()}), nebo `null`.
     *
     * @param  list<string>  $also  lidé vedle člověka místnosti ({@see StopPeople})
     * @param  string|null  $jobId  zakázka, o které zpráva mluví ({@see self::agreement()})
     *
     * @throws ModelNotFoundException
     */
    public static function of(string $roomId, MessageOrigin $origin, bool $allowedWhenSilent, ?string $topic, array $also = [], ?string $jobId = null): ?self
    {
        return self::refusal($roomId, $origin, $also) ?? self::agreement($roomId, $origin, $topic, $jobId, $also) ?? self::silent($roomId, $allowedWhenSilent, $also);
    }

    /**
     * Pravidla pro zařazení zprávy se šablonou `$template` a tématem `$topic` (`QueueMessage`): jedna definice pro
     * zařazení i kartu schválení, která ukazuje, kudy zpráva půjde (#788). Dohoda rozhoduje podle tématu jen u šablony.
     * `$origin` je původ zprávy; původ pravidel z něj a z `$heldAsAssistant` určí {@see self::rulesOrigin()}. Vstup `$replyToId`
     * určuje příjemce, a tak i to, čí zákazy zprávu drží ({@see StopPeople::ofQueued()}). `$jobId` je zakázka, kterou zpráva
     * ponese, takže zařazení rozhodne stejně jako převzetí ({@see self::forbidding()}, #137).
     *
     * @throws ModelNotFoundException
     */
    public static function queued(string $roomId, MessageOrigin $origin, bool $heldAsAssistant, bool $allowedWhenSilent, ?string $template, ?string $topic, ?string $replyToId, ?string $jobId = null): ?self
    {
        $rules = self::rulesOrigin($origin, $heldAsAssistant);
        $also = app(StopPeople::class)->ofQueued($roomId, $replyToId, $heldAsAssistant);

        $released = self::released($heldAsAssistant, $allowedWhenSilent);

        return self::refusal($roomId, $rules, $also)
            ?? self::agreement($roomId, $rules, self::agreementTopic($template, self::storedTopic($template, $topic)), $jobId, $also, $released)
            ?? ($released ? null : self::silent($roomId, $allowedWhenSilent, $also));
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
        $rules = self::rulesOrigin($origin, $message->held_as_assistant);
        $also = app(StopPeople::class)->ofMessage($message);

        return self::refusal($message->room_id, $rules, $also)
            ?? self::agreement($message->room_id, $rules, self::agreementTopic($message->template, $message->topic), $message->job_id, $also, self::released($message->held_as_assistant, $message->allowed_when_silent));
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
        return self::silent($message->room_id, $message->allowed_when_silent, app(StopPeople::class)->ofMessage($message));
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
     * Dohoda „nikdy nezahajuj“ pro zákazníka místnosti (#260). Týká se jen zprávy s původem, který dohoda drží
     * ({@see MessageOrigin::stoppedByAgreement()}): té, kterou parťák zahajuje; odpověď, předání a zprávu řemeslníka
     * nedrží. `$topic` je téma zprávy, jméno oblasti ({@see TemplateArea}), které se zpráva týká: téma šablony
     * ({@see self::topicOf()}), nebo téma, které u vlastního textu označila Bára (zakladatel 22. 11. 2026: „Bára oblast
     * označí“). Zprávu bez známého tématu (`null` nebo oblast mimo seznam: vlastní text bez označení, šablona bez tématu,
     * šablona, kterou registr nezná, přejmenovaná oblast u zprávy ve frontě) drží každý zákaz
     * (orchestrátor 22. 11. 2026: „Při pochybnosti se zpráva zastaví“).
     *
     * `$jobId` je zakázka, o které zpráva mluví, nebo `null`: zprávu se zakázkou drží i dohoda na rozsahu té zakázky
     * (#260 b2), zprávu bez zakázky jen dohody zákazníka. Zakázku dává záznam, o kterém zpráva je (termín, faktura,
     * nabídka, dokument), jinak zakázka, nad kterou Bára myslí; nikdy text. Pojistky ji dostanou od nástroje, zařazení
     * a převzetí ze zprávy (`room_messages.job_id`, #137). Rozhodují dohody na jednom místě
     * ({@see Authorization}; jak zákaz drží zakázku a lidi v `$also`, říká `NeverInitiateJudge`); větu „proč“ dává dohoda,
     * která zakázala. Zprávu, kterou řemeslník svým „ano“ jednou pustil (`$released`, {@see self::released()}), zákaz
     * z dohody nedrží; říká to úkon ({@see Act::$releasedByMember}).
     *
     * @param  list<string>  $also
     *
     * @throws ModelNotFoundException
     */
    public static function agreement(string $roomId, MessageOrigin $origin, ?string $topic, ?string $jobId = null, array $also = [], bool $released = false): ?self
    {
        if (! $origin->stoppedByAgreement()) {
            return null;
        }
        $act = Act::initiatedMessage(null, $topic, $topic !== null, RoomCustomer::of($roomId), $also, $jobId);

        return self::forbidden(app(Authorization::class)->decide($released ? $act->withMemberRelease() : $act));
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
     * Téma, podle kterého o zprávě rozhodne dohoda „nikdy nezahajuj“ ({@see self::agreement()}): u šablony z kódu její
     * téma `$topic`, u vlastního textu (`$template` = `null`) vždy `null`, takže ho drží jakýkoli zákaz bez ohledu na téma,
     * které Bára označila (orchestrátor 23. 11. 2026). Důvod: kontrola smíšenou zprávu (termín a k tomu doplatek zálohy
     * s tématem `appointments`) na Haiku chytila jen v 1 ze 3 běhů (živý běh #1405) a karta schválení pro vlastní text
     * z myšlení ještě není. Označené téma se dál ukládá a kontrola ho ověřuje, pro budoucí kartu a pro záznam.
     *
     * TODO(#1281): s kartou vlastního textu (A4) půjde text v jiném tématu, než je zákaz, řemeslníkovi ke schválení místo
     * zastavení; schválená zpráva pak nesmí spadnout na `agreement_forbids`, schválení řemeslníka je pokyn.
     */
    public static function agreementTopic(?string $template, ?string $topic): ?string
    {
        return $template === null ? null : $topic;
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
