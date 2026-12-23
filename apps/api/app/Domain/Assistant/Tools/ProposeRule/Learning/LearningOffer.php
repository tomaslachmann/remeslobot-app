<?php

namespace App\Domain\Assistant\Tools\ProposeRule\Learning;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Evidence\EvidenceKinds;
use App\Domain\Assistant\Rejections\OfferRefusals;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ProposeRule\RuleScopes;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Rules\Kinds\ParamsFromSentence;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Tenancy\CompanyContext;

/**
 * Nabídka z pozorování (#1214, návrh #1207 §2.4): `propose_rule` s důkazem. Kód ověří, že každá adresa důkazu je
 * důkaz ve firmě, u karty vyřízená člověkem ({@see EvidenceKinds}), a spočítá různé adresy proti nejmenšímu počtu
 * podle `basis`, který řekne Bára ({@see self::MINIMUM}; text kód nečte, ADR 0041), i proti nejmenšímu počtu druhu
 * záznamu ({@see EvidenceKinds::short()}: tři stejné pokyny, #433). Neplatná, cizí, neexistující
 * i nevyřízená adresa dopadne stejně: nic se nenavrhne a Bára dostane chybu. Každý nabídnutý rozsah projde ověřením
 * příkazu dohody jako karta z věty řemeslníka; nahradit dohodu (`supersedes`) jde jen s jedním rozsahem a karta řekne,
 * kterou dohodu nahradí (`replaces`). Nabídku s pevným cílem (druh, kterého platí na rozsahu jedna dohoda), kterou řemeslník
 * v poslední měsíc odmítl, kód zastaví ({@see OfferRefusals::refusing()}, #1215), a stejně nabídku opřenou o pokyn
 * z odmítnuté nabídky ({@see OfferRefusals::refusingEvidence()}, #433). Výsledek je otázka `learning` ({@see LearningContent}): řemeslník vybere rozsah,
 * nebo „Ne“; dohoda vznikne až po jeho volbě.
 */
