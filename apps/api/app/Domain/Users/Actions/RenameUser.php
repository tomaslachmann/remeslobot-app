<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Změna jména uživatele; zatím ji volá jen místní ukázka (#570). */
final readonly class RenameUser implements UserAction
{
    public function __construct(public string $name) {}

    public function handle(ActionContext $context): array
    {
        $userId = $context->actor->id ?? throw new LogicException('Změna jména potřebuje ID uživatele.');
        DB::table('users')->where('id', $userId)->update(['name' => $this->name, 'updated_at' => now()]);

        return ['user_id' => $userId];
    }
}
