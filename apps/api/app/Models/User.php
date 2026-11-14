<?php

namespace App\Models;

use App\Domain\Users\Gender\AccountGender;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Uživatel, který se přihlašuje (CONTEXT: Uživatel). Hesla nemá: přihlášení je kódem z SMS,
 * nebo přes Apple a Google.
 *
 * @property string $id
 * @property string|null $name
 * @property AccountGender|null $gender rod účtu; `null`, dokud ho účet nemá (#992)
 * @property string|null $short_name krátké jméno, iniciála a pády jména: data od modelu nebo z Nastavení, všechno `null` spolu (#1060)
 * @property string|null $initial
 * @property array{genitive: string, dative: string, accusative: string, instrumental: string}|null $name_forms
 */
final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids;

    protected $fillable = ['name'];

    protected function casts(): array
    {
        return ['gender' => AccountGender::class, 'name_forms' => 'array'];
    }

    /** Přihlášení „zapamatuj si mě“ nepoužíváme, sloupec neexistuje. */
    protected $rememberTokenName = '';
}
