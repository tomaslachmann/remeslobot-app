<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Time\IsoTimeRange;
use Illuminate\Support\Arr;

/**
 * Rozsahy návrhu dohody (`propose_rule`): které Bára smí nabídnout, rozsah z jejího vstupu, co na rozsahu už platí
 * a proč rozsah neprošel. Jedno místo pro kartu z věty řemeslníka i pro kartu `learning` (#1214).
 */
final readonly class RuleScopes
{
    /**
     * Návrh, který by nic nezměnil, kartu nezaloží (živé ověření 5. 12. 2026: Bára slibovala, že bude posílat bez
     * potvrzení). TODO(#746): změna textu pro model bez evalu.
     */
    public const string NO_CHANGE = 'Nic se nenavrhlo, protože by se nic nezměnilo: %s. '
        .'Karty ke schválení proto zůstávají jako dosud. '
        .'Řekni mu to na rovinu a netvrď, že od teď budeš něco dělat jinak nebo bez jeho souhlasu.';

    public function __construct(private ScopeTypes $scopes) {}

    /**
     * Proč by dohoda `$agreement` nic nezměnila ({@see self::NO_CHANGE}), nebo `null`: stejná už platí, nebo to druh pozná
     * sám ({@see ChangesNothing}). Říká to náhled nad platnými dohodami. Návrh, který by něco změnil až na kartě čekající na
     * subjektu tahu `$subject`, zbytečný není (zákaz z téhož tahu jde výjimkou zrušit, review #1783 B1). Ve firmě z kontextu.
     */
    public function noChange(PreviewedAgreement $agreement, SubjectRef $subject): ?ToolOutcome
    {
        $reason = match (true) {
            $agreement->same !== null => "stejná dohoda už platí: „{$agreement->same->sentence}“",
            $agreement->unchanged !== null && ! $this->changesPending($agreement, $subject) => $agreement->unchanged,
            default => null,
        };

        return $reason === null ? null : new ToolOutcome(sprintf(self::NO_CHANGE, $reason));
    }

    /**
     * Měnila by dohoda něco na dohodách téhož druhu, které na subjektu `$subject` teprve čekají na kartě? Čekající karta
     * slouží jen k tomuhle; do náhledu, ze kterého karta slibuje, co Bára smí, nepatří: řemeslník ji může zamítnout.
     */
    private function changesPending(PreviewedAgreement $agreement, SubjectRef $subject): bool
    {
        $kind = $agreement->kind;
        $pending = CommandCards::pending($subject, AgreeRuleCommand::NAME, ['kind' => [$kind->name()]])->map(fn (Proposal $card) => [
            'params' => (array) data_get($card->payload, 'command.input.params', []),
            'specificity' => $this->scopes->get(Arr::string((array) data_get($card->payload, 'command.input'), 'scope_type'))->specificity(),
        ])->all();

        return $kind instanceof ChangesNothing && $kind->unchanged($agreement->params, $agreement->scope->specificity(), array_values($pending)) === null;
    }

    /**
     * Rozsahy, které Bára smí navrhnout: jen ty, jejichž členy kód počítá.
     *
     * @return list<ScopeType>
     */
    public function offered(): array
    {
        return array_values(array_filter($this->scopes->all(), fn (ScopeType $scope) => $scope->countsMembers()));
    }

    /**
     * Nabízený rozsah `$name` s ID z adresy, jak ji Bára viděla u řádku (`people/…`); jinak chyba pro Báru.
     *
     * @return array{ScopeType, string}|ToolOutcome
     */
    public function resolve(string $name, string $value): array|ToolOutcome
    {
        $scope = array_find($this->offered(), fn (ScopeType $scope) => $scope->name() === $name);
        if ($scope === null) {
            return ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.'takový rozsah dohody zatím nenabízíš, vyber ze scope.');
        }
        $value = trim($value);
        $recordKind = $scope->recordKind();
        $scopeId = $recordKind === null || ! str_contains($value, '/') ? $value : RecordAddress::idOf($value, $recordKind);

        return $scopeId === null
            ? ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED."u {$name} pošli ID nebo adresu ".(string) $recordKind.'/… z výsledku jiného nástroje.')
            : [$scope, $scopeId];
    }

    /** Proč dohoda na rozsahu `$scope` neprošla ověřením příkazu; u člověka nebo zakázky mimo firmu i kudy ID najít. */
    public function refusal(Rejection $rejection, ScopeType $scope): ToolOutcome
    {
        return ToolOutcome::error($rejection->reasonCode === AgreeRuleCommand::SCOPE_NOT_FOUND
            ? sprintf(ProposeRuleTool::FIND_SCOPE, SearchRecordsTool::NAME, (string) $scope->recordKind())
            : ProposeRuleTool::NOT_PROPOSED.$rejection->getMessage());
    }

    /**
     * Platné dohody, vedle kterých dohoda `$agreement` platit nemůže a návrh neřekl, kterou nahrazuje
     * ({@see PreviewedAgreement::$replaceable}), s ID a začátkem platnosti pro Báru; `null`, když není co ukázat. Odporující
     * dohody ukončí zápis sám a karta je řekne, volbou modelu nejsou (review #1431 kolo 2 S1). S `none` výpis jen u druhu,
     * který se nesčítá (souběžná verze by je bez řečí vystřídala).
     */
    public function sameScope(PreviewedAgreement $agreement, string $supersedes): ?ToolOutcome
    {
        $stacks = $agreement->kind->stacks();
        if ($agreement->replaceable === [] || ($supersedes !== '' && $stacks)) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $inForce = array_map(fn (RuleInEffect $rule) => [
            'id' => $rule->versionId,
            'sentence' => $rule->sentence,
            'valid_from' => $rule->validFrom === null ? null : IsoTimeRange::instantIn($rule->validFrom, $timezone),
        ], $agreement->replaceable);

        return new ToolOutcome(SourcedResult::of(ProposeRuleTool::NAME, ['in_force' => $inForce])->text."\n\n".($stacks ? ProposeRuleTool::SAME_SCOPE : ProposeRuleTool::SAME_SCOPE_SINGLE));
    }
}
