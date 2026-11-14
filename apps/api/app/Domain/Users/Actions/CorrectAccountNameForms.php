<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\People\Names\NameForms;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Oprava pádů jména účtu v Nastavení (#1060, zakladatel 14. 11. 2026: „Navrhne model, opraví
 * v Nastavení“). Řemeslník píše všech šest hodnot, kontrola úplnosti je {@see NameForms::fromModel()}
 * (neprázdné, v mezích, bez řídicích znaků). Přepíše i návrh modelu a model ho už nepřepíše
 * ({@see RecordAccountNameForms}). Účet bez jména tvary mít nemůže.
 */
final readonly class CorrectAccountNameForms implements UserAction
{
    /** @param  array<array-key, mixed>  $forms  {@see NameForms::toArray()} */
    public function __construct(public array $forms) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $forms = NameForms::fromModel($this->forms) ?? throw new Rejection('invalid_name_forms', 'Tvary jména musí být všechny vyplněné, krátké a bez řídicích znaků.');
        $userId = $context->actor->id ?? throw new LogicException('Oprava tvarů jména potřebuje ID uživatele.');
        $updated = DB::table('users')->where('id', $userId)->whereNotNull('name')
            ->update([...RecordAccountNameForms::columns($forms), 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new Rejection('name_required', 'Účet nemá jméno, tvary jména mít nemůže.');
        }

        return ['user_id' => $userId];
    }
}
