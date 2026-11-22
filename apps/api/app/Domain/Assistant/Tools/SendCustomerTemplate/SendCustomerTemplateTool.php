<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Zpráva zákazníkovi z myšlení `send_customer_template(template_id, claims)` (#227, ADR 0044): zákazník z myšlení
 * dostane zatím (do #1281) jen šablonu z kódu s tvrzeními, ne text modelu. Model vybere šablonu z katalogu ({@see
 * TemplateOffers}) a dá ID záznamů k tvrzením; tvrzení složí a proti skutečnosti ověří modul šablony ({@see
 * TemplateOffer::claims()}). Jiný vstup (volný text, šablona mimo katalog) odmítne krok brány podle schématu, nástroj
 * to hlídá znovu.
 *
 * Jiné jméno než `reply_customer` z ticketu: `reply_customer` je odpověď na zprávu zákazníka s volným textem
 * po kontrole (#623) a jméno nástroje je v katalogu jedno pro všechny režimy; myšlení nikomu neodpovídá, zahajuje.
 *
 * Nástroj zprávu jen ověří, pošle ji režim ({@see TurnMode::handOver()}) s původem `assistant` a výslovným stropem
 * verdiktu, jako šablonu v režimu zákazník. Odchozí zprávy pak drží strop 3 zahájených zpráv denně, tiché hodiny,
 * zeď, zákaz kontaktu i oznámení AI (#36). Statická třída rizika je `Free`, i když zpráva jde ven: výjimka z „bez
 * dopadu ven“ podle rozhodnutí zakladatele 5. 11. 2026 („Neutrální šablony sama (Recommended)“). Slibující šablona
 * přidá typ své oblasti ({@see self::callRiskTypes()}, {@see MessageTemplate::area()}) a brána ji rozhodne podle
 * samostatnosti oblasti: bez povolení „navrhni“, s povolením „proveď a oznam“ (TODO(#58) samostatnost).
 * Při „proveď a oznam“ dostane řemeslník oznámení s textem zprávy ({@see TemplateNotice}), ale až po předání režimem
 * ({@see ToolOutcome::$noticeAfterHandOver}): zprávu, kterou odchozí zprávy odmítly, mu jako odeslanou nehlásí.
 * Obnovený tah oznámení nezdvojí (klíč oznámení z klíče volání). Při „navrhni“ vznikne karta s odloženým příkazem
 * `customer_reply` ({@see self::defer()}, obsah {@see TemplateReply}): řemeslník vidí text zprávy, po schválení se
 * tvrzení ověří znovu a zpráva odejde s původem `assistant`. Zprávu skládá {@see TemplateDraft} stejně pro provedení,
 * kartu i schválení.
 *
 * Pojistky před odesláním: nejvýš jedna zpráva nebo karta na tah ({@see already()}), ostatní ({@see TemplateGuards})
 * stejná šablona jednou za den i proti čekající kartě, nic v režimu „mluvím jen já“ (tah smí jen otázku a oznámení
 * řemeslníkovi) a nic nad tvrdým stropem útraty (zakladatel u #196). Nad tvrdým stropem se myslící tah nad zákazníkem
 * nespustí (stráž podnětů) a tahu, který začne nad ním, se nástroj nenabízí ({@see offered()}). Tah, který strop přejde
 * uprostřed, má nástroje dál stejné ({@see ConditionalOffer}), proto zprávu i kartu odmítne až provedení.
 *
 * TODO(#746): popis nástroje a instrukce Hlídače (i věta o šablonách, které něco potvrzují, #227) jsou nový text
 * pro model, eval případ chybí; mezi nimi „po kartě se šablonou se na totéž už neptá `ask_for_decision`“ (review #1314 L3).
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SendCustomerTemplateTool implements CallRiskTypes, ConditionalOffer, Free
{
    public const string NAME = 'send_customer_template';

    public const string QUEUED = 'Zpráva ze šablony je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string ALREADY_SENT = 'V tomhle zamyšlení už zákazníkovi zpráva odešla, druhá neodejde.';

    public const string ALREADY_CARD = 'V tomhle zamyšlení už na zprávu zákazníkovi čeká karta u řemeslníka; druhá nevznikne a na totéž se ho znovu neptej.';

    /** TODO(#1281): vlastní text z myšlení po kontrole tvrzení; do té doby se volný text odmítá. */
    public const string UNKNOWN = 'Takovou šablonu z přemýšlení posílat nejde, nic neodešlo. Vlastní text zákazníkovi z přemýšlení nepíšeš; vyber šablonu z popisu nástroje, nebo se zeptej řemeslníka (ask_for_decision).';

    public const string CLAIMS = 'Šablona %s chce tvrzení [%s], každé jednou, s ID záznamu: UUID, nebo adresu druh/uuid tak, jak je v ref; nic neodešlo.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    /** Věta karty se zprávou, která čeká na souhlas: ženský, mužský tvar. */
    public const array CARD = ['Zákazníkovi bych poslala tuhle zprávu. Můžu ji poslat?', 'Zákazníkovi bych poslal tuhle zprávu. Můžu ji poslat?'];

    private const string DESCRIPTION = 'Pošle zákazníkovi hotovou zprávu ze šablony; vlastním textem mu z přemýšlení nepíšeš. '
        .'Vyber šablonu a k tvrzením dej ID záznamu (třeba ID termínu ze složky). Zákazníkovi tak pošleš nejvýš jednu zprávu a tím zamyšlení končí. '
        .'Šablona, která zákazníkovi něco potvrzuje nebo slibuje, odejde bez ptaní jen v oblasti, kterou ti řemeslník povolil; jinak z ní vznikne karta pro řemeslníka s textem zprávy. Tou se ho už ptáš, na totéž se ho znovu neptej (ani ask_for_decision). '
        .'Když nesedí žádná šablona, zeptej se řemeslníka (ask_for_decision). Šablony: ';

    public function __construct(private TemplateOffers $offers, private MessageTemplates $templates, private TurnJournal $journal, private CustomerOutbox $outbox, private CustomerPersonas $personas, private TemplateGuards $guards, private TemplateNotice $notice, private TemplateDraft $drafts) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $offers = implode('; ', array_map(fn (TemplateOffer $offer): string => "{$offer->name()}: {$offer->description()}", $this->offers->all()));

        return new Tool(self::NAME, self::DESCRIPTION.$offers.'.', json_encode(StrictSchema::object([
            'template_id' => ['type' => 'string', 'enum' => $this->offers->names(), 'description' => 'Šablona zprávy.'],
            'claims' => [
                'type' => 'array',
                'description' => 'Tvrzení, která šablona chce; šablona bez tvrzení dostane prázdný seznam.',
                'items' => StrictSchema::object([
                    'kind' => ['type' => 'string', 'enum' => $this->offers->claimKinds()],
                    'id' => ['type' => 'string', 'description' => 'ID záznamu, o který se tvrzení opírá: UUID, nebo adresa druh/uuid tak, jak je v ref.'],
                ]),
            ],
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Oblast slibující šablony, kterou volání vybírá; neutrální a neznámá šablona nic nepřidá. */
    public function callRiskTypes(ToolCall $call): array
    {
        $offer = $this->drafts->offer($call);
        $area = $offer === null ? null : $this->templates->get($offer->name())->area();

        return $area === null ? [] : [$area];
    }

    /** Zákazník místnosti, kam zpráva půjde, ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->focus($turn)['person_id'] ?? null;
    }

    /**
     * Karta „navrhni“ se zprávou ze šablony: tytéž pojistky a tvrzení jako provedení, zpráva se jen nezařadí. Subjekt
     * karty je místnost zákazníka, i když tah běží nad zakázkou; původ `assistant` je z režimu, ne z modelu.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $turn = $run->turn;
        $parsed = $this->parsed($call);
        if ($parsed instanceof ToolOutcome) {
            return $parsed;
        }
        [$offer, $ids] = $parsed;
        $draft = $this->already($turn) ?? CompanyContext::run($turn->companyId, fn (): array|ToolOutcome => $this->draft($turn, $offer, $ids));

        return $draft instanceof ToolOutcome ? $draft : new Deferral(
            new SubjectRef(RoomSubject::NAME, $draft['room']),
            $this->personas->of($turn->companyId)->gender->pick(...self::CARD),
            CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => $draft['text'], 'template' => $offer->name(), 'ids' => $ids], null, TemplateReply::NAME),
        );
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
            return new ToolOutcome(self::QUEUED, notice: $this->notice->resumed($turn, $key), endsTurn: true, noticeAfterHandOver: true);
        }
        $already = $this->already($turn);
        if ($already !== null) {
            return $already;
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $offer, $ids, $key): ToolOutcome {
            $draft = $this->draft($turn, $offer, $ids);

            return $draft instanceof ToolOutcome ? $draft : new ToolOutcome(self::QUEUED, notice: $this->notice->told($turn, $draft['text']), endsTurn: true, template: $offer->name(), templateClaims: $draft['claims'], templateKey: $key, noticeAfterHandOver: true);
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

    /**
     * Předal už tah zákazníkovi zprávu z tohoto nástroje? Podle kroků s výsledkem bez chyby: ten zapíše jádro až po
     * předání režimem, takže zprávu, kterou odchozí zprávy odmítly, nepočítá. Tah, který spadl po zařazení zprávy,
     * volání po obnově provede znovu a výsledek pod klíčem zprávy doplní. Zprávu tah předal, když ji odchozí zprávy
     * přijaly; jestli opravdu odejde, rozhodnou až ony (strop, okno). Karta „navrhni“ zprávou není: zákazníkovi nic
     * neodešlo, čeká na řemeslníka (review #1314 L2).
     */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(self::NAME) && ! $this->carded($turn);
    }

    /**
     * Chyba druhého volání v tahu: tah už zprávu předal, nebo na ni založil kartu (nejvýš jedno na tah); `null`, když
     * ještě ne. Model se dozví, co z toho, ať kartu nevydává za odeslanou zprávu.
     */
    private function already(AssistantTurn $turn): ?ToolOutcome
    {
        if (! $this->journal->steps($turn)->succeeded(self::NAME)) {
            return null;
        }

        return ToolOutcome::endingError($this->carded($turn) ? self::ALREADY_CARD : self::ALREADY_SENT);
    }

    /** Založil tah kartu se zprávou zákazníkovi? Jinou kartu `customer_reply` myšlení nezakládá. */
    private function carded(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => Proposal::query()->where('turn_id', $turn->id)->where('payload->command->type', CustomerReplyCommand::NAME)->exists());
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
     * Místnost, tvrzení a text zprávy pro zákazníka subjektu tahu, nebo chyba volání (bez zákazníka, pojistka, tvrzení
     * neplatí). Čte ve firmě tahu.
     *
     * @param  array<string, string>  $ids
     * @return array{room: string, claims: list<TemplateClaim>, text: string, valid_until: CarbonImmutable|null}|ToolOutcome
     */
    private function draft(AssistantTurn $turn, TemplateOffer $offer, array $ids): array|ToolOutcome
    {
        $focus = $this->focus($turn);
        $room = $focus['room_id'] ?? null;
        if ($focus === null || $room === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $draft = $this->guards->refusal($turn, $room, $offer->name()) ?? $this->drafts->compose($turn->companyId, $offer, $ids, $focus);

        return is_string($draft) ? ToolOutcome::error($draft) : [...$draft, 'room' => $room];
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
