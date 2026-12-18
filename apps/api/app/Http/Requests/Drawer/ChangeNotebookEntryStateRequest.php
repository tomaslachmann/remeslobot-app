<?php

namespace App\Http\Requests\Drawer;

use App\Domain\Notebook\NotebookEntry;
use Illuminate\Foundation\Http\FormRequest;

/** Ťuknutí na věc v Zápisníku (#1584): cílový stav `done` (odškrtnout), nebo `open` (vrátit); zrušit jde jen větou. */
final class ChangeNotebookEntryStateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'state' => ['required', 'string', 'in:'.NotebookEntry::OPEN.','.NotebookEntry::DONE],
        ];
    }

    public function state(): string
    {
        return $this->string('state')->value();
    }
}
