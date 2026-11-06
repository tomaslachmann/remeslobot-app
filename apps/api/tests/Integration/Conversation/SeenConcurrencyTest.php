<?php

use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

/*
 * Minule (#220) posouvají souběžné požadavky dvou telefonů. Zápis drží zámek Minule do commitu,
 * takže každý vidí, co zapsal předchozí: první zápisy nespadnou na unikátu (500) a pozdější
 * starší `seq` Minule nevrátí dozadu. Souběžní zapisovatelé jsou samostatné procesy aplikace.
 */

const SEEN_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'conversation_seen_test'");
    try {
        $result = App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Conversation\Conversation::class)->markSeen(
            App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
            (int) $argv[3],
        ));
        echo $result->ok() ? $result->data['seen_seq'] : ($result->data['code'] ?? $result->outcome->value);
    } catch (Illuminate\Database\UniqueConstraintViolationException) {
        echo 'collision';
    }
    PHP;

/**
 * Spustí zapisovatele Minule (jedno `seq` na proces), počká, až všichni čekají na zámek, commitne
 * transakci vlastníka a vrátí, co který dostal.
 *
 * @param  list<int>  $seqs
 * @return list<string>
 */
function concurrentSeen(Connection $owner, string $companyId, string $userId, array $seqs): array
{
    $processes = [];
    try {
        foreach ($seqs as $seq) {
            $processes[] = AppProcess::start(SEEN_SCRIPT, [$companyId, $userId, (string) $seq]);
        }
        AppProcess::waitUntilBlocked('conversation_seen_test', count($seqs), $processes);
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

it('souběžná posunutí Minule čekají na zámek: jeden řádek, žádná kolize a Minule nejde dozadu', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    Conversations::assistantTexts($company, $me, 5);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    // Rozepsané první Minule (seq 1) pod zámkem Minule, jako by ho právě psal jiný telefon.
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('conversation_read', "{$company->id}:{$me}")]);
    $owner->table('conversation_reads')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'user_id' => $me, 'seen_seq' => 1, 'seen_at' => now(),
    ]);

    $outputs = concurrentSeen($owner, $company->id, $me, [5, 3]);

    expect($outputs)->toBeIn([['5', '5'], ['3', '5']])
        ->and($owner->table('conversation_reads')->where('company_id', $company->id)->pluck('seen_seq')->all())->toBe([5]);
});

it('souběžná posunutí už existující Minule čekají na zámek: pozdější starší seq ji nevrátí dozadu', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    Conversations::assistantTexts($company, $me, 5);
    $owner = DB::connection(Connections::OWNER);
    // Minule už je zapsané (seq 1); jiný telefon ho právě posouvá a drží zámek Minule.
    $owner->table('conversation_reads')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'user_id' => $me, 'seen_seq' => 1, 'seen_at' => now(),
    ]);
    $owner->beginTransaction();
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('conversation_read', "{$company->id}:{$me}")]);

    $outputs = concurrentSeen($owner, $company->id, $me, [5, 3]);

    expect($outputs)->toBeIn([['5', '5'], ['3', '5']])
        ->and($owner->table('conversation_reads')->where('company_id', $company->id)->pluck('seen_seq')->all())->toBe([5]);
});
