<?php

namespace App\Domain\Proposals\Types\Approval\Agreements;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AgreeRules\AgreementsAnswer;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\AgreementsChanged;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Domain\Rules\Preview\PreviewedAgreement;
use App\Domain\Rules\Preview\PreviewedCrossing;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Souhlas s dohodami u schválení ({@see ApprovalType}), jejichž příkaz umí {@see ProposesAgreements}, ať je na kartě jedna,
 * nebo víc (#2470, #2538). Karta se počítá pokaždé znovu podle dnešních dohod a souhlas nese otisk toho, co řemeslník viděl.
 *
 * @phpstan-type View array{text: string, parts: list<array{says: string, details: list<string>, holds: bool}>, notes: list<string>, crossings: list<array{between: array{string, string}, question: string, decision: 'act'|'ask'|null}>, basis: string}
 */
final readonly class AgreementChoice
{
    public function __construct(private AgreementsChanged $changed, private CrossingQuestion $question) {}

    /**
     * Prostý souhlas, nebo u karty s jedinou otázkou souhlas s každou odpovědí na ni: na ty stačí ťuknout. „Ptej se dál“ je
     * první, hlavní tlačítko si aplikace vybere podle hodnoty. Karta s víc otázkami souhlas nenabídne, skládá se
     * z odpovědí v náhledu ({@see self::view()}).
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public function options(?array $stored): ?AnswerOptions
    {
        $preview = $this->preview($stored);
        if ($preview === null || $stored === null) {
            return null;
        }
        $decline = ['decision' => ApprovalType::DECLINE];
        $open = $preview->open();
        if ($open === []) {
            return new AnswerOptions([['decision' => ApprovalType::APPROVE, ProposesAgreements::BASIS => $preview->basis()], $decline]);
        }
        $approvals = [];
        foreach (count($open) === 1 ? [false, true] : [] as $acts) {
            $decided = $this->preview($stored, null, [new CrossingDecision($open[0]->between, $acts)]);
            if ($decided?->open() === []) {
                $approvals[] = ['decision' => ApprovalType::APPROVE, ProposesAgreements::CROSSINGS => [self::decision($open[0]->between, $acts)], ProposesAgreements::BASIS => $decided->basis()];
            }
        }

        return new AnswerOptions(
            [...(count($approvals) === 2 ? $approvals : []), $decline],
            because: implode(' ', array_map(fn (PreviewedCrossing $crossing): string => $this->question->of($crossing, $preview), $open)),
        );
    }

    /**
     * Pole odpovědi. Souhlas platí, jen když karta teď říká totéž, co řemeslník viděl, a rozhodl o každém střetu; jinak
     * je neúplný a karta počká. Souhlas větou otisk nenese: tam platí celá karta, dokud se její uložený text nezměnil.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array{array<string, mixed>, Rejection|null}
     *
     * @throws Rejection `invalid_answer`
     */
    public function answer(array $answer, bool $approved, Proposal $proposal, ?array $stored): array
    {
        $fields = AgreementsAnswer::fields($answer);
        if (! $approved || $stored === null || ! $stored[0] instanceof ProposesAgreements) {
            return $fields === [] ? [[], null] : throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
        }
        $given = AgreementsAnswer::of($answer);
        $preview = $this->preview($stored, $given->chosen, $given->decisions);
        $seen = $given->basis === null ? $stored[0]->text($stored[1]->input) === ($proposal->payload['text'] ?? null) : $given->basis === $preview?->basis();
        if ($preview === null || ! $seen || ! $preview->isDecided()) {
            return [$fields, $this->changed->rejection('neuložila', 'neuložil')];
        }

        // Podepsaná odpověď se uloží, jak přišla, jinak by podpis neseděl.
        return [$proposal->requires_signature ? $fields : [...$fields, ProposesAgreements::BASIS => $preview->basis()], null];
    }

    /**
     * Karta dohod pro aplikaci po dosavadním výběru a odpovědích; `null` u karty, která dohody nenese nebo je dnes složit nejde.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     * @return View|null
     */
    public function view(?array $stored, ?array $chosen = null, array $decisions = []): ?array
    {
        $preview = $this->preview($stored, $chosen, $decisions);

        return $preview === null || $stored === null || ! $stored[0] instanceof ProposesAgreements ? null : [
            'text' => (string) $stored[0]->text($stored[1]->input),
            'parts' => array_map(fn (PreviewedAgreement $agreement): array => ['says' => $agreement->says, 'details' => AgreeRulesCommand::details($agreement), 'holds' => $agreement->holds], $preview->agreements),
            'notes' => $preview->notes,
            'crossings' => array_map(fn (PreviewedCrossing $crossing): array => [
                'between' => $crossing->between,
                'question' => $this->question->of($crossing, $preview),
                'decision' => $crossing->acts === null ? null : self::decision($crossing->between, $crossing->acts)[ProposesAgreements::DECISION],
            ], $preview->crossings),
            'basis' => $preview->basis(),
        ];
    }

    /**
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     */
    private function preview(?array $stored, ?array $chosen = null, array $decisions = []): ?AgreementPreview
    {
        try {
            return $stored !== null && $stored[0] instanceof ProposesAgreements ? $stored[0]->preview($stored[1]->input, $chosen, $decisions) : null;
        } catch (Rejection|ModelNotFoundException) {
            return null; // dohoda, kterou měla nahradit, nebo člověk, pro kterého platí, už není
        }
    }

    /**
     * @param  array{string, string}  $between
     * @return array{between: array{string, string}, decision: 'act'|'ask'}
     */
    private static function decision(array $between, bool $acts): array
    {
        return [ProposesAgreements::BETWEEN => $between, ProposesAgreements::DECISION => $acts ? ProposesAgreements::ACT : ProposesAgreements::ASK];
    }
}
