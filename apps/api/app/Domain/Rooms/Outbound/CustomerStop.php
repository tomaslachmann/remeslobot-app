<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonImmutable;
use Closure;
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
 * - dohody (#260, {@see self::agreement()}): zahajovanou zprávu, kterou platné dohody zakazují, zákazník nedostane; kód {@see ClaimMessage::AGREEMENT_FORBIDS}, bez otázky řemeslníkovi (dohodu dal on).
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
 * dohoda ani „mluvím jen já“ ji nedrží, zákaz kontaktu od zákazníka ano, až do převzetí. Pustilo jen zákazy, které
 * v tu chvíli platily: dohodu, která začala platit až potom, drží fronta jako u každé schválené zprávy ({@see self::banSince()}).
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
        /** Zákaz platí jen pro něco, čeho se zpráva týkat může, ale neví se to ({@see RuleTarget::$possible}: jedna ze zakázek zákazníka). */
        public bool $possible = false,
    ) {}

    /**
     * Všechna pravidla pro zprávu, kterou Bára zahajuje, zákaz první; zprávu popisují `$template`, `$topic` a `$about`
     * ({@see self::agreement()}).
     *
     * @param  list<string>  $also  lidé vedle člověka místnosti ({@see StopPeople})
     *
     * @throws ModelNotFoundException
     */
    public static function of(string $roomId, MessageOrigin $origin, bool $allowedWhenSilent, ?string $template, ?string $topic, array $also = [], ?EntityRef $about = null): ?self
    {
        return self::refusal($roomId, $origin, $also) ?? self::agreement($roomId, $origin, $template, $about, $also, $topic) ?? self::silent($roomId, $allowedWhenSilent, $also);
    }

    /**
     * Pravidla pro zařazení zprávy (`QueueMessage`): jedna definice pro
     * zařazení i kartu schválení, která ukazuje, kudy zpráva půjde (#788). `$origin` je původ zprávy; původ pravidel
     * z něj a z `$heldAsAssistant` určí {@see self::rulesOrigin()}. Vstup `$replyToId` určuje příjemce, a tak i to, čí
     * zákazy zprávu drží ({@see StopPeople::ofQueued()}). O dohodách
     * rozhoduje úkon zprávy `$act` ({@see MessageActs::queued()}), který zařazení se zprávou uloží, takže převzetí
     * rozhodne nad týmž ({@see self::forbidding()}).
     *
     * @throws ModelNotFoundException
     */
    public static function queued(string $roomId, MessageOrigin $origin, bool $heldAsAssistant, bool $allowedWhenSilent, ?string $replyToId, ?Act $act): ?self
    {
        $rules = self::rulesOrigin($origin, $heldAsAssistant);
        $also = app(StopPeople::class)->ofQueued($roomId, $replyToId, $heldAsAssistant);

        return self::refusal($roomId, $rules, $also)
            ?? self::forbidden($act, fn (): ?self => self::silent($roomId, $allowedWhenSilent, $also))
            ?? (self::released($heldAsAssistant, $allowedWhenSilent) ? null : self::silent($roomId, $allowedWhenSilent, $also));
    }

    /**
     * Pustilo zákazy řemeslníka (dohodu „nikdy nezahajuj“ a „mluvím jen já“) jeho „ano“ k téhle zprávě (#2064; zakladatel
     * 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“)? Pozná se podle dvou údajů zprávy naráz: drží se podle pravidel
     * Báry, a přesto smí ven v „mluvím jen já“. Jiný obsah oba nemá ({@see ApprovedReply::allowedWhenSilent()}). Úkon
     * zprávy to nese jako výjimku člena ({@see Consent::MemberException}): schválení nemění, kdo zprávu zahájil.
     */
    public static function released(bool $heldAsAssistant, bool $allowedWhenSilent): bool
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
     * Zákaz kontaktu a dohody, jak drží zprávu `$message` ve frontě s původem `$origin` (#2064): jedna definice pro
     * převzetí ({@see ClaimMessage}) i výčet zpráv, které po zákazu neodejdou ({@see Stops\StoppedQueue}). Dohody
     * rozhodují nad úkonem, který zpráva nese od zařazení ({@see MessageActs::ofMessage()}).
     *
     * @throws ModelNotFoundException
     */
    public static function forbidding(RoomMessage $message, MessageOrigin $origin): ?self
    {
        $people = app(StopPeople::class)->ofMessage($message);

        return self::refusal($message->room_id, self::rulesOrigin($origin, $message->held_as_assistant), $people)
            ?? self::forbidden(app(MessageActs::class)->ofMessage($message, $origin, $people), fn (): ?self => self::silent($message->room_id, $message->allowed_when_silent, $people), MessageActs::releasedAt($message));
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

        return self::shown(app(MessageActs::class)->ofMessage($message, $origin, app(StopPeople::class)->ofMessage($message)));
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
        return self::shown(app(MessageActs::class)->reply($roomId, app(StopPeople::class)->ofQueued($roomId, $replyToId, heldAsAssistant: false)));
    }

    private static function shown(?Act $act): ?self
    {
        $decision = $act?->repliesToCustomer() === true ? app(Authorization::class)->decide($act) : null;
        $asks = $decision?->execution === Execution::RequireApproval ? $decision->reason(Execution::RequireApproval) : null;

        return $asks === null ? null
            : new self(ClaimMessage::REPLY_SHOWN_FIRST, ClaimMessage::REPLY_SHOWN_FIRST, "Odpověď chce řemeslník nejdřív vidět: {$asks->rule->sentence}", $asks->rule->sentence, self::owner($asks));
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
     * Drží zprávu, kterou Bára do místnosti `$roomId` zahajuje sama, zákaz z dohody (#260)? Ptá se ten, kdo zprávu
     * teprve chystá. „Zeptej se“ ani zákaz, který se střetl s jinou dohodou, tu nezastaví nic: o těch se Bára zeptá
     * kartou a bez souhlasu člena je nepustí fronta ({@see self::forbidden()}). Týká se jen zprávy s původem,
     * který dohoda drží ({@see MessageOrigin::stoppedByAgreement()}); odpověď, předání a zprávu řemeslníka nedrží.
     * Zprávu popisuje šablona `$template`, bez ní je to vlastní text s tématem `$topic`, které označila Bára
     * (zakladatel 22. 11. 2026: „Bára oblast označí“), a entita `$about`, o které mluví (zakázka): dává ji záznam, o kterém
     * zpráva je (termín, faktura, nabídka, dokument), nebo ji u vlastního textu navrhla Bára; nikdy text. Jak z toho
     * vznikne úkon, říká {@see MessageActs::initiated()}; rozhodují dohody na jednom místě ({@see Authorization})
     * a větu „proč“ dává dohoda, která zakázala.
     *
     * Zprávu bez známého tématu (vlastní text, šablona bez tématu, šablona, kterou registr nezná, přejmenovaná oblast)
     * drží zákaz na jakékoli téma (orchestrátor 22. 11. 2026: „Při pochybnosti se zpráva zastaví“). Vlastní text bez
     * zakázky drží i zákaz na kterékoli otevřené zakázce zákazníka, protože se jí týkat může ({@see self::$possible}): nástroj
     * z něj neudělá odmítnutí, ale kartu výjimky. Navrženou zakázku tu bere jako danou, ať její zákaz platí; ostatní zakázky
     * hlídá rozhodnutí o kartě a fronta ({@see MessageActs::initiated()}).
     *
     * @param  list<string>  $also
     *
     * @throws ModelNotFoundException
     */
    public static function agreement(string $roomId, MessageOrigin $origin, ?string $template, ?EntityRef $about = null, array $also = [], ?string $topic = null): ?self
    {
        $decision = $origin->stoppedByAgreement() ? app(Authorization::class)->decide(app(MessageActs::class)->initiated($roomId, $also, $template, $topic, $about, ownText: $template === null, confirmed: true)) : null;

        $ban = $decision?->denial();

        return $ban === null ? null : self::forbids($ban);
    }

    /**
     * Drží dohody zprávu s úkonem `$act`? Jen zprávu, kterou Bára zahajuje sama, a jen když dohody neřekly „smí“
     * (ADR 0051: „dohody jsou autorizace pro báru na všechny tooly atd“; fronta není cesta kolem nich):
     * - souhlas, který zpráva nese, na rozhodnutí stačí ({@see Consent::covers()}): neodrží ji;
     * - jinak ji drží zákaz (i ten, který se střetl s jinou dohodou) a dohoda, která říká „zeptej se“, nebo se
     *   střetla s jinou; zprávu puštěnou dohodou
     *   ({@see Consent::Agreement}) drží i to, že ji už žádná dohoda nedovoluje (dohoda mezitím skončila). Zákazníkovi
     *   v režimu „mluvím jen já“ nedovoluje nic žádná dohoda: tu zprávu drží ten režim (`$silent`) se svým důvodem a otázkou.
     *
     * Zprávu bez souhlasu, o které žádná dohoda nemluví, fronta nedrží: posílá ji kód jako následek události.
     *
     * @param  Closure(): ?self  $silent  drží zprávu „mluvím jen já“?
     * @param  CarbonImmutable|null  $releasedAt  kdy člen pustil zákazy výjimkou; `null` = teď (schvaluje se) nebo výjimku nemá
     */
    private static function forbidden(?Act $act, Closure $silent, ?CarbonImmutable $releasedAt = null): ?self
    {
        $later = $act === null || $releasedAt === null ? null : self::banSince($act, $releasedAt);
        if ($later !== null) {
            return self::forbids($later);
        }
        $decision = $act?->initiatesMessage() === true ? app(Authorization::class)->decide($act) : null;
        if ($decision === null || $decision->allowed() || $act->consent?->covers($decision) === true) {
            return null;
        }
        $holds = $decision->holding();
        $ban = $decision->reason(Execution::Deny);
        if ($ban !== null) {
            return self::forbids($ban);
        }
        if ($holds === null && ($act->consent === null || $silent() !== null)) {
            return null;
        }

        return new self(ClaimMessage::AGREEMENT_ASKS, null, $holds === null ? 'Dohoda, která zprávu pustila, už neplatí: bez řemeslníka neodejde.' : "U téhle zprávy chce být řemeslník napřed dotázán: {$holds->rule->sentence}", $holds?->rule->sentence, $holds === null ? null : self::owner($holds));
    }

    /** Zákaz, který začal platit až po `$releasedAt`, kdy člen úkon `$act` pustil výjimkou: o tom nevěděl, dřívější pustil. */
    private static function banSince(Act $act, CarbonImmutable $releasedAt): ?Reason
    {
        return array_find(self::bans($act), fn (Reason $ban): bool => $ban->rule->validFrom?->gt($releasedAt) === true);
    }

    /**
     * Zákazy, které úkon `$act` drží, i když ho člen schválil ({@see Consent::Member}; přebitý zákaz a „zeptej se“ ho nedrží).
     * Rozhodnutí o výjimce samo je všechny označí za přebité, proto se dohody ptáme na týž úkon s obyčejným souhlasem.
     *
     * @return list<Reason>
     */
    public static function bans(Act $act): array
    {
        return app(Authorization::class)->decide(new Act($act->effect, $act->initiator, $act->area, $act->topics, $act->targets, $act->requiresSignedAgreement, Consent::Member))->bans();
    }

    private static function forbids(Reason $ban): self
    {
        return new self(ClaimMessage::AGREEMENT_FORBIDS, null, "Tomuhle zákazníkovi parťák sám nepíše, řemeslník to s ním má domluvené: {$ban->rule->sentence}", $ban->rule->sentence, self::owner($ban), $ban->target->possible);
    }

    /** Čí dohoda to je: člověk, o jehož cíli dohoda mluví (u zakázky její zákazník); `null` u zprávy bez člověka. */
    private static function owner(Reason $reason): ?string
    {
        return $reason->target->scopesOf(Person::ENTITY)[0] ?? null;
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
