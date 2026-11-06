<?php

use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Subscriptions;

/*
 * Vyvážený los drží i v souběhu (#317): tři registrace ve třech procesech čtou počty pod zámkem
 * tarifu za sebou, takže každá dostane jiný, v tu chvíli nejméně obsazený bod. Procesy mají stejné
 * pevné semínko náhody: bez zámku (nebo se zámkem až po čtení počtů) by všechny viděly tytéž
 * počty, losovaly stejně a vzaly tentýž bod.
 */

uses(CleanDatabase::class);

it('tři souběžné registrace dostanou tři různé cenové body', function () {
    $companies = array_map(fn (int $i) => Companies::create("Firma {$i}"), range(1, 3));
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('subscription_price_points', AssistantPlan::NAME);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'price_point_draw_test'");
            app()->instance(Random\Randomizer::class, new Random\Randomizer(new Random\Engine\Mt19937(7)));
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                App\Domain\Subscriptions\Actions\StartSubscription::forNewCompany(),
            );
            echo $result->outcome->value;
            PHP;
        foreach ($companies as $company) {
            $processes[] = AppProcess::start($script, [$company->id]);
        }
        AppProcess::waitUntilBlocked('price_point_draw_test', 3, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
            ->and(trim($process->getOutput()))->toBe('ok');
    }
    $points = array_map(fn ($company) => Subscriptions::of($company)->price_point, $companies);

    expect($points)->toEqualCanonicalizing((new AssistantPlan)->pricePoints());
});
