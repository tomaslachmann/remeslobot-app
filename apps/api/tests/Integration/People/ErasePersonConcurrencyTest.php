<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Souběh výmazu člověka (#296, díl A), skutečné transakce.
 *
 * | Souběh | Výsledek |
 * |---|---|
 * | dva výmazy téhož člověka | jeden vymaže, druhý bez chyby skončí `erased: false` |
 * | zápis k člověku během výmazu | počká a skončí `person_erased`, nic nevrátí |
 * | vložení s cizím klíčem na člověka drží jeho řádek | výmaz počká |
 */

uses(CleanDatabase::class);

/** Akce `$argv[2]` nad člověkem `$argv[3]` za řemeslníka. */
const ERASURE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'person_erasure_test'");
    $id = $argv[3];
    $action = match ($argv[2]) {
        'erase' => new App\Domain\People\Actions\ErasePerson($id),
        'refusal' => new App\Domain\People\Actions\SetContactRefusal($id, true),
        'remember' => new App\Domain\Memories\Actions\RememberMemory('person', $id, 'fact', 'Má rád kávu.', 'said'),
        'job' => new App\Domain\Jobs\Actions\CreateJob($id, 'Koupelna'),
    };
    $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'), $action);
    echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null, 'erased' => $result->data['erased'] ?? null]);
    PHP;

/**
 * Spustí akce, dokud `$hold` drží řádek člověka z jiné transakce, ověří, že na něj čekají, a po commitu vrátí jejich výsledky.
 *
 * @param  list<string>  $actions
 * @return list<array{outcome: string, code: string|null, erased: bool|null}>
 */
function erasureRace(string $companyId, string $personId, array $actions, Closure $hold): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $hold($owner);
        foreach ($actions as $action) {
            $processes[] = AppProcess::start(ERASURE_SCRIPT, [$companyId, $action, $personId]);
        }
        AppProcess::waitUntilBlocked('person_erasure_test', count($actions), $processes);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }

    return array_map(function ($process): array {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return json_decode($process->getOutput(), true);
    }, $processes);
}

it('dva souběžné výmazy téhož člověka skončí bez chyby, vymaže jen jeden', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    $results = erasureRace($company->id, $id, ['erase', 'erase'], fn ($owner) => $owner->select('select id from persons where id = ? for update', [$id]));

    expect(array_column($results, 'outcome'))->toBe(['ok', 'ok'])
        ->and(array_column($results, 'erased'))->toEqualCanonicalizing([true, false])
        ->and(DB::connection(Connections::OWNER)->table('domain_events')->where('type', 'person.erased')->count())->toBe(1);
});

it('zápis k člověku souběžný s výmazem počká a odmítne se, k vymazanému nic nepřibude', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    // Rozběhnutý výmaz: drží zámek jako `ErasePerson` a jeho zápis ještě nikdo nevidí.
    $results = erasureRace($company->id, $id, ['refusal', 'remember', 'job'], function ($owner) use ($id): void {
        $owner->select('select id from persons where id = ? for update', [$id]);
        $owner->table('person_identifiers')->where('person_id', $id)->delete();
        $owner->table('persons')->where('id', $id)->update(['display_name' => null, 'erased_at' => now()]);
    });

    $owner = DB::connection(Connections::OWNER);
    expect(array_column($results, 'code'))->toBe(['person_erased', 'person_erased', 'person_erased'])
        ->and($owner->table('memories')->count())->toBe(0)
        ->and($owner->table('jobs')->count())->toBe(0)
        ->and($owner->table('persons')->where('id', $id)->value('contact_refused'))->toBeFalse();
});

it('výmaz počká i na vložení, které na člověka odkazuje jen cizím klíčem', function () {
    [$company] = Companies::two();
    $id = People::create($company, 'Jana Horáková', '+420777000111');

    // Zámek, který bere vložení řádku s cizím klíčem na člověka; se zámkem pro úpravu nekoliduje.
    $results = erasureRace($company->id, $id, ['erase'], fn ($owner) => $owner->select('select id from persons where id = ? for key share', [$id]));

    expect($results)->toBe([['outcome' => 'ok', 'code' => null, 'erased' => true]]);
});
