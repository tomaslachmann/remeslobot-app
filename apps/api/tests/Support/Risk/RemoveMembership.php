<?php

namespace Tests\Support\Risk;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use Illuminate\Support\Facades\DB;

/** Odebere členství uživatele ve firmě z kontextu (odebrání člena v aplikaci zatím není); jen pro testy. */
final readonly class RemoveMembership implements Action, Free
{
    public function __construct(public string $userId) {}

    public function handle(ActionContext $context): array
    {
        return ['removed' => DB::table('memberships')->where('user_id', $this->userId)->delete()];
    }
}
