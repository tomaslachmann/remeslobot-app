<?php

namespace App\Domain\Rooms\Outbound\Acts;

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\Initiator;
use App\Domain\Rules\Authorization\Topic;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Úkon, o kterém rozhodují dohody ({@see Authorization}, ADR 0051), složený z údajů odchozí zprávy. Jedno místo pro
 * všechny cesty: pojistku nástroje, schválení karty, zařazení do fronty i převzetí k odeslání (zakladatel
 * 27. 12. 2026: „dohody jsou autorizace pro báru na všechny tooly atd“). Zařazení úkon se zprávou uloží
 * (`room_messages.act`) a převzetí rozhoduje nad uloženým ({@see self::ofMessage()}): komu zpráva jde a čeho se týká,
 * se po vzniku nemění, kam ti lidé a zakázka patří a které dohody platí, se čte pokaždé znovu.
 *
 * - Vlastní text Báry: téma označila ona, proto důvěryhodné není a drží ho zákaz na jakékoli téma. Bez zakázky se může
 *   týkat kterékoli zakázky zákazníka ({@see Certainty::Within}, invariant 2). Oblast je oblast zpráv vlastními slovy.
 * - Zpráva, kterou složil kód (šablona, zpráva nástroje termínů): téma, oblast i zakázku dává šablona a záznam,
 *   o kterém je; záznam bez zakázky se žádné netýká.
 * - Odpověď zákazníkovi: oblast ani téma nemá, rozhoduje o ní jen dohoda o odpovědích.
 *
 * Oblast nese i zpráva, která už vznikla a ptá se jen, jestli ji nedrží zákaz: zákaz přebije přesnější dohoda
 * o samostatnosti a ta mluví jen o úkonu s oblastí. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-type StoredAct array{initiator: string, area: ?string, topics: list<array{name: string, trusted: bool}>, targets: list<array{type: string, id: string, relation: string, certainty: string}>, requires_signed_agreement: bool, consent: ?string, released_at?: string, sent_now?: bool}
 */
