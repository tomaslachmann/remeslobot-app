<?php

namespace App\Domain\Assistant\Tools\ProposeRule;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\Scopes\ScopeType;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Víc dohod z jedné věty řemeslníka (`propose_rule` s polem `also`, #2538) na jedné kartě {@see AgreeRulesCommand}. Větu
 * na dohody dělí model (ADR 0041), kód každou ověří jako jedinou. Která dohoda se nahrazuje, pozná server; Báry se ptá jen
 * u volných vět, kde to jinak poznat nejde.
 */
final readonly class CombinedProposal
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string GUIDE = 'Když jedna jeho věta znamená víc dohod („účetní to posílej sama a neotravuj mě s tím“ je activity, autonomy i notify), pošli je všechny jedním voláním: '
        .'první jako obvykle, další v also. Každá má vlastní scope, řekne-li to věta. Pošli i tu, která už platí, ať karta řekne celé chování. '
        .'Když takovou čekající kartu mění, pošli znovu všechny její dohody, jak je chce teď.';

    /** Ke které dohodě výsledek patří. TODO(#746): text pro model bez evalu. */
    private const string PART = 'U dohody „%s“: ';

    /** Od kolika otázek Bára nabídne projít je jednu po druhé (zakladatel 31. 12. 2026: bez limitu, od tří nabídnout). */
    private const int MANY_QUESTIONS = 3;

    /** TODO(#746): text pro model bez evalu. */
    private const string OFFER_ONE_BY_ONE = 'Karta se ho ptá na několik věcí, celkem %d. Řekni mu to takhle, jen s tímhle počtem slovem: „Potřebuju si s tebou ujasnit ještě tři věci. Můžeš mi odpovědět na kartě, nebo je spolu projdeme jednu po druhé.“ Když je bude chtít projít, navrhni dohody jednu po druhé, každou na vlastní kartě.';

    /** TODO(#746): text pro model bez evalu. */
    private const string WAITS_COMBINED = 'Nic se nenavrhlo: na tuhle dohodu už čeká karta, na které je víc dohod (%s). '
        .'Pošli znovu všechny, jak je chce teď (první a ostatní v also), a karta se nahradí. Když chce jen tuhle jednu, tu kartu nejdřív stáhni nástrojem '.WithdrawProposalTool::NAME.'.';

    public function __construct(private RuleScopes $scopes, private RuleKinds $kinds, private AgreeRulesCommand $command, private CommandCards $cards) {}

    /**
     * Schéma pole `also`. Parametry nevyjmenovává, jsou stejné jako u hlavní dohody; ověří je druh.
     *
     * @param  list<RuleKind>  $kinds
     * @param  list<ScopeType>  $scopes
     * @return array<string, mixed>
     */
    public static function schema(array $kinds, array $scopes): array
    {
        return ['type' => 'array', 'maxItems' => AgreementPreview::MAX_PARTS - 1, 'items' => [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => array_map(fn (RuleKind $kind): string => $kind->name(), $kinds)],
                'sentence' => ['type' => 'string', 'maxLength' => ProposeRuleTool::MAX_SENTENCE_LENGTH],
                'scope' => ['type' => 'string', 'enum' => array_map(fn (ScopeType $scope): string => $scope->name(), $scopes)],
                'scope_id' => ['type' => 'string', 'maxLength' => 120],
                'params' => ['type' => 'object'],
                'supersedes' => ['type' => 'string', 'maxLength' => 120],
            ],
            'required' => ['kind', 'sentence', 'scope'],
            'additionalProperties' => false,
        ], 'description' => 'Další dohody z téže řemeslníkovy věty; pole jako u první dohody.'];
    }

    /**
     * Další dohody volání tak, jak je model poslal.
     *
     * @return list<array<mixed>>
     */
    public static function also(ToolCall $call): array
    {
        $also = $call->input['also'] ?? null;

        return is_array($also) ? array_values(array_filter($also, is_array(...))) : [];
    }

    /**
     * Karta se všemi dohodami volání, nebo výsledek pro Báru, proč nevznikla.
     *
     * @param  list<RuleKind>  $offered  druhy, které Bára smí navrhnout
     */
    public function defer(ToolCall $call, ToolRun $run, array $offered): Deferral|ToolOutcome
    {
        $parts = [];
        foreach ([$call->input, ...self::also($call)] as $given) {
            $kind = array_find($offered, fn (RuleKind $kind): bool => $kind->name() === ($given['kind'] ?? null));
            $part = $kind === null ? ToolOutcome::error(ProposeRuleTool::NOT_PROPOSED.'takový druh dohody neznáš, vyber z kind.') : SentenceAgreement::of($given, $kind, $this->scopes);
            if ($part instanceof ToolOutcome) {
                return self::about($given['sentence'] ?? null, $part);
            }
            $parts[] = $part;
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, fn (): Deferral|ToolOutcome => $this->card($parts, $subject));
    }

    /** @param  non-empty-list<SentenceAgreement>  $parts */
    private function card(array $parts, SubjectRef $subject): Deferral|ToolOutcome
    {
        $input = ['parts' => array_map(fn (SentenceAgreement $part): array => $part->input, $parts)];
        try {
            $this->command->validate($input, $subject);
            $agreements = $this->command->preview($input)->agreements;
        } catch (Rejection $rejection) {
            return $this->scopes->refusal($rejection, (array_find($parts, fn (SentenceAgreement $part): bool => $part->scope->recordKind() !== null) ?? $parts[0])->scope);
        }
        foreach ($agreements as $i => $agreement) {
            $unclear = $this->scopes->unclear($agreement, $parts[$i]->supersedes);
            if ($unclear !== null) {
                return self::about($agreement->sentence, $unclear);
            }
        }
        if (array_all($agreements, fn (PreviewedAgreement $agreement): bool => $agreement->holds)) {
            return new ToolOutcome(sprintf(RuleScopes::NO_CHANGE, 'všechno z toho už platí: '.implode(' ', array_map(fn (PreviewedAgreement $agreement): string => "„{$agreement->sentence}“", $agreements))));
        }

        return new Deferral($subject, (string) $this->command->text($input), new CommandCall(AgreeRulesCommand::NAME, $input));
    }

    private static function about(mixed $sentence, ToolOutcome $outcome): ToolOutcome
    {
        return $outcome->saying(sprintf(self::PART, is_string($sentence) ? $sentence : '').$outcome->text);
    }

    /**
     * Výsledek `$outcome` s kartou dohod `$card` ve firmě z kontextu, a když se karta ptá na hodně střetů, co má Bára nabídnout.
     */
    public static function withQuestions(ToolOutcome $outcome, Deferral $card): ToolOutcome
    {
        $command = app(DeferredCommands::class)->get($card->command->name);
        try {
            $questions = $outcome->isError || $outcome->proposalId === null || ! $command instanceof ProposesAgreements ? 0 : count($command->preview($card->command->input)->open());
        } catch (Rejection|ModelNotFoundException) {
            return $outcome; // dohody se od vzniku karty změnily, řekne to karta
        }

        return $questions < self::MANY_QUESTIONS ? $outcome : $outcome->saying($outcome->text.' '.sprintf(self::OFFER_ONE_BY_ONE, $questions));
    }

    /**
     * Karta `$card` ({@see self::defer()}); čekající kartu o téže věci nahradí.
     *
     * @param  Closure(): (Deferral|ToolOutcome)  $card
     */
    public function raise(ToolCall $call, ToolRun $run, Closure $card): ToolOutcome
    {
        $offered = null;
        $outcome = $this->cards->raise($call, $run, function () use ($card, &$offered): Deferral|ToolOutcome {
            return $offered = $card();
        }, ProposeRuleTool::NOT_RAISED, $this->replacedBy(...), cardInResult: true);

        return $offered instanceof Deferral ? CompanyContext::run($run->turn->companyId, fn (): ToolOutcome => self::withQuestions($outcome, $offered)) : $outcome;
    }

    /**
     * Čekající karty s víc dohodami na subjektu karty `$card`, které mluví o některé z jejích dohod: nová je nahradí.
     *
     * @return Collection<int, Proposal>
     */
    private function replacedBy(Deferral $card): Collection
    {
        /** @var list<array<string, mixed>> $parts */
        $parts = $card->command->name === AgreeRulesCommand::NAME ? $card->command->input['parts'] : [$card->command->input];

        return CommandCards::pending($card->subject, AgreeRulesCommand::NAME, [])
            ->filter(fn (Proposal $waiting): bool => array_any(self::waitingParts($waiting), fn (array $old): bool => array_any($parts, fn (array $new): bool => $this->sameMatter($new, $old))))->values();
    }

    /**
     * Proč se jediná dohoda `$single` nenavrhne: už o ní čeká karta s víc dohodami a její ostatní části by se ztratily.
     */
    public function waiting(SentenceAgreement $single, SubjectRef $subject): ?ToolOutcome
    {
        $waiting = $this->replacedBy(new Deferral($subject, '', new CommandCall(ProposeRuleTool::NAME, $single->input)))->last();

        return $waiting === null ? null
            : new ToolOutcome(sprintf(self::WAITS_COMBINED, implode(' ', array_map(fn (array $part): string => is_string($part['sentence'] ?? null) ? "„{$part['sentence']}“" : '', self::waitingParts($waiting)))))->waitingCard($waiting->id);
    }

    /** @return list<array<string, mixed>> */
    private static function waitingParts(Proposal $waiting): array
    {
        /** @var list<array<string, mixed>> */
        return array_values((array) data_get($waiting->payload, 'command.input.parts', []));
    }

    /**
     * Stejný druh na stejném rozsahu, z nichž jedna druhou nahrazuje nebo jí odporuje. Volné věty jen doslova stejné. Uložená
     * část, kterou dnešní druh nepřečte, o téže věci nemluví.
     *
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     */
    private function sameMatter(array $new, array $old): bool
    {
        $scope = fn (array $part): string => strtolower(json_encode([$part['kind'], $part['scope_type'], $part['scope_id'] ?? null], JSON_THROW_ON_ERROR));
        if ($scope($new) !== $scope($old)) {
            return false;
        }
        try {
            $kind = $this->kinds->get(is_string($new['kind']) ? $new['kind'] : '');
            [$now, $before] = [$kind->params((array) ($new['params'] ?? [])), $kind->params((array) ($old['params'] ?? []))];
        } catch (Rejection) {
            return false;
        }

        return $kind->stacks()
            ? $new['sentence'] === $old['sentence']
            : AgreementRelation::between($kind, $now, $before) !== null || AgreementRelation::between($kind, $before, $now) !== null;
    }
}
