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
 * ({@see EvalDatabase}). Pojistku ověří i tady, nejen příkaz `evals:run`: seed světa zapisuje mimo
 * běžné cesty aplikace (třeba ověřenou identitu řemeslníka bez přihlášení), takže nad jinou
 * databází svět nevznikne, ať ho založí kdokoli.
 *
 * TODO(#746): firma světa nemá výchozí dohody nové firmy (`DefaultAgreements`, #1791), které
 * registrace dává, takže evaly podržení posuzují jiné chování než produkce. Bez výchozí dohody o zprávách (#2023) teď
 * Hlídač ve světě vlastní text zákazníkovi (`write_customer`) nezahájí, nástroj ho odmítne. Srovnat, až evaly poběží.
 */
final readonly class TurnWorlds
{
    public function __construct(
        private Actions $actions,
        private Inbox $inbox,
        private EvalDatabase $database,
    ) {}

    public function create(string $companyName): TurnWorld
    {
        $refusal = $this->database->refusal();
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
        $id = (string) Str::uuid7();
        $result = $this->actions->run(Actor::system($id), new CreateCompany('eval-'.Str::lower(Str::random(10)), $companyName));

        if (! $result->ok()) {
            throw new RuntimeException("Firmu běhu nešlo založit: {$result->reason}");
        }

        return new TurnWorld($id, $this->inbox, 'eval-'.$id);
    }
}
