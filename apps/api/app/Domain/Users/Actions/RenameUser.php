<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Změna jména uživatele; zatím ji volá jen místní ukázka (#570). */
final readonly class RenameUser implements UserAction
{
    /** Stejný strop jako jméno při registraci (`SignInRequest`). */
    public const int MAX_LENGTH = 120;

    public function __construct(public string $name) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (mb_strlen($this->name) > self::MAX_LENGTH) {
            throw new Rejection('name_too_long', 'Jméno může mít nejvýš '.self::MAX_LENGTH.' znaků.');
        }
        $userId = $context->actor->id ?? throw new LogicException('Změna jména potřebuje ID uživatele.');
        DB::table('users')->where('id', $userId)->update(['name' => $this->name, 'updated_at' => now()]);

        return ['user_id' => $userId];
    }
}
