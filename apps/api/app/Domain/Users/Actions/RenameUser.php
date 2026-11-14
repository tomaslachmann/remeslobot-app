<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Company\OwnMemberships;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Změna jména uživatele; zatím ji volá jen místní ukázka (#570). Tvary jména (#1060) se navrhnou znovu. */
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
        // Pády patří k jinému jménu: vynulují se (jen všechny spolu, CHECK) a model je navrhne znovu (#1060).
        // Znovu se ptá jen účet, který tvary měl; kdo je nikdy nedostal, dostane je při vstupu do firmy.
        $hadForms = DB::table('users')->where('id', $userId)->whereNotNull('short_name')->exists();
        DB::table('users')->where('id', $userId)->update(['name' => $this->name, 'short_name' => null, 'initial' => null, 'name_forms' => null, 'updated_at' => now()]);
        foreach ($hadForms ? OwnMemberships::active() : [] as $membership) {
            dispatch(new FillAccountNameForms($membership['company_id'], $userId));
        }

        return ['user_id' => $userId];
    }
}
