<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Drawer\Records\RecordQuery;
use App\Support\Time\LocalDate;
use Illuminate\Foundation\Http\FormRequest;

/** Výpis dnů (přihrádka Dny, mlčení složené za den v deníku): kurzor další stránky (den, před kterým se pokračuje) a počet dnů na stránku. */
final class DrawerDaysRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cursor' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.RecordQuery::MAX_LIMIT],
        ];
    }

    public function cursor(): ?LocalDate
    {
        return $this->filled('cursor') ? LocalDate::fromString($this->string('cursor')->value()) : null;
    }

    public function limit(): int
    {
        return $this->integer('limit', RecordQuery::DEFAULT_LIMIT);
    }
}
