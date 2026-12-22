<?php

namespace App\Http\Requests\Calendar;

use App\Domain\Company\Company;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/** Okno z bloku volna (`starts_at`, `ends_at` s posunem pásma), které leží v jednom dni firmy: pro jeho detail i akce nad ním. */
final class WindowRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'starts_at' => ['required', 'string', 'date_format:'.DATE_ATOM],
            'ends_at' => ['required', 'string', 'date_format:'.DATE_ATOM],
        ];
    }

    /** @throws ValidationException když okno neskončí po svém začátku nebo přesahuje den */
    public function window(): TimeRange
    {
        $window = IsoTimeRange::fromFields($this->validated());
        if ($window === null || ! Company::current()->dayOf($window->start)->contains($window)) {
            throw ValidationException::withMessages(['ends_at' => 'Okno musí skončit po svém začátku a ležet v jednom dni.']);
        }

        return $window;
    }
}
