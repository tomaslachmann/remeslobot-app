<?php

namespace App\Domain\Steps\Undo;

use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\StepsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr vrácení kroků deníku podle změny kroku (pod {@see StepsServiceProvider::UNDOS}, #1549). Jádro variantu jen
 * najde podle uložené změny (`result.change`) kroku „udělal“; krok bez registrované změny vrátit nejde. Zpráva
 * zákazníkovi se z deníku vrací dál svou cestou (`message.undo_until`, `POST …/messages/{message}/undo`), tady není.
 *
 * @extends NamedRegistry<StepUndo>
 */
final class StepUndos extends NamedRegistry
{
    /** Kód odmítnutí: krok teď vrátit nejde (věta je od varianty, nebo {@see NOT_UNDOABLE_TEXT}). */
    public const string NOT_UNDOABLE = 'step_not_undoable';

    /** Krok, jehož změnu vrátit nejde vůbec (třeba oprava údajů nákladu). */
    public const string NOT_UNDOABLE_TEXT = 'Tenhle krok se vrátit nedá.';

    protected function kind(): string
    {
        return 'Vrácení kroku';
    }

    protected function type(): string
    {
        return StepUndo::class;
    }

    /** Vrácení kroku `$step`, nebo `null`, když jeho změnu vrátit nejde. */
    public function of(AssistantStep $step): ?StepUndo
    {
        $change = $step->result['change'] ?? null;

        return $step->kind === StepKind::Did && is_string($change) ? $this->find($change) : null;
    }

    /**
     * Proč kroky `$steps` teď vrátit nejdou (totéž, podle čeho vrácení rozhodne), nebo `null`, když jdou; podle ID
     * kroku. Krok bez registrované změny dostane {@see NOT_UNDOABLE_TEXT}. Varianta čte svá data pro všechny své
     * kroky najednou.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, string|null>
     */
    public function refusals(array $steps): array
    {
        $refusals = [];
        $undos = [];
        $grouped = [];
        foreach ($steps as $step) {
            $undo = $this->of($step);
            if ($undo === null) {
                $refusals[$step->id] = self::NOT_UNDOABLE_TEXT;

                continue;
            }
            $undos[$undo->name()] = $undo;
            $grouped[$undo->name()][] = $step;
        }
        foreach ($grouped as $name => $group) {
            $refusals += $undos[$name]->refusals($group);
        }

        return $refusals;
    }

    /** Proč krok `$step` teď vrátit nejde, nebo `null`, když jde. */
    public function refusal(AssistantStep $step): ?string
    {
        return $this->refusals([$step])[$step->id];
    }

    /**
     * Které z kroků `$steps` teď jdou vrátit, podle ID kroku.
     *
     * @param  list<AssistantStep>  $steps
     * @return array<string, bool>
     */
    public function undoable(array $steps): array
    {
        return array_map(fn (?string $refusal): bool => $refusal === null, $this->refusals($steps));
    }
}
