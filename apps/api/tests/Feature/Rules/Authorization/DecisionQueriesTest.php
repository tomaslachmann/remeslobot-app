<?php

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Jobs\Job;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Initiator;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Jedno rozhodnutí načte dohody firmy jednou a rozsahy vyřeší jednou (#2537): počet dotazů neroste s počtem možných
 * zakázek ani s počtem druhů dohod, které o úkonu mluví.
 */
it('rozhodnutí o zprávě bez určené zakázky stojí stejně dotazů při jedné i při dvaceti možných zakázkách', function () {
    $company = Companies::create('Hájek podlahy');
    $novak = People::create($company, 'Jan Novák', '+420601000001');
    Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($company, 'autonomy', 'person', $novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'messages']);
    $act = Rules::initiatedMessage('messages', 'money', false, $novak, certainty: Certainty::Within);
    $queries = function () use ($company, $act): array {
        return CompanyContext::run($company->id, function () use ($act): array {
            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });
            $from = $count;
            $decision = app(Authorization::class)->decide($act);

            return [$count - $from, $decision];
        });
    };
    $job = fn (int $number): string => Jobs::create($company, $novak, "Zakázka {$number}");
    $ban = fn (string $jobId) => Rules::agree($company, 'never_initiate', 'job', $jobId, Rules::COMPOSED, ['forbids' => true]);

    $ban($job(1));
    [$one, $withOne] = $queries();
    foreach (range(2, 20) as $number) {
        $jobId = $job($number);
        $ban($jobId);
        Rules::written($company, 'autonomy', 'job', $jobId, ['level' => 'ask', 'topic' => 'messages']);
    }
    [$twenty, $withTwenty] = $queries();

    expect($withOne->execution)->toBe(Execution::Deny)
        ->and($withTwenty->execution)->toBe(Execution::Deny)
        // Každá z dvaceti zakázek se rozhodování účastní: zákaz i „zeptej se“ na ní jsou mezi důvody.
        ->and(count(array_filter($withTwenty->reasons, fn ($reason) => $reason->target->possible)))->toBe(39)
        ->and($twenty)->toBe($one);
    fwrite(STDERR, "\n[dotazy jednoho rozhodnutí] 1 možná zakázka: {$one}, 20 možných zakázek: {$twenty}\n");
});

it('rozhodnutí stojí stejně dotazů na rozsahy při jedné, dvou i pěti deklarovaných zakázkách', function () {
    $company = Companies::create('Hájek podlahy');
    $novak = People::create($company, 'Jan Novák', '+420601000001');
    Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    $jobs = array_map(fn (int $number): string => Jobs::create($company, $novak, "Zakázka {$number}"), range(1, 5));
    $queries = fn (int $declared): int => CompanyContext::run($company->id, function () use ($jobs, $declared): int {
        $act = new Act(Effect::Outward, Initiator::Assistant, 'messages', [], array_map(fn (string $job): Target => new Target(Job::ref($job), Relation::Subject), array_slice($jobs, 0, $declared)));
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $from = $count;
        app(Authorization::class)->decide($act);

        return $count - $from;
    });

    [$one, $two, $five] = [$queries(1), $queries(2), $queries(5)];

    expect([$two, $five])->toBe([$one, $one]);
    fwrite(STDERR, "\n[dotazy jednoho rozhodnutí] deklarované zakázky 1: {$one}, 2: {$two}, 5: {$five}\n");
});
