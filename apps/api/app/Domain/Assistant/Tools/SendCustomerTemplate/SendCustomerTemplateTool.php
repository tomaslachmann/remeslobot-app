<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
 * Obnovený tah oznámení nezdvojí (klíč oznámení z klíče volání). TODO(#227): kartu s odloženým příkazem (`defer()`)
 * pro „navrhni“ přidá část 2c; do té doby „navrhni“ vrátí modelu {@see PROMISES} a zákazníkovi nic neodejde.
 *
 * Pojistky před odesláním: nejvýš jedna zpráva na tah ({@see sent()}), ostatní ({@see TemplateGuards}) stejná šablona
 * jednou za den, nic v režimu „mluvím jen já“ (tah smí jen otázku a oznámení řemeslníkovi) a nic nad tvrdým stropem
 * útraty (zakladatel u #196). Nad tvrdým stropem se myslící tah nad zákazníkem nespustí (stráž podnětů) a tahu, který
 * začne nad ním, se nástroj nenabízí ({@see offered()}). Tah, který strop přejde uprostřed, má nástroje dál stejné
 * ({@see ConditionalOffer}), proto zprávu odmítne až provedení.
 *
 * TODO(#746): popis nástroje a instrukce Hlídače (i věta o šablonách, které něco potvrzují, #227) jsou nový text
 * pro model, eval případ chybí.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SendCustomerTemplateTool implements CallRiskTypes, ConditionalOffer, Free
{
    public const string NAME = 'send_customer_template';

    public const string QUEUED = 'Zpráva ze šablony je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string ALREADY_SENT = 'V tomhle zamyšlení už zákazníkovi zpráva odešla, druhá neodejde.';

    /** TODO(#1281): vlastní text z myšlení po kontrole tvrzení; do té doby se volný text odmítá. */
    public const string UNKNOWN = 'Takovou šablonu z přemýšlení posílat nejde, nic neodešlo. Vlastní text zákazníkovi z přemýšlení nepíšeš; vyber šablonu z popisu nástroje, nebo se zeptej řemeslníka (ask_for_decision).';

    public const string CLAIMS = 'Šablona %s chce tvrzení [%s] s ID záznamu, každé jednou; nic neodešlo.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    /** Slibující šablona bez povolené oblasti, dokud karta „navrhni“ není (TODO(#227), review #1286 S1). */
    public const string PROMISES = 'Šablona %s zákazníkovi něco slibuje a bez řemeslníka z přemýšlení neodejde. Zeptej se ho (ask_for_decision).';

    private const string DESCRIPTION = 'Pošle zákazníkovi hotovou zprávu ze šablony; vlastním textem mu z přemýšlení nepíšeš. '
        .'Vyber šablonu a k tvrzením dej ID záznamu (třeba ID termínu ze složky). Zákazníkovi tak pošleš nejvýš jednu zprávu a tím zamyšlení končí. '
        .'Když nesedí žádná šablona, zeptej se řemeslníka (ask_for_decision). Šablony: ';

    public function __construct(private TemplateOffers $offers, private MessageTemplates $templates, private TurnJournal $journal, private CustomerOutbox $outbox, private CustomerPersonas $personas, private TemplateGuards $guards, private TemplateNotice $notice) {}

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
        $offer = $this->offer($call);
        $area = $offer === null ? null : $this->templates->get($offer->name())->area();

        return $area === null ? [] : [$area];
    }

    /** Zákazník místnosti, kam zpráva půjde, ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->focus($turn)['person_id'] ?? null;
    }

    /** TODO(#227): část 2c tu vrátí kartu s odloženým příkazem `customer_reply`; do té doby se model má zeptat řemeslníka. */
    public function defer(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $offer = $this->offer($call);

        return ToolOutcome::error($offer === null ? self::UNKNOWN : sprintf(self::PROMISES, $offer->name()));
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
        $offer = $this->offer($call);
        if ($offer === null) {
            return ToolOutcome::error(self::UNKNOWN);
        }
        $ids = $this->ids($call, $offer);
        if ($ids === null) {
            return ToolOutcome::error(sprintf(self::CLAIMS, $offer->name(), implode(', ', $offer->claimKinds())));
        }
        $key = $offer->messageKey($ids, TurnKey::template($run->idempotencyKey));
        // Obnovený tah: zpráva pod klíčem volání už je, nic se neověřuje ani neposílá znovu.
        if ($this->outbox->hasMessageIn($turn->companyId, [$key])) {
            return new ToolOutcome(self::QUEUED, notice: $this->notice->resumed($turn, $key), endsTurn: true, noticeAfterHandOver: true);
        }
        if ($this->sent($turn)) {
            return ToolOutcome::endingError(self::ALREADY_SENT);
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $offer, $ids, $key): ToolOutcome {
            $focus = $this->focus($turn);
            $room = $focus['room_id'] ?? null;
            if ($focus === null || $room === null) {
                return ToolOutcome::error(self::NO_CUSTOMER);
            }
            $claims = $this->guards->refusal($turn, $room, $offer->name()) ?? $offer->claims($ids, $focus);

            if (is_string($claims)) {
                return ToolOutcome::error($claims);
            }
            $text = $this->templates->render($offer->name(), ...$claims)->text($this->personas->of($turn->companyId));

            return new ToolOutcome(self::QUEUED, notice: $this->notice->told($turn, $text), endsTurn: true, template: $offer->name(), templateClaims: $claims, templateKey: $key, noticeAfterHandOver: true);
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

    /** Nabídka z katalogu podle `template_id` volání, nebo `null` (šablona mimo katalog). */
    private function offer(ToolCall $call): ?TemplateOffer
    {
        $templateId = $call->input['template_id'] ?? null;

        return is_string($templateId) ? $this->offers->find($templateId) : null;
    }

    /**
     * ID záznamů podle druhu tvrzení, nebo `null`, když druhy nejsou přesně ty, které šablona chce.
     *
     * @return array<string, string>|null
     */
    private function ids(ToolCall $call, TemplateOffer $offer): ?array
    {
        $claims = $call->input['claims'] ?? null;
        $ids = [];
        foreach (is_array($claims) ? $claims : [null] as $claim) {
            $kind = is_array($claim) ? ($claim['kind'] ?? null) : null;
            $id = is_array($claim) ? ($claim['id'] ?? null) : null;
            if (! is_string($kind) || ! is_string($id) || isset($ids[$kind])) {
                return null;
            }
            $ids[$kind] = $id;
        }
        $wanted = $offer->claimKinds();
        $given = array_keys($ids);
        sort($wanted);
        sort($given);

        return $given === $wanted ? $ids : null;
    }

    /**
     * Ohnisko složky subjektu tahu, nebo `null`, když subjekt mezitím zmizel. Čte ve firmě tahu.
     *
     * @return Focus|null
     */
    private function focus(AssistantTurn $turn): ?array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): ?array {
            try {
                return app(DossierSubjects::class)->get($turn->subjectType)->focus($turn->subjectId);
            } catch (ModelNotFoundException) {
                return null;
            }
        });
    }
}
