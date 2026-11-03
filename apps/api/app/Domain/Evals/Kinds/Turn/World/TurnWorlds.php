<?php

namespace App\Domain\Evals\Kinds\Turn\World;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Evals\Running\Isolation\EvalDatabase;
use App\Domain\Rooms\Inbox;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Zakládá svět běhu ({@see TurnWorld}): pro každý běh novou firmu stejnou akcí jako registrace.
 * Firmy eval běhů v databázi zůstávají (nemažou se); eval běží jen nad vlastní databází
 * ({@see EvalDatabase}).
 */
final readonly class TurnWorlds
{
    public function __construct(
        private Actions $actions,
        private Inbox $inbox,
    ) {}

    public function create(string $companyName): TurnWorld
    {
        $id = (string) Str::uuid7();
        $result = $this->actions->run(Actor::system($id), new CreateCompany('eval-'.Str::lower(Str::random(10)), $companyName));

        if (! $result->ok()) {
            throw new RuntimeException("Firmu běhu nešlo založit: {$result->reason}");
        }

        return new TurnWorld($id, $this->inbox, 'eval-'.$id);
    }
}
