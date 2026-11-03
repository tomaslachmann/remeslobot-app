<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;

/** Zapíše použití tokenu; tím prodlouží jeho platnost (90 dní nečinnosti, #13). */
final readonly class TouchAccessToken implements UserAction
{
    public function __construct(public string $tokenHash) {}

    public function handle(ActionContext $context): array
    {
        $now = now();

        return ['touched' => DB::table('access_tokens')->where('token_hash', $this->tokenHash)->update(['last_used_at' => $now, 'updated_at' => $now]) === 1];
    }
}
