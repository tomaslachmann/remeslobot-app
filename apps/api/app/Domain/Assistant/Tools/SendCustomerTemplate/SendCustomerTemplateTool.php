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
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva zákazníkovi z myšlení `send_customer_template(template_id, claims)` (#227, ADR 0044): zákazník z myšlení
 * dostane jen šablonu z kódu s tvrzeními, nikdy text modelu. Model vybere šablonu z katalogu ({@see TemplateOffers})
 * a dá ID záznamů k tvrzením; tvrzení složí a proti skutečnosti ověří modul šablony ({@see TemplateOffer::claims()}).
 * Jiný vstup (volný text, šablona mimo katalog) odmítne krok brány podle schématu, nástroj to hlídá znovu.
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
 * Při „proveď a oznam“ dostane řemeslník oznámení s textem zprávy ({@see NOTICE}), ale až po předání režimem
 * ({@see ToolOutcome::$noticeAfterHandOver}): zprávu, kterou odchozí zprávy odmítly, mu jako odeslanou nehlásí.
 * Obnovený tah oznámení nezdvojí (klíč oznámení z klíče volání). Při „navrhni“ vznikne karta s odloženým příkazem
 * `customer_reply` ({@see self::defer()}, obsah {@see TemplateReply}): řemeslník vidí text zprávy, po schválení se
 * tvrzení ověří znovu ({@see TemplateDraft}) a zpráva odejde s původem `assistant`. Zprávu skládá {@see TemplateDraft}
 * stejně pro provedení, kartu i schválení.
 *
 * Pojistky před odesláním ({@see refusal()}): nejvýš jedna zpráva na tah ({@see sent()}), stejná šablona témuž
 * zákazníkovi nejvýš jednou za den, nic v režimu „mluvím jen já“ (tah smí jen otázku a oznámení řemeslníkovi) a nic
 * nad tvrdým stropem útraty (zakladatel u #196). Nad tvrdým stropem se myslící tah nespustí (stráž podnětů); tahu,
 * který strop přejde uprostřed, se nástroj dál nabízí a odmítne ho až provedení. TODO(#196): nástroje tahu se dnes
 * nabízejí pevně podle režimu, filtr podle stavu stropu nemají.
 * „Jednou za den“ se čte bez zámku: dva souběžné tahy různých subjektů téhož zákazníka (místnost a zakázka) by v
 * krátkém okně mohly zařadit dvě stejné šablony; strop 3 zahájených zpráv denně platí i tak.
 *
 * TODO(#746): popis nástroje a instrukce Hlídače (i věta o šablonách, které něco potvrzují, #227) jsou nový text
 * pro model, eval případ chybí.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SendCustomerTemplateTool implements CallRiskTypes, Free
{
    public const string NAME = 'send_customer_template';

    public const string QUEUED = 'Zpráva ze šablony je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string ALREADY_SENT = 'V tomhle zamyšlení už zákazníkovi zpráva odešla, druhá neodejde.';

    public const string UNKNOWN = 'Takovou šablonu z přemýšlení posílat nejde, nic neodešlo. Vlastní text zákazníkovi z přemýšlení nepíšeš; vyber šablonu z popisu nástroje, nebo se zeptej řemeslníka (ask_for_decision).';

    public const string CLAIMS = 'Šablona %s chce tvrzení [%s] s ID záznamu, každé jednou; nic neodešlo.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník (režim „mluvím jen já“), z přemýšlení mu nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením.';

    public const string OVER_CAP = 'Útrata firmy dnes přešla tvrdý strop: zákazníkovi z přemýšlení nic nepíšeš. Řemeslníkovi se ozvi otázkou nebo oznámením, nebo mlč.';

    public const string SAME_TODAY = 'Šablonu %s dostal tenhle zákazník dnes už jednou, druhá neodejde.';

    /** Oznámení řemeslníkovi u „proveď a oznam“ s textem zprávy: ženský, mužský tvar. */
    public const array NOTICE = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou), zpráva odejde, jakmile to dovolí okno zpráv: „%s“'];

    /** Totéž v obnoveném tahu, kde se zpráva znovu neskládá. */
    public const array NOTICE_RESUMED = ['Zákazníkovi jsem bez ptaní napsala (oblast máš povolenou).', 'Zákazníkovi jsem bez ptaní napsal (oblast máš povolenou).'];

    private const string DESCRIPTION = 'Pošle zákazníkovi hotovou zprávu ze šablony; vlastním textem mu z přemýšlení nepíšeš. '
        .'Vyber šablonu a k tvrzením dej ID záznamu (třeba ID termínu ze složky). Zákazníkovi tak pošleš nejvýš jednu zprávu a tím zamyšlení končí. '
        .'Když nesedí žádná šablona, zeptej se řemeslníka (ask_for_decision). Šablony: ';

    /** Věta karty se zprávou, která čeká na souhlas: ženský, mužský tvar. */
    public const array CARD = ['Zákazníkovi bych poslala tuhle zprávu. Můžu ji poslat?', 'Zákazníkovi bych poslal tuhle zprávu. Můžu ji poslat?'];

    public function __construct(private TemplateOffers $offers, private MessageTemplates $templates, private TurnJournal $journal, private CustomerOutbox $outbox, private CustomerPersonas $personas, private TemplateDraft $drafts) {}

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
                    'id' => ['type' => 'string', 'description' => 'ID záznamu, o který se tvrzení opírá.'],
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
        $draft = $this->sent($turn) ? ToolOutcome::endingError(self::ALREADY_SENT) : CompanyContext::run($turn->companyId, fn (): array|ToolOutcome => $this->draft($turn, $offer, $ids));

        return $draft instanceof ToolOutcome ? $draft : new Deferral(
            new SubjectRef(RoomSubject::NAME, $draft['room']),
            $this->gendered($turn, self::CARD),
            CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => $draft['text'], 'template' => $offer->name(), 'ids' => $ids], null, TemplateReply::NAME),
        );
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
        $key = $offer->messageKey($ids, TurnKey::template($run->idempotencyKey));
        // Obnovený tah: zpráva pod klíčem volání už je, nic se neověřuje ani neposílá znovu.
        if ($this->outbox->hasMessageIn($turn->companyId, [$key])) {
            return new ToolOutcome(self::QUEUED, notice: $this->gendered($turn, self::NOTICE_RESUMED), endsTurn: true, noticeAfterHandOver: true);
        }
        if ($this->sent($turn)) {
            return ToolOutcome::endingError(self::ALREADY_SENT);
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $offer, $ids, $key): ToolOutcome {
            $draft = $this->draft($turn, $offer, $ids);

            return $draft instanceof ToolOutcome ? $draft : new ToolOutcome(self::QUEUED, notice: sprintf($this->gendered($turn, self::NOTICE), $draft['text']), endsTurn: true, template: $offer->name(), templateClaims: $draft['claims'], templateKey: $key, noticeAfterHandOver: true);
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
     * přijaly; jestli opravdu odejde, rozhodnou až ony (strop, okno).
     */
    public function sent(AssistantTurn $turn): bool
    {
        return $this->journal->steps($turn)->succeeded(self::NAME);
    }

    /**
     * Proč zpráva se šablonou `$template` do místnosti `$room` z myšlení neodejde, nebo `null`. Čte ve firmě tahu.
     * Stejná šablona téhož dne se počítá v jakémkoli stavu: zprávu, kterou řemeslník vrátil nebo strop stáhl, tah
     * ten den znovu neposílá.
     */
    private function refusal(AssistantTurn $turn, string $room, string $template): ?string
    {
        if (CustomerStop::silent($room, allowedWhenSilent: false) !== null) {
            return self::SILENT;
        }
        if (app(SpendingCap::class)->state($turn->companyId) === SpendingCapState::Hard) {
            return self::OVER_CAP;
        }
        $today = (string) Company::current()->timezone->localDate(app(RoomTimeline::class)->clock());
        $sentToday = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->where('direction', MessageDirection::Outbound)
            ->where('template', $template)->where('initiated_by', InitiatedBy::Assistant)->where('local_date', $today)->exists();

        return $sentToday ? sprintf(self::SAME_TODAY, $template) : null;
    }

    /**
     * Tvar věty oznámení podle rodu persony firmy.
     *
     * @param  array{string, string}  $forms  ženský, mužský tvar
     */
    private function gendered(AssistantTurn $turn, array $forms): string
    {
        return $this->personas->of($turn->companyId)->gender->pick(...$forms);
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
     * @return array{room: string, claims: list<TemplateClaim>, text: string}|ToolOutcome
     */
    private function draft(AssistantTurn $turn, TemplateOffer $offer, array $ids): array|ToolOutcome
    {
        $focus = $this->focus($turn);
        $room = $focus['room_id'] ?? null;
        if ($focus === null || $room === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $draft = $this->refusal($turn, $room, $offer->name()) ?? $this->drafts->compose($turn->companyId, $offer, $ids, $focus);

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
