<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/**
 * Uloží uživateli zašifrovaný token od Applu, kterým výmaz účtu jeho přihlášení zruší (#1627); novější nahradí starší.
 * Otevřený token do akce nesmí, její vstup zůstává v záznamu.
 */
final readonly class StoreAppleSignInToken implements UserAction
{
    public function __construct(public string $sealed) {}

    public function handle(ActionContext $context): array
    {
        $now = now();
        DB::table('apple_sign_in_tokens')->upsert(
            [['user_id' => $context->actor->id ?? throw new \LogicException('Akce potřebuje uživatele.'), 'sealed' => $this->sealed, 'created_at' => $now, 'updated_at' => $now]],
            ['user_id'],
            ['sealed', 'updated_at'],
        );

        return [];
    }
}
