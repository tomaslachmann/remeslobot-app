<?php

use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

/*
 * Pokus o větu o změnách (#461) rezervují souběžné joby téhož rozhovoru. Rezervace drží zámek do
 * commitu, takže každá vidí, co zapsala předchozí: první zápisy nespadnou na unikátu a dvě rezervace
 * nepřekročí denní strop. Souběžní zapisovatelé jsou samostatné procesy aplikace.
 */

const RESERVE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'change_sentence_reserve_test'");
    try {
        $result = App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Actions\Actions::class)->run(
            App\Domain\Actions\Actor::system($argv[1]),
            new App\Domain\Conversation\Actions\ReserveChangeSentence($argv[2], '2026-11-09', 20),
        ));
        echo $result->ok() ? $result->data['attempts'] : ($result->data['code'] ?? $result->outcome->value);
    } catch (Illuminate\Database\UniqueConstraintViolationException) {
        echo 'collision';
    }
    PHP;

/**
 * Spustí dvě rezervace, počká, až obě čekají na zámek, commitne transakci vlastníka a vrátí, co
 * která dostala.
 *
 * @return list<string>
 */
function concurrentReservations(Connection $owner, string $companyId, string $userId): array
{
    $processes = [];
    try {
        foreach ([1, 2] as $_) {
            $processes[] = AppProcess::start(RESERVE_SCRIPT, [$companyId, $userId]);
        }
        AppProcess::waitUntilBlocked('change_sentence_reserve_test', 2, $processes);
    } finally {
        $owner->commit();
    }
    $outputs = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $outputs[] = trim($process->getOutput());
    }
    sort($outputs);

    return $outputs;
}

/** Transakce vlastníka drží zámek věty rozhovoru, jako by ji právě psal jiný job. */
function holdSentenceLock(Connection $owner, string $companyId, string $userId): void
{
    $owner->beginTransaction();
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('conversation_change_sentence', "{$companyId}:{$userId}")]);
}

it('souběžné první rezervace čekají na zámek: jeden řádek, žádná kolize a oba pokusy se počítají', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    holdSentenceLock($owner, $company->id, $me);

    expect(concurrentReservations($owner, $company->id, $me))->toBe(['1', '2'])
        ->and($owner->table('conversation_change_sentences')->where('company_id', $company->id)->pluck('attempts')->all())->toBe([2]);
});

it('souběžné rezervace poslední pokus stropu nerozdají dvakrát', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->table('conversation_change_sentences')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'user_id' => $me, 'attempted_on' => '2026-11-09', 'attempts' => 19,
    ]);
    holdSentenceLock($owner, $company->id, $me);

    expect(concurrentReservations($owner, $company->id, $me))->toBe(['20', 'daily_limit'])
        ->and($owner->table('conversation_change_sentences')->where('company_id', $company->id)->pluck('attempts')->all())->toBe([20]);
});