final readonly class MessageActs
{
    public function __construct(private StopPeople $people, private MessageTemplates $templates, private TemplateAreas $areas) {}

    /**
     * Zpráva do místnosti `$roomId`, kterou Bára zahajuje sama. Se šablonou `$template` je složená kódem; bez ní je to
     * buď její vlastní text (`$ownText`) s tématem `$topic`, které označila, nebo zpráva složená kódem bez šablony.
     *
     * Zakázku vlastního textu `$about` navrhuje Bára: než ji potvrdí řemeslník na kartě nebo záznam (`$confirmed`), úkon se
     * dál může týkat kterékoli otevřené zakázky a navržená dohody jen zpřísní. Zprávu složenou kódem určuje její záznam.
     *
     * @param  list<string>  $also  lidé vedle člověka místnosti ({@see StopPeople}), příjemce první
     */
    public function initiated(string $roomId, array $also, ?string $template, ?string $topic, ?EntityRef $about, bool $ownText, ?Consent $consent = null, bool $confirmed = false): Act
    {
        $spoken = $template === null ? ($ownText ? $topic : null) : CustomerStop::topicOf($template);
        // Šablona, kterou myšlení neposílá, vlastní oblast nemá: zprávu pak pouští akce, jejíž oblast je téma šablony
        // (balík pro účetní), a zpráva musí být týž úkon, jaký brána schválila.
        $area = $template === null ? ($ownText ? $this->areas->ownTexts() : null) : $this->areaOf($template) ?? $spoken;

        return new Act(
            Effect::Outward,
            Initiator::Assistant,
            $area,
            $spoken === null ? [] : [new Topic($spoken, trusted: $template !== null)],
            $this->targets($roomId, $also, $about, $ownText && ($about === null || ! $confirmed) ? Certainty::Within : Certainty::Exact),
            $area !== null && $this->areas->autonomySigned($area),
            $consent,
        );
    }

    /**
     * Bářina odpověď zákazníkovi v místnosti `$roomId`.
     *
     * @param  list<string>  $also
     */
    public function reply(string $roomId, array $also): Act
    {
        return new Act(Effect::Outward, Initiator::Customer, null, [], $this->targets($roomId, $also, null, Certainty::Exact));
    }

    /**
     * Zpráva, kterou fronta zařazuje: zahajovaná Bárou (i na pokyn řemeslníka, `$heldAsAssistant`), nebo odpověď
     * zákazníkovi; `null` u zprávy, o které dohody nerozhodují. `$topic` je téma označené Bárou. Zprávu, kterou
     * řemeslník pustil svým „ano“ k ní jedné (`$released`, {@see CustomerStop::released()}), nese jako jeho výjimku;
     * jinak nese souhlas `$consent`, který řekl odesílatel. Jestli je zakázka vlastního textu potvrzená, říká `$confirmed`
     * ({@see self::initiated()}).
     */
    public function queued(string $roomId, MessageOrigin $origin, bool $heldAsAssistant, bool $released, ?string $template, ?string $topic, ?string $replyToId, ?EntityRef $about, ?Consent $consent = null, bool $confirmed = false): ?Act
    {
        if (CustomerStop::rulesOrigin($origin, $heldAsAssistant)->stoppedByAgreement()) {
            return $this->initiated($roomId, $this->people->ofQueued($roomId, $replyToId, $heldAsAssistant), $template, $topic, $about, $template === null && $heldAsAssistant, $released ? Consent::MemberException : $consent, $confirmed);
        }

        return $origin->answersCustomer() ? $this->reply($roomId, $this->people->ofQueued($roomId, $replyToId, heldAsAssistant: false)) : null;
    }

    /**
     * Úkon uložené zprávy pro převzetí. Co zpráva je a komu byla určena, se nemění; komu na své adrese teď skutečně
     * dojde, je aktuální vztah (vstup, na který odpovídá, mohl mezitím dostat jiného člověka). `$people` jsou lidé
     * zprávy určení teď stejným místem jako při zařazení ({@see StopPeople::ofMessage()}): kdo z nich mezi uloženými
     * cíli není, přibude jako příjemce a jeho dohody zprávu drží taky. Zprávě zařazené před tím, než fronta úkon
     * ukládala, ho složí z jejích údajů jako zařazení.
     *
     * @param  list<string>  $people
     */
    public function ofMessage(RoomMessage $message, MessageOrigin $origin, array $people): ?Act
    {
        if ($message->act === null) {
            return $this->queued($message->room_id, $origin, $message->held_as_assistant, CustomerStop::released($message->held_as_assistant, $message->allowed_when_silent), $message->template, $message->topic, $message->reply_to_id, $message->job_id === null ? null : Job::ref($message->job_id), confirmed: true);
        }
        $act = self::fromStored($message->act);
        $arrived = array_values(array_filter(array_map(Person::ref(...), $people), fn (EntityRef $person): bool => ! array_any($act->targets, fn (Target $target): bool => $target->entity->is($person))));

        return $arrived === [] ? $act : new Act(
            $act->effect,
            $act->initiator,
            $act->area,
            $act->topics,
            [...$act->targets, ...array_map(fn (EntityRef $person): Target => new Target($person, Relation::Recipient), $arrived)],
            $act->requiresSignedAgreement,
            $act->consent,
        );
    }

    /** Je zakázka uložené zprávy jistá, tedy ze záznamu nebo potvrzená řemeslníkem ({@see self::initiated()})? */
    public static function confirmed(RoomMessage $message): bool
    {
        return $message->job_id !== null && ! array_any($message->act['targets'] ?? [], fn (array $target): bool => $target['certainty'] === Certainty::Within->value);
    }

    /**
     * Uložený úkon zprávy, kterou člen svým „ano“ poslal znovu: dál ji pouští on, ne dohoda, která ji pustila poprvé
     * a mezitím mohla skončit. Výjimku ze zákazu, kterou už dal, mu to nebere, jen platí od nového „ano“ (`$at`,
     * {@see self::releasedAt()}).
     *
     * @param  StoredAct|null  $stored
     * @return StoredAct|null
     */
    public static function releasedByMember(?array $stored, CarbonImmutable $at): ?array
    {
        return match (true) {
            $stored === null => null,
            $stored['consent'] === Consent::MemberException->value => [...$stored, 'released_at' => $at->toIso8601ZuluString('microsecond')],
            default => [...$stored, 'consent' => Consent::Member->value],
        };
    }

    /**
     * Uložený úkon zprávy s tím, jestli člen na kartě řekl „hned“ (`$now`): taková na dobu zpráv nečeká, ani když ji
     * zahájila Bára sama ({@see SendTime}). Bez souhlasu člena to nejde, zpráva podle dohody čeká vždy.
     *
     * @param  StoredAct|null  $stored
     * @return StoredAct|null
     */
    public static function sentNow(?array $stored, bool $now): ?array
    {
        if ($stored === null) {
            return null;
        }
        unset($stored['sent_now']);

        return $now && in_array($stored['consent'], [Consent::Member->value, Consent::MemberException->value], true) ? [...$stored, 'sent_now' => true] : $stored;
    }

    /** @param  StoredAct|null  $stored */
    public static function isSentNow(?array $stored): bool
    {
        return ($stored['sent_now'] ?? false) === true;
    }

    /**
     * Kdy člen zprávu pustil výjimkou ze zákazů ({@see Consent::MemberException}): jeho poslední „ano“ k ní, jinak schválení
     * karty, ze které vznikla. Nový pokus bez jeho „ano“ okamžik neposouvá. `null` u zprávy bez výjimky.
     */
    public static function releasedAt(RoomMessage $message): ?CarbonImmutable
    {
        $excepted = $message->act === null
            ? CustomerStop::released($message->held_as_assistant, $message->allowed_when_silent)
            : $message->act['consent'] === Consent::MemberException->value;
        if (! $excepted) {
            return null;
        }
        $again = $message->act['released_at'] ?? null;
        $queued = $message->created_at?->toImmutable() ?? throw new LogicException("Zařazená zpráva {$message->id} nemá čas vzniku.");

        return match (true) {
            $again !== null => CarbonImmutable::parse($again),
            $message->proposal_id !== null => RequeueMessage::confirmedSince($message->proposal_id, $queued),
            default => $queued,
        };
    }

    /** @return StoredAct */
    public static function stored(Act $act): array
    {
        return [
            'initiator' => $act->initiator->value,
            'area' => $act->area,
            'topics' => array_map(fn (Topic $topic): array => ['name' => $topic->name, 'trusted' => $topic->trusted], $act->topics),
            'targets' => array_map(fn (Target $target): array => ['type' => $target->entity->type, 'id' => $target->entity->id, 'relation' => $target->relation->value, 'certainty' => $target->certainty->value], $act->targets),
            'requires_signed_agreement' => $act->requiresSignedAgreement,
            'consent' => $act->consent?->value,
        ];
    }

    /** @param  StoredAct  $stored */
    private static function fromStored(array $stored): Act
    {
        return new Act(
            Effect::Outward,
            Initiator::from($stored['initiator']),
            $stored['area'],
            array_map(fn (array $topic): Topic => new Topic($topic['name'], $topic['trusted']), $stored['topics']),
            array_map(fn (array $target): Target => new Target(new EntityRef($target['type'], $target['id']), Relation::from($target['relation']), Certainty::from($target['certainty'])), $stored['targets']),
            $stored['requires_signed_agreement'],
            $stored['consent'] === null ? null : Consent::from($stored['consent']),
        );
    }

    /** Jméno oblasti samostatnosti šablony, nebo `null`: šablona bez oblasti i šablona, kterou registr nezná. */
    private function areaOf(string $template): ?string
    {
        $area = $this->templates->find($template)?->area();

        return $area === null ? null : $this->areas->ofClass($area)?->name();
    }

    /**
     * Koho a čeho se zpráva týká: lidé z `$also` (první je příjemce, když jím není člověk místnosti), člověk místnosti
     * a entita `$about`, o které zpráva mluví (dnes zakázka). Místnost bez člověka (skryté číslo) a bez ní se týká jen firmy.
     *
     * @param  list<string>  $also
     * @return list<Target>
     */
    private function targets(string $roomId, array $also, ?EntityRef $about, Certainty $certainty): array
    {
        $customer = RoomCustomer::of($roomId);
        $people = [...$also, ...($customer === null ? [] : [$customer])];

        return [
            ...array_map(fn (string $id, int $at): Target => new Target(Person::ref($id), $at === 0 ? Relation::Recipient : Relation::Subject, $certainty), $people, array_keys($people)),
            ...($about === null ? [] : [new Target($about, Relation::Subject)]),
        ];
    }
}