final readonly class LearningOffer
{
    /** Nejmenší počet různých záznamů důkazu: vzor aspoň tři, jedna odpověď řemeslníka jedna (orchestrátor 21. 11. 2026). */
    public const array MINIMUM = ['pattern' => 3, 'answer' => 1];

    public const int MAX_EVIDENCE = 20;

    /** TODO(#746): texty pro model bez evalu. */
    public const string ASKED = 'Karta s nabídkou čeká na řemeslníka. Dokud nevybere, pro koho to platí, nic se nezapamatovalo.';

    public const string UNKNOWN_EVIDENCE = 'Nic se nenavrhlo: o záznam %s z evidence se opřít nejde. proposals/… musí být karta firmy, na kterou už někdo odpověděl, '
        .'instructions/… zpráva, kterou ti v tomhle rozhovoru napsal nebo na kartě ťukl řemeslník sám. Adresy pošli tak, jak byly u řádků a u zpráv.';

    public const string TOO_FEW = 'Nic se nenavrhlo: nabídka %s potřebuje aspoň %d různé záznamy v evidence, máš %d. '
        .'Když jich víc nemáš, nenabízej to.';

    public const string DECLINED = 'Nic se nenavrhlo: tohle ti řemeslník na kartě (%s) v posledním měsíci odmítl. Neptej se znovu, počkej, až měsíc uplyne.';

    public const string ASK_BASIS = 'Nic se nenavrhlo: v basis řekni, jestli se to opakuje (pattern), nebo to řemeslník řekl v jedné odpovědi (answer).';

    public const string ASK_CHANGE = 'Nic se nenavrhlo: v change řekni svými slovy, co příště uděláš jinak.';

    public const string ASK_SCOPES = 'Nic se nenavrhlo: ve scopes nabídni, pro koho to může platit, každý rozsah nejvýš jednou. Vybere řemeslník na kartě.';

    /**
     * Vynucenou dohodu z věty (#260 b3) kartou `learning` nenabízí, karta parametry nenese (review #1431 S2). Druh
     * doložitelný schválenými návrhy jde kartou dohody ({@see ApprovalProof}, #264) a sem se nedostane.
     */
    public const string FROM_SENTENCE_ONLY = 'Nic se nenavrhlo: dohodu %s z toho, čeho sis všimla, nenabízíš, jen z řemeslníkovy věty v rozhovoru. '
        .'Když na to přijde řeč, zeptej se ho.';

    public const string ONE_SCOPE_TO_REPLACE = 'Nic se nenavrhlo: nahradit dohodu jde jen s jedním rozsahem ve scopes, tím, na kterém nahrazovaná platí.';

    public function __construct(private RuleScopes $scopes, private EvidenceKinds $evidence, private TurnQuestion $question, private OfferRefusals $declined) {}

    public function offer(ToolCall $call, ToolRun $run, RuleKind $kind): ToolOutcome
    {
        if ($kind instanceof ParamsFromSentence) {
            return ToolOutcome::error(sprintf(self::FROM_SENTENCE_ONLY, $kind->name()));
        }
        $basis = $call->input['basis'] ?? null;
        $minimum = is_string($basis) ? self::MINIMUM[$basis] ?? null : null;
        if ($minimum === null) {
            return ToolOutcome::error(self::ASK_BASIS);
        }
        $evidence = self::addresses($call->input['evidence'] ?? null);
        if (count($evidence) < $minimum) {
            return ToolOutcome::error(sprintf(self::TOO_FEW, $basis, $minimum, count($evidence)));
        }
        $short = $this->evidence->short($evidence);
        if ($short !== null) {
            return ToolOutcome::error(sprintf(self::TOO_FEW, $short['kind'], $short['minimum'], $short['count']));
        }
        $change = trim(self::text($call->input['change'] ?? null));
        if ($change === '') {
            return ToolOutcome::error(self::ASK_CHANGE);
        }
        $scopes = $this->scopes($call->input['scopes'] ?? null);
        if (! is_array($scopes)) {
            return $scopes;
        }
        $supersedes = trim(self::text($call->input['supersedes'] ?? null));
        $superseded = in_array($supersedes, ['', ProposeRuleTool::NO_REPLACEMENT], true) ? null : $supersedes;
        if ($superseded !== null && count($scopes) > 1) {
            return ToolOutcome::error(self::ONE_SCOPE_TO_REPLACE);
        }
        $rule = ['kind' => $kind->name(), 'sentence' => trim(self::text($call->input['sentence'] ?? null)), ...($superseded === null ? [] : ['supersedes' => $superseded])];
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $offered = CompanyContext::run($run->turn->companyId, fn (): array|ToolOutcome => $this->verified($evidence, $scopes, $rule, $kind, $supersedes, $subject));
        if ($offered instanceof ToolOutcome) {
            return $offered;
        }

        return $this->question->ask($call, $run, ['kind' => LearningContent::NAME, 'change' => $change, ...$offered, 'evidence' => $evidence], self::ASKED);
    }

    /**
     * Ověřený důkaz a rozsahy ve firmě z kontextu: věta dohody a rozsahy karty s popiskem, nebo proč nabídka nevznikne.
     *
     * @param  list<string>  $evidence
     * @param  list<array{ScopeType, string}>  $scopes
     * @param  array{kind: string, sentence: string, supersedes?: string}  $rule  vstup příkazu dohody bez rozsahu
     * @return array{rule_kind: string, sentence: string, replaces?: array{rule_id: string, sentence: string}, scopes: list<array<string, string>>}|ToolOutcome
     */
    private function verified(array $evidence, array $scopes, array $rule, RuleKind $kind, string $supersedes, SubjectRef $subject): array|ToolOutcome
    {
        $unknown = array_find($evidence, fn (string $address) => ! $this->evidence->proves($address, $subject));
        if ($unknown !== null) {
            return ToolOutcome::error(sprintf(self::UNKNOWN_EVIDENCE, $unknown));
        }
        $command = app(AgreeRuleCommand::class);
        $sentence = $rule['sentence'];
        $replaces = null;
        $offered = [];
        foreach ($scopes as [$scope, $scopeId]) {
            $where = ['scope_type' => $scope->name(), ...($scopeId === '' ? [] : ['scope_id' => $scopeId])];
            try {
                $command->validate([...$rule, ...$where], $subject);
                $sameScope = $this->scopes->sameScope($kind, $scope, $scopeId, [], $supersedes);
                $described = $command->described([...$rule, ...$where]);
            } catch (Rejection $rejection) {
                return $this->scopes->refusal($rejection, $scope);
            }
            if ($sameScope !== null) {
                return $sameScope;
            }
            $sentence = $described['sentence'];
            $replaces = $described['replaces'];
            $offered[] = [...$where, 'label' => $described['scope']];
        }

        $declined = $this->declined->refusing($rule['kind'], $offered) ?? $this->declined->refusingEvidence($this->evidence->spentByRefusal($evidence));
        if ($declined !== null) {
            return ToolOutcome::error(sprintf(self::DECLINED, SettledCards::ref($declined)));
        }

        // Nahrazení nese i větu nahrazované dohody, ať ji karta řekne; bez ní karta nevznikne (fail-closed).
        $replacing = isset($rule['supersedes']) ? ['replaces' => ['rule_id' => $rule['supersedes'], 'sentence' => (string) $replaces]] : [];

        return ['rule_kind' => $rule['kind'], 'sentence' => $sentence, ...$replacing, 'scopes' => $offered];
    }

    /**
     * Rozsahy ze vstupu, každý typ nejvýš jednou, nebo chyba pro Báru.
     *
     * @return list<array{ScopeType, string}>|ToolOutcome
     */
    private function scopes(mixed $input): array|ToolOutcome
    {
        $resolved = [];
        foreach (is_array($input) ? $input : [] as $entry) {
            $name = trim(self::text(is_array($entry) ? $entry['scope'] ?? null : null));
            $scope = $this->scopes->resolve($name, self::text(is_array($entry) ? $entry['scope_id'] ?? null : null));
            if ($scope instanceof ToolOutcome || isset($resolved[$name])) {
                return $scope instanceof ToolOutcome ? $scope : ToolOutcome::error(self::ASK_SCOPES);
            }
            $resolved[$name] = $scope;
        }

        return $resolved === [] ? ToolOutcome::error(self::ASK_SCOPES) : array_values($resolved);
    }

    /**
     * Různé adresy důkazu, jak je Bára poslala (bez mezer kolem, malými písmeny).
     *
     * @return list<string>
     */
    public static function addresses(mixed $evidence): array
    {
        $texts = array_map(fn (mixed $address) => strtolower(trim(self::text($address))), is_array($evidence) ? $evidence : []);

        return array_values(array_unique(array_filter($texts, fn (string $address) => $address !== '')));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
