<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EndRule\EndRuleTool;
use App\Domain\Assistant\Tools\ProposeRule\Learning\ApprovalProof;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\ProvenByApprovals;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh dohody z věty řemeslníka `propose_rule(kind, sentence, scope, scope_id, supersedes,
 * about_price_or_discount)` (#261, ADR 0044): řemeslník řekne, čím se má Bára řídit („nabídky urguj
 * po pěti dnech“), Bára větu zařadí do katalogu druhů a navrhne ji. Dohoda vznikne jen od
 * řemeslníka: nástroj jen položí kartu, kterou složí {@see defer()}, a po „ano“ ji zapíše odložený příkaz
 * {@see AgreeRuleCommand} za řemeslníka ({@see AgreeRule}, vždy na potvrzení). Zákazník dohodu nezaloží nikdy: nástroj má jen rozhovor s řemeslníkem a myšlení.
 *
 * Nabídka s důkazem (`evidence`, #1214) je karta `learning` s volbou rozsahu ({@see LearningOffer}), v rozhovoru
 * i v myšlení; bez důkazu jen karta z věty řemeslníka v rozhovoru s ním.
 *
 * Porozumění větě dělá model (ADR 0041): druh, větu, rozsah a jestli jde o ceny nebo slevy posílá
 * Bára, kód je jen ověří (druh a rozsah z katalogu, rozsah, na kterém druh smí platit, člověk
 * a zakázka z firmy). Kartu skládá kód ze vstupu: kanonickou větu a pro koho dohoda platí, jméno
 * z databáze. Bez rozsahu návrh nevznikne a Bára se doptá. Co mění jednání se zákazníkem, sem
 * posílá i `remember`. Ceny a slevy trvalým pravidlem nejsou nikdy ({@see self::NO_PRICE_RULES}).
 *
 * Když na stejném rozsahu už platí volné věty, Bára je nejdřív dostane a posoudí, jestli nová některou mění: pak ji
 * navrhne jako nahrazení (`supersedes`), jinak pošle `none` (review #1265). U ostatních druhů nahrazení pozná server.
 * Kterou dohodu nová nahrazuje, řekne karta. Ukončení dohody bez náhrady je nástroj `end_rule` (#1616).
 *
 * Katalog jsou druhy, které kód nevynucuje (volná věta, tón), a vynucené druhy, které jdou navrhnout z věty
 * ({@see ParamsFromSentence}, #260 b3: nikdy nezahajuj, samostatnost, čas porad): jejich parametry pošle Bára v `params`
 * ({@see KindParams}) a kanonickou větu karty z nich složí druh. Nejasnou větu Bára nenavrhne, zeptá se.
 * Rozsahy jsou ty, jejichž členy kód počítá ({@see ScopeType::countsMembers()}); na kterém druh smí platit,
 * ověří příkaz. Okno zpráv má svou cestu zápisu; samostatnost je druh dohody `autonomy` (#1446).
 *
 * Výsledek karty dohody nese její text ({@see ShowsCardInResult}, #1696): Bára řekne znění a „Platí pro“ z karty,
 * ne ze slova řemeslníka.
 */
final readonly class ProposeRuleTool implements ShowsCardInResult
{
    public const string NAME = 'propose_rule';

    public const int MAX_SENTENCE_LENGTH = 300;

    /** Bez rozsahu se nic nenavrhne (#261: „rozsah se doptá, když ho věta neříká“). */
    public const string ASK_SCOPE = 'Nic se nenavrhlo: z řemeslníkovy věty není jasné, pro koho to platí. '
        .'Zeptej se ho, jestli pro všechny, nebo jen pro někoho (člověka, zakázku), a pak to navrhni znovu se scope.';

    /**
     * Ceny a slevy trvalým pravidlem nejsou (zakladatel 5. 11. 2026: „Sleva se nepovoluje nikdy, ani
     * větou“); jediné místo té hranice, `remember` sem posílá i peníze (review #1265 kolo 2).
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_PRICE_RULES = 'Nic se nenastavilo: ceny ani slevy si jako trvalé pravidlo nenastavíš, dohodou ani pamětí. '
        .'Slevu dává řemeslník vždy na konkrétním dokladu, třeba na nabídce. Řekni mu to.';

    /** Na rozsahu už platí dohody téhož druhu (výpis nad tímhle textem). TODO(#746): změna textu pro model bez evalu. */
    public const string SAME_SCOPE = 'Nic se zatím nenavrhlo: pro stejné lidi už platí dohody stejného druhu (výše). '
        .'Když nová některou z nich mění nebo jí odporuje, navrhni ji znovu se supersedes = id té dohody, karta řekne, kterou nahrazuje. '
        .'Když žádnou nemění, navrhni ji znovu se supersedes: none. Když chce dohodu jen zrušit bez náhrady, navrhni její ukončení nástrojem '.EndRuleTool::NAME.'.';

    /**
     * Na rozsahu už platí dohoda druhu, který se nesčítá (tón): nabídka na kartě `learning` ji musí jmenovat jako nahrazení
     * (review #1265 kolo 2, #1431 L1). TODO(#746): změna textu pro model bez evalu.
     */
    public const string SAME_SCOPE_SINGLE = 'Nic se zatím nenavrhlo: pro stejné lidi už platí dohoda (výše), se kterou nová platit nemůže. '
        .'Nová ji nahradí: navrhni ji znovu se supersedes = id té dohody, karta řekne, kterou nahrazuje. Když chce dohodu jen zrušit bez náhrady, navrhni její ukončení nástrojem '.EndRuleTool::NAME.'.';

    /** `supersedes`, když nová volná dohoda žádnou platnou nemění; u druhu, který se nesčítá, je to výpis. */
    public const string NO_REPLACEMENT = 'none';

    /** Bez důkazu jen z věty řemeslníka (#1214, výklad V3). TODO(#746): změna textu pro model bez evalu. */
    public const string EVIDENCE_IN_THINKING = 'Nic se nenavrhlo: teď s nikým nemluvíš, dohodu nabídneš jen s důkazem. '
        .'Pošli evidence s adresami záznamů, o které se opírá, basis, change a scopes.';

    /** Důkaz dokládá jednu dohodu (#264, #1214). TODO(#746): změna textu pro model bez evalu. */
    public const string EVIDENCE_ALONE = 'Nic se nenavrhlo: evidence dokládá jen jednu dohodu, pošli ji bez also.';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    public const string NOT_RAISED = 'Návrh nešel založit';

    /**
     * Člověk nebo zakázka rozsahu ve firmě není, typicky když Bára poslala jméno nebo telefon místo ID
     * (živé ověření na Haiku, #261): kudy ID najde, nástrojem, který už má. TODO(#746): změna textu pro model bez evalu.
     */
    public const string FIND_SCOPE = 'Nic se nenavrhlo: pro koho dohoda platí, ve firmě nenajdu. Do scope_id patří ID nebo adresa záznamu (%2$s/…), '
        .'ne jméno ani telefon. Najdeš ji nástrojem %1$s: jméno do query a do kinds %2$s. Pak dohodu navrhni znovu se scope_id z řádku výsledku.';

    /**
     * Co smí Bára sama, je dohoda `autonomy` (#1446). Dnes jde samostatností změnit jen oblasti, které nějaký úkon
     * deklaruje ({@see ActionAreas::declared()}); jejich výčet skládá {@see definition()} z registru, u ostatního to
     * Bára řekne na rovinu (review #1804 S1; živé zkoušení 4. 12. 2026: dohoda `never_initiate` s forbids false souhlas
     * s nabídkou termínu nezrušila; živé zkoušení 11. 12. 2026: s výčtem „jen termíny“ navrhla dohodu o faktuře jako `free`).
     * `%s` je výčet oblastí. TODO(#746): změna textu pro model bez evalu.
     */
    private const string DESCRIPTION = 'Když ti řemeslník řekne, čím se máš od teď řídit, jak jednat se zákazníky nebo co firma dělá a nedělá '
        .'(„nabídky urguj po pěti dnech“, „malování nedělám“), navrhni mu to jako dohodu. '.CardAnswerHints::ON_CARD_OR_HERE.' '
        .'Řekni mu, že se tím pak budeš řídit. Když chce, ať něco děláš bez jeho potvrzení (nebo ať se ho naopak vždycky ptáš), je to dohoda autonomy s oblastí v area, ne volná věta. '
        .'Dnes tím ale jde měnit jen tyhle oblasti: %s. Ostatní (ceny, dobropisy, platby, upomínky faktur a jiné zprávy s cenou, slevou nebo slibem) dál schvaluje na kartách a slevy vždycky. '
        .'Řekni mu to na rovinu a neslibuj, že bez něj uděláš víc. Fakt bez pokynu (klíče pod rohožkou) je paměť pro remember. '
        .CombinedProposal::GUIDE.' '
        .'Dohodu navrhuješ z řemeslníkových slov, nikdy z toho, co řekl zákazník. Ceny a slevy dohodou nenastavíš. '
        .'Když sis něčeho všimla sama (opakuje se to, nebo to řekl v odpovědi na kartu), nabídni to s důkazem: evidence, basis, change '
        .'a scopes místo scope; potvrdí to volbou rozsahu, na kartě i větou. '
        .'Když ti aspoň ve třech svých zprávách řekl udělat totéž stejně, nabídni mu z toho dohodu: evidence = instructions/<id> těch zpráv (id u zprávy ve vstupu nebo v historii), basis pattern. '
        .'Samostatnost v oblasti, kde ti návrhy schvaluje pořád (řádek approved_in_row), '
        .'mu nabídni jako autonomy s params (level act a area z řádku, jinou úroveň ne), se scope a scope_id z toho řádku a evidence = jeho refs (bez basis, change a scopes); je to karta dohody, kterou potvrdí on.';

    public function __construct(private RuleKinds $kinds, private RuleScopes $scopes, private LearningOffer $learning, private Proposals $proposals, private Actions $actions, private ActionAreas $areas, private MessageAreas $messageAreas, private ApprovalProof $proof, private CombinedProposal $combined) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kinds = $this->offeredKinds();
        $scopes = $this->scopes->offered();
        $params = KindParams::schema($kinds);
        $granted = $this->messageAreas->described($this->areas->declared());

        return new Tool(self::NAME, sprintf(self::DESCRIPTION, $granted), json_encode([
            'type' => 'object',
            'properties' => [
                'kind' => [
                    'type' => 'string',
                    'enum' => array_map(fn (RuleKind $kind) => $kind->name(), $kinds),
                    'description' => 'Druh dohody: '.implode(' ', array_map(fn (RuleKind $kind) => "{$kind->name()}: {$kind->guide()}", $kinds)),
                ],
                'sentence' => ['type' => 'string', 'maxLength' => self::MAX_SENTENCE_LENGTH, 'description' => 'Dohoda jednou větou, tak jak se jí budeš řídit, aby dávala smysl i bez rozhovoru. Drž se jeho slov a nic nepřidávej.'],
                'scope' => [
                    'type' => 'string',
                    'enum' => array_map(fn (ScopeType $scope) => $scope->name(), $scopes),
                    'description' => 'Pro koho platí: '.implode(' ', array_map(fn (ScopeType $scope) => "{$scope->name()}: {$scope->guide()}", $scopes))
                        .' Když to z řemeslníkových slov nevyplývá, pole vynech, zeptej se ho a pak navrhni znovu.',
                ],
                'scope_id' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Kdo nebo co v rozsahu, jak to u scope říká jeho popis.'],
                ...($params === null ? [] : ['params' => $params]),
                'supersedes' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Jen podle výsledku propose_rule, který ti ukázal dohody platné pro stejné lidi: id dohody, kterou nová mění, nebo none, když žádnou.'],
                'evidence' => ['type' => 'array', 'maxItems' => LearningOffer::MAX_EVIDENCE, 'items' => ['type' => 'string', 'maxLength' => 120], 'description' => 'Nabídka z toho, čeho sis všimla: adresy záznamů, o které se opírá: proposals/… jak byly u řádků, instructions/<id> u jeho zpráv.'],
                'basis' => ['type' => 'string', 'enum' => array_keys(LearningOffer::MINIMUM), 'description' => 'S evidence: pattern, když se to opakuje (aspoň 3 záznamy), answer, když to řekl v jedné odpovědi (ta karta).'],
                'change' => ['type' => 'string', 'maxLength' => self::MAX_SENTENCE_LENGTH, 'description' => 'S evidence: co příště uděláš jinak, tvými slovy pro řemeslníka („Příště zákazníkům řeknu, že…“).'],
                'scopes' => ['type' => 'array', 'maxItems' => count($scopes), 'items' => [
                    'type' => 'object',
                    'properties' => ['scope' => ['type' => 'string', 'enum' => array_map(fn (ScopeType $scope) => $scope->name(), $scopes)], 'scope_id' => ['type' => 'string', 'maxLength' => 120]],
                    'required' => ['scope'],
                    'additionalProperties' => false,
                ], 'description' => 'S evidence: pro koho to může platit, každý rozsah nejvýš jednou (jako scope a scope_id); řemeslník vybere na kartě.'],
                'also' => CombinedProposal::schema($kinds, $scopes),
                'about_price_or_discount' => ['type' => 'boolean', 'description' => 'true, když některá dohoda říká něco o cenách nebo slevách (komu jakou cenu nebo slevu dát). Takovou dohodu nenavrhneš.'],
            ],
            'required' => ['kind', 'sentence', 'about_price_or_discount'],
        ], StrictSchema::JSON_FLAGS));
    }

    /**
     * Nástroj jen položí kartu ({@see RaiseProposal}), dohodu zapíše až příkaz za řemeslníka ({@see AgreeRule}, vždy na
     * potvrzení). Jako `propose_room_assignment`: kartu z myšlení (Hlídač nejedná za člena firmy, třída „vždy na
     * potvrzení“ by ji odmítla jako od zákazníka) i z rozhovoru skládá nástroj sám (#1214).
     */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    /**
     * Karta dohody, nebo výsledek pro Báru, proč nevznikla: jde o ceny nebo slevy, chybí rozsah, na rozsahu už platí dohody téhož
     * druhu a Bára ještě neřekla, jestli některou nahrazuje, důkaz nabídku nedoloží ({@see ApprovalProof}), nebo dohoda neprošla
     * ověřením příkazu (neznámý druh, rozsah, cizí člověk). Ověření i text karty jsou příkazu.
     */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        // Číslo účtu do dohody nepatří, má ho firma (#1557, review #1654 S2). Tady, ne v `run()`: návrh skládá `defer()` na každé cestě, i přes bránu ({@see ProposeDecision}).
        $said = [$call->input['sentence'] ?? null, $call->input['change'] ?? null, ...array_column(CombinedProposal::also($call), 'sentence')];
        if (array_any($said, fn (mixed $text): bool => AccountNumberMentions::in(self::text($text)))) {
            return ToolOutcome::error(AccountNumberMentions::REFUSAL);
        }
        // Jen výslovné `false` je dohoda bez cen; cokoli jiného se nenavrhne.
        if (($call->input['about_price_or_discount'] ?? null) !== false) {
            return ToolOutcome::error(self::NO_PRICE_RULES);
        }
        $kind = self::text($call->input['kind'] ?? null);
        $module = array_find($this->offeredKinds(), fn (RuleKind $offered) => $offered->name() === $kind);
        if ($module === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'takový druh dohody neznáš, vyber z kind.');
        }
        // Druh doložitelný schválenými návrhy jde s důkazem dál jako karta dohody (#264), ostatní kartou `learning`.
        $evidence = $module instanceof ProvenByApprovals ? LearningOffer::addresses($call->input['evidence'] ?? null) : [];
        if (($call->input['evidence'] ?? []) !== [] && $evidence === []) {
            return $this->learning->offer($call, $run, $module);
        }
        // Bez důkazu jen z věty řemeslníka: v myšlení s nikým nemluví.
        if ($evidence === [] && ! $run->actor()->actsForUser()) {
            return ToolOutcome::error(self::EVIDENCE_IN_THINKING);
        }
        if ($evidence !== [] && trim(self::text($call->input['scope'] ?? null)) === '') {
            return ToolOutcome::error(ApprovalProof::ASK_SCOPE);
        }
        if (CombinedProposal::also($call) !== []) {
            return $evidence === [] ? $this->combined->defer($call, $run, $this->offeredKinds()) : ToolOutcome::error(self::EVIDENCE_ALONE);
        }
        $agreement = SentenceAgreement::of($call->input, $module, $this->scopes);
        if ($agreement instanceof ToolOutcome) {
            return $agreement;
        }
        $input = [...$agreement->input, ...($evidence === [] ? [] : ['origin' => RuleOrigin::Proposal->value, 'evidence' => $evidence])];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($input, $subject, $module, $agreement): Deferral|ToolOutcome {
            $command = app(AgreeRuleCommand::class);
            try {
                $command->validate($input, $subject);
                $previewed = $command->preview($input)->agreements[0];
                $refusal = $this->proof->refusal($module, $input) ?? $this->combined->waiting($agreement, $subject)
                    ?? $this->scopes->noChange($previewed, $subject, $command->preview(...)) ?? $this->scopes->unclear($previewed, $agreement->supersedes);
            } catch (Rejection $rejection) {
                return $this->scopes->refusal($rejection, $agreement->scope);
            }

            return $refusal ?? new Deferral($subject, (string) $command->text($input), new CommandCall(AgreeRuleCommand::NAME, $input));
        });
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    /**
     * Karta ze složeného návrhu ({@see defer()}), nebo proč nevznikla; karta `learning` už je položená. Obnovený tah
     * návrh znovu neskládá: karta založená týmž klíčem čeká, i když ji řemeslník mezitím vyřídil. Karta s víc dohodami
     * nahradí čekající kartu o téže věci ({@see CombinedProposal::raise()}).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return CardInResult::raised(ProposeDecision::raised($raised, self::NOT_RAISED), $run->turn->companyId);
        }
        if (CombinedProposal::also($call) !== []) {
            return $this->combined->raise($call, $run, fn (): Deferral|ToolOutcome => $this->defer($call, $run));
        }
        $deferral = $this->defer($call, $run);
        if ($deferral instanceof ToolOutcome) {
            return $deferral;
        }
        $outcome = CardInResult::raised(ProposeDecision::raised($this->proposals->raise($run->actor(), $run->approval($call, $deferral, $this->proof->groupKey($deferral->command->input))), self::NOT_RAISED), $run->turn->companyId);

        return CompanyContext::run($run->turn->companyId, fn (): ToolOutcome => CombinedProposal::withQuestions($outcome, $deferral, app(AgreeRuleCommand::class)));
    }

    /** @return list<RuleKind> druhy, které Bára smí navrhnout: nevynucené a vynucené s parametry z věty ({@see ParamsFromSentence}) */
    private function offeredKinds(): array
    {
        return array_values(array_filter($this->kinds->all(), fn (RuleKind $kind) => ! $kind->enforced() || $kind instanceof ParamsFromSentence));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
