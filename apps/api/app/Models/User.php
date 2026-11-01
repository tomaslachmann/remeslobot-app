<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Uživatel, který se přihlašuje (CONTEXT: Uživatel). Hesla nemá: přihlášení je kódem z SMS,
 * nebo přes Apple a Google.
 *
 * @property string $id
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $name
 */
final class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids;

    protected $fillable = ['phone', 'email', 'name'];

    /** Přihlášení „zapamatuj si mě“ nepoužíváme, sloupec neexistuje. */
    protected $rememberTokenName = '';
}
