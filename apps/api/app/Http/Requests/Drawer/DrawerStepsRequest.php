<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Steps\StepKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Výpis deníku přihrádky Co udělala Bára: druh kroků, kurzor další stránky (krok, před kterým se pokračuje) a počet kroků na stránku. */
final class DrawerStepsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'step_kind' => ['sometimes', Rule::enum(StepKind::class)],
            'cursor' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.RecordQuery::MAX_LIMIT],
        ];
    }

    public function stepKind(): ?StepKind
    {
        return $this->filled('step_kind') ? StepKind::from($this->string('step_kind')->value()) : null;
    }

    public function cursor(): ?string
    {
        return $this->filled('cursor') ? strtolower($this->string('cursor')->value()) : null;
    }

    public function limit(): int
    {
        return $this->integer('limit', RecordQuery::DEFAULT_LIMIT);
    }
}
