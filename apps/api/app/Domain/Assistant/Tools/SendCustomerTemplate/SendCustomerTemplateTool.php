<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\HasCallTargets;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Zpráva zákazníkovi z myšlení `send_customer_template(template_id, claims)` (#227, ADR 0044): zákazník z myšlení
 * dostane tímhle nástrojem šablonu z kódu s tvrzeními; vlastní text po kontrole píše `write_customer` (#1281). Model vybere šablonu z katalogu ({@see
 * TemplateOffers}) a dá ID záznamů k tvrzením; tvrzení složí a proti skutečnosti ověří modul šablony ({@see
 * TemplateOffer::claims()}). Jiný vstup (volný text, šablona mimo katalog) odmítne krok brány podle schématu, nástroj
 * to hlídá znovu.
 *
 * Jiné jméno než `reply_customer` z ticketu: `reply_customer` je odpověď na zprávu zákazníka s volným textem
 * po kontrole (#623) a jméno nástroje je v katalogu jedno pro všechny režimy; myšlení nikomu neodpovídá, zahajuje.
 *
 * Nástroj zprávu jen ověří, pošle ji režim ({@see TurnMode::handOver()}) s původem `assistant` a výslovným stropem
 * verdiktu, jako šablonu v režimu zákazník. Odchozí zprávy pak drží strop 3 zahájených zpráv denně, tiché hodiny,
 * zeď, zákaz kontaktu i oznámení AI (#36). Statická třída rizika je `Free`, i když zpráva jde ven: každá nabízená šablona
 * přidá typ své oblasti ({@see self::callRiskTypes()}, {@see MessageTemplate::area()}) a brána ji rozhodne podle
 * samostatnosti oblasti: bez povolení „navrhni“, s povolením „proveď a oznam“ (dohoda o samostatnosti, #1446).
 * O každé šabloně, kterou Bára poslala sama, dostane řemeslník oznámení, ledaže dohoda říká „sama“ (jedno pravidlo,
 * {@see TemplateNotice::pending()}, #56), ale až po předání režimem ({@see ToolNotice::byAgreement()}): zprávu,
 * kterou odchozí zprávy odmítly, mu jako odeslanou nehlásí. Obnovený tah oznámení nezdvojí (klíč oznámení z klíče volání). Při „navrhni“ vznikne karta s odloženým příkazem
 * `customer_reply` ({@see self::defer()}, obsah {@see TemplateReply}): řemeslník vidí text zprávy, po schválení se
 * tvrzení ověří znovu a zpráva odejde s původem `assistant`. Zprávu skládá {@see TemplateDraft} stejně pro provedení,
 * kartu i schválení.
 *
 * Pojistky před odesláním ({@see TemplateGuards}): nejvýš jedna zpráva nebo karta na tah, i dohromady s vlastním textem,
 * stejná šablona jednou za den i proti čekající kartě, nic v režimu „mluvím jen já“ (tah smí jen otázku a oznámení
 * řemeslníkovi) a nic nad tvrdým stropem útraty (zakladatel u #196). Nad tvrdým stropem se myslící tah nad zákazníkem
 * nespustí (stráž podnětů) a tahu, který začne nad ním, se nástroj nenabízí ({@see offered()}). Tah, který strop přejde
 * uprostřed, má nástroje dál stejné ({@see ConditionalOffer}), proto zprávu i kartu odmítne až provedení.
 *
 * TODO(#746): popis nástroje a instrukce Hlídače (i věta o šablonách, které něco potvrzují, #227) jsou nový text
 * pro model, eval případ chybí.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SendCustomerTemplateTool implements CallRiskTypes, Free, HasCallTargets, InitiatesCustomerMessage
{
    public const string NAME = 'send_customer_template';

    public const string QUEUED = 'Zpráva ze šablony je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string ALREADY_SENT = 'V tomhle zamyšlení už zákazníkovi zpráva odešla, druhá neodejde.';

    public const string ALREADY_CARD = 'V tomhle zamyšlení už na zprávu zákazníkovi čeká karta u řemeslníka; druhá nevznikne.';

    public const string UNKNOWN = 'Takovou šablonu z přemýšlení posílat nejde, nic neodešlo. Vyber šablonu z popisu nástroje; zprávu, která zákazníkovi nic nového neslibuje, napiš přes write_customer, jinak se zeptej řemeslníka (ask_for_decision).';

    public const string CLAIMS = 'Šablona %s chce tvrzení [%s], každé jednou, s ID záznamu: UUID, nebo adresu druh/uuid tak, jak je v ref; nic neodešlo.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    /** Věta karty se zprávou, která čeká na souhlas: ženský, mužský tvar. */
    public const array CARD = ['Zákazníkovi bych poslala tuhle zprávu. Můžu ji poslat?', 'Zákazníkovi bych poslal tuhle zprávu. Můžu ji poslat?'];

    private const string DESCRIPTION = 'Pošle zákazníkovi hotovou zprávu ze šablony. '
        .'Vyber šablonu a k tvrzením dej ID záznamu (třeba ID termínu ze složky). Zákazníkovi tak pošleš nejvýš jednu zprávu (i dohromady s write_customer) a tím zamyšlení končí. '
        .'Když nesedí žádná šablona a zpráva zákazníkovi nic nového neslibuje, napiš ji přes write_customer; jinak se zeptej řemeslníka (ask_for_decision). Šablony: ';

    public function __construct(private TemplateOffers $offers, private MessageTemplates $templates, private CustomerOutbox $outbox, private TemplateGuards $guards, private TemplateNotice $notice, private TemplateDraft $drafts) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $offers = implode('; ', array_map(fn (TemplateOffer $offer): string => "{$offer->name()}: {$offer->description()}", $this->offers->all()));

        return new Tool(self::NAME, self::DESCRIPTION.$offers.'.', json_encode(ToolRun::withAgreement(StrictSchema::object([
            'template_id' => ['type' => 'string', 'enum' => $this->offers->names(), 'description' => 'Šablona zprávy.'],
            'claims' => [
                'type' => 'array',
                'description' => 'Tvrzení, která šablona chce; šablona bez tvrzení dostane prázdný seznam.',
                'items' => StrictSchema::object([
                    'kind' => ['type' => 'string', 'enum' => $this->offers->claimKinds()],
                    'id' => ['type' => 'string', 'description' => 'ID záznamu, o který se tvrzení opírá: UUID, nebo adresa druh/uuid tak, jak je v ref.'],
                ]),
            ],
        ])), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Oblast šablony, kterou volání vybírá; neznámá šablona nic nepřidá, nástroj ji odmítne. */
    public function callRiskTypes(ToolCall $call): array
    {
        $offer = $this->drafts->offer($call);
        $area = $offer === null ? null : $this->templates->get($offer->name())->area();

        return $area === null ? [] : [$area];
    }

    public function effect(): Effect
    {
        return Effect::Outward;
    }

    /** Zákazník, kterému zpráva jde, a zakázka záznamu, o kterém mluví, jinak zakázka tahu ({@see self::draft()}). */
    public function callTargets(ToolCall $call, AssistantTurn $turn): array
    {
        return CompanyContext::run($turn->companyId, function () use ($call, $turn): array {
            $focus = $this->focus($turn);
            $offer = $this->drafts->offer($call);
            $ids = $offer === null ? null : $this->drafts->ids($call, $offer);
            $person = $focus['person_id'] ?? null;
            $jobId = ($ids === null ? null : $offer->jobId($ids)) ?? $focus['job_id'] ?? null;

            return [
                ...($person === null ? [] : [new Target(Person::ref($person), Relation::Recipient)]),
                ...($jobId === null ? [] : [new Target(Job::ref($jobId), Relation::Subject)]),
            ];
        });
    }

    /** Zákazník místnosti, kam zpráva půjde, ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->focus($turn)['person_id'] ?? null;
    }

    /**
     * Karta „navrhni“ se zprávou ze šablony: tytéž pojistky a tvrzení jako provedení, zpráva se jen nezařadí. Subjekt
     * karty je místnost zákazníka, i když tah běží nad zakázkou; původ je z režimu, ne z modelu.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $turn = $run->turn;
        $parsed = $this->parsed($call);
        if ($parsed instanceof ToolOutcome) {
            return $parsed;
        }
        [$offer, $ids] = $parsed;
        $draft = $this->guards->already($turn) ?? CompanyContext::run($turn->companyId, fn (): array|ToolOutcome => $this->draft($run, $offer, $ids));

        return $draft instanceof ToolOutcome ? $draft : self::card($draft['room'], $this->drafts->question($turn->companyId), $draft['text'], $offer->name(), $ids, $draft['link']);
    }

    /**
     * Karta se zprávou ze šablony `$template` do místnosti `$room`, stejná z myšlení i z rozhovoru s řemeslníkem
     * (`remind_invoice`, #53); `$question` je věta karty.
     *
     * @param  array<string, string>  $ids
     */
    public static function card(string $room, string $question, string $text, string $template, array $ids, ?MessageLinkRef $link = null): Deferral
    {
        return new Deferral(new SubjectRef(RoomSubject::NAME, $room), $question, TemplateReply::command($text, $template, $ids, $link));
    }

    /** Nad tvrdým stropem útraty se tahu nenabízí (zakladatel u #196); pod ním ano. */
    public function offered(AssistantTurn $turn): bool
    {
        return ! HardCapReached::for($turn);
    }

    /** Jen Hlídač; zákazníkovi v rozhovoru odpovídá `reply_customer` ({@see ReplyCustomerTool}). */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;
        $parsed = $this->parsed($call);
        if ($parsed instanceof ToolOutcome) {
            return $parsed;
        }
        [$offer, $ids] = $parsed;
        // Klíč smí nést stav záznamu (verzi čekajícího termínu, review #1330 S1), proto se skládá ve firmě.
        $key = CompanyContext::run($turn->companyId, fn (): string => $offer->messageKey($ids, TurnKey::template($run->idempotencyKey)));
        // Obnovený tah: zpráva pod klíčem volání už je, nic se neověřuje ani neposílá znovu.
        if ($this->outbox->hasMessageIn($turn->companyId, [$key])) {
            return new ToolOutcome(
                self::QUEUED,
                endsTurn: true,
                notice: ToolNotice::byAgreement(),
                pendingNotice: $this->pending($run, $offer, $key),
            );
        }
        $already = $this->guards->already($turn);
        if ($already !== null) {
            return $already;
        }

        return CompanyContext::run($turn->companyId, function () use ($run, $offer, $ids, $key): ToolOutcome {
            $draft = $this->draft($run, $offer, $ids);

            return $draft instanceof ToolOutcome ? $draft : new ToolOutcome(
                self::QUEUED,
                endsTurn: true,
                notice: ToolNotice::byAgreement(),
                pendingNotice: $this->pending($run, $offer, $key),
                handover: new ToolHandover(template: new ToolTemplate($offer->name(), $draft['claims'], $key, $draft['link']), jobId: $draft['job_id']),
            );
        });
    }

    /**
     * Oznámení po předání podle dohody ({@see TemplateNotice::pending()}), stejně pro každou šablonu
     * v povolené oblasti; brána ho při „proveď a oznam“ nechá být ({@see ExecuteAndNotifyDecision}).
     */
    private function pending(ToolRun $run, TemplateOffer $offer, string $key): ?PendingNotice
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $offer, $key): ?PendingNotice {
            $focus = $this->drafts->reachableFocus($run);

            return $this->notice->pending($run, $focus['room_id'] ?? null, $focus['person_id'] ?? null, $offer->name(), $key);
        });
    }

    /**
     * Místnost, kam zpráva z tahu jde: místnost zákazníka ze složky subjektu tahu (místnost, nebo místnost zákazníka
     * zakázky), `null` u subjektu bez zákazníka (firma).
     */
    public function room(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn (): ?string => $this->focus($turn)['room_id'] ?? null);
    }

    /** Předal tah zákazníkovi zprávu z myšlení? Kartu nepočítá; přes všechny nástroje se zprávou ({@see TemplateGuards::sent()}). */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->guards->sent($turn);
    }

    /**
     * Nabídka a ID záznamů k tvrzením z volání, nebo chyba volání (šablona mimo katalog, jiné druhy tvrzení).
     *
     * @return array{TemplateOffer, array<string, string>}|ToolOutcome
     */
    private function parsed(ToolCall $call): array|ToolOutcome
    {
        $offer = $this->drafts->offer($call);
        $ids = $offer === null ? null : $this->drafts->ids($call, $offer);
        if ($offer === null) {
            return ToolOutcome::error(self::UNKNOWN);
        }

        return $ids === null ? ToolOutcome::error(sprintf(self::CLAIMS, $offer->name(), implode(', ', $offer->claimKinds()))) : [$offer, $ids];
    }

    /**
     * Místnost, tvrzení a text zprávy pro zákazníka subjektu tahu, nebo chyba volání (bez zákazníka, kterému jde napsat,
     * pojistka, tvrzení neplatí). Kdo ještě nenapsal, dostane místnost ({@see TemplateDraft::reachableFocus()}, #1936).
     * Čte ve firmě tahu.
     *
     * @param  array<string, string>  $ids
     * @return array{room: string, job_id: string|null, claims: list<TemplateClaim>, link: MessageLinkRef|null, text: string, valid_until: CarbonImmutable|null}|ToolOutcome
     */
    private function draft(ToolRun $run, TemplateOffer $offer, array $ids): array|ToolOutcome
    {
        $turn = $run->turn;
        $focus = $this->drafts->reachableFocus($run);
        $room = $focus['room_id'] ?? null;
        if ($focus === null || $room === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        // Dohodu na zakázce drží záznam, o kterém zpráva mluví, ať se myslí nad čímkoli; zpráva bez záznamu patří zakázce tahu (#137).
        $jobId = $offer->jobId($ids) ?? $focus['job_id'];
        $draft = $this->guards->refusal($turn, $room, $offer->name(), $jobId) ?? $this->drafts->ready($turn->companyId, $offer, $ids, $focus);

        return is_string($draft) ? ToolOutcome::error($draft) : [...$draft, 'room' => $room, 'job_id' => $jobId];
    }

    /**
     * Ohnisko složky subjektu tahu, nebo `null`, když subjekt mezitím zmizel.
     *
     * @return Focus|null
     */
    private function focus(AssistantTurn $turn): ?array
    {
        return $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
    }
}
