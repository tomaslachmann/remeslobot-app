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
 * Kurzor dočtení (`entries?after_seq`) slibuje pořadí bez mezer a duplicit: `seq` se přiděluje
 * pod zámkem rozhovoru drženým do commitu, takže zápis, který přijde později, vidí všechny
 * dřívější a čtenář nevidí N+1 před N. Souběžní zapisovatelé jsou samostatné procesy aplikace.
 */

const ENTRY_SEQ_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'conversation_seq_test'");
    try {
        $result = App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Conversation\Conversation::class)->append(
            App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
            new App\Domain\Conversation\Actions\AppendEntry((string) Illuminate\Support\Str::uuid7(), $argv[3], 'text_user', ['text' => 'Souběh.']),
        ));
        echo $result->ok() ? $result->data['seq'] : ($result->data['code'] ?? $result->outcome->value);
    } catch (Illuminate\Database\UniqueConstraintViolationException $e) {
        echo str_contains($e->getMessage(), 'conversation_entries_company_id_user_id_seq_unique') ? 'seq_collision' : 'other_collision';
    }
    PHP;

/** Rozepsaný (necommitnutý) záznam s pořadím 1 ve spojení vlastníka, jako by ho právě psal jiný zápis. */
function pendingEntry(Connection $owner, string $companyId, string $userId): void
{
    $owner->table('conversation_entries')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'user_id' => $userId, 'local_date' => '2026-11-09',
        'seq' => 1, 'kind' => 'text_user', 'body' => '{"text":"Rozepsáno."}',
    ]);
}

/**
 * Spustí zapisovatele (ID uživatele v `AppendEntry` podle `$userIds`), počká, až všichni čekají
 * na zámek, commitne transakci vlastníka a vrátí, co který zapisovatel dostal.
 *
 * @param  list<string>  $userIds
 * @return list<string>
 */
function concurrentAppends(Connection $owner, string $companyId, string $userId, array $userIds): array
{
    $processes = [];
    try {
        foreach ($userIds as $entryUserId) {
            $processes[] = AppProcess::start(ENTRY_SEQ_SCRIPT, [$companyId, $userId, $entryUserId]);
        }
        AppProcess::waitUntilBlocked('conversation_seq_test', count($userIds), $processes);
    } finally {
        $owner->commit();
    }
    $outputs = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outputs[] = trim($process->getOutput());
    }
    sort($outputs);

    return $outputs;
}

it('souběžné zápisy čekají na commit rozepsaného záznamu a pořadí nemá mezery ani duplicity', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    // Zámek rozhovoru drží rozepsaný zápis až do commitu; jeden zapisovatel posílá ID velkými písmeny.
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('conversation', "{$company->id}:{$me}")]);
    pendingEntry($owner, $company->id, $me);

    $outputs = concurrentAppends($owner, $company->id, $me, [$me, $me, strtoupper($me)]);

    expect($outputs)->toBe(['2', '3', '4'])
        ->and($owner->table('conversation_entries')->where('company_id', $company->id)->orderBy('seq')->pluck('seq')->all())->toBe([1, 2, 3, 4])
        ->and($owner->table('conversation_entries')->where('company_id', $company->id)->distinct()->pluck('user_id')->all())->toBe([$me]);
});

it('kolize pořadí není obsazené ID: výjimka jde dál, telefon nedostane entry_id_taken', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    // Bez zámku rozhovoru: zapisovatel spočítá pořadí 1 a narazí na unikát pořadí rozepsaného záznamu.
    pendingEntry($owner, $company->id, $me);

    expect(concurrentAppends($owner, $company->id, $me, [$me]))->toBe(['seq_collision'])
        ->and($owner->table('conversation_entries')->where('company_id', $company->id)->count())->toBe(1);
});
