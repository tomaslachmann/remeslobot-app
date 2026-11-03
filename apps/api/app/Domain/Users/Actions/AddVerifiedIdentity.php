<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doplní uživateli ověřenou identitu dalšího druhu (telefon po registraci přes Apple či
 * Google). Identitu ověří způsob přihlášení před akcí; druhou téhož druhu akce odmítne.
 */
final readonly class AddVerifiedIdentity implements UserAction
{
    public function __construct(public string $kind, public string $identifier) {}

    /** @throws SignInRejected */
    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->id ?? throw new \LogicException('Akce potřebuje uživatele.');
        if (DB::table('user_identities')->where('user_id', $userId)->where('kind', $this->kind)->whereNotNull('verified_at')->exists()) {
            throw SignInRejected::identityPresent();
        }
        $now = now();
        DB::table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $this->kind,
            'identifier' => $this->identifier, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [];
    }
}
