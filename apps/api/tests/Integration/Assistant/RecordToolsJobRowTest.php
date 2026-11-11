<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\People\Actions\NamePerson;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;

/*
 * Řádek zakázky pro Báru a pro aplikaci (#949, manažer v 1. kole recenze): aplikace dostane celý
 * tvar ke kreslení, Bára jen to, co o zakázce smí říct. Jméno zákazníka je v podtitulu a česká
 * jména Bára skloňuje sama, takže krátké jméno, iniciálu a pády nedostane.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/** Adam Novák ze scény s krátkým jménem, iniciálou a pády od modelu. */
function recordToolsNamedAdam(Appointments $scene, Appointments $adam): void
{
    People::run($scene->company, new NamePerson($adam->customerId, null, ['short_name' => 'Novák', 'initial' => 'A', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem']));
}

/**
 * Řádek zakázky `$job` tak, jak ho dostane aplikace: z téhož registru jako výpis v API.
 *
 * @return array<string, mixed>
 */
function recordToolsAppRow(Appointments $scene, string $job): array
{
    $kinds = app(RecordKinds::class);
    $rows = CompanyContext::run($scene->company->id, fn () => array_map(fn ($row) => $row->toArray(), $kinds->list($kinds->query('jobs'), $scene->tradesman())->items));

    return collect($rows)->firstWhere('address', "jobs/{$job}");
}

it('výpis i hledání dají Báře u zakázky jen adresu zákazníka a větu; jméno a jeho tvary má jen aplikace', function () {
    ['scene' => $scene, 'customers' => [$adam]] = RecordTools::scene();
    recordToolsNamedAdam($scene, $adam);
    $run = RecordTools::run($scene, AssistantMode::Tradesman, $scene->tradesman());

    $listed = collect(RecordTools::body(RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'jobs'])->text)['items'])->firstWhere('address', "jobs/{$adam->jobId}");
    $found = RecordTools::body(RecordTools::call($run, SearchRecordsTool::NAME, ['query' => 'Dejvice', 'kinds' => ['jobs']])->text)['items'][0];
    $app = recordToolsAppRow($scene, $adam->jobId);

    expect($listed['job'])->toBe(['customer' => ['address' => "people/{$adam->customerId}"], 'sentence' => null])
        ->and($listed['subtitle'])->toBe('Adam Novák, Dejvická 5, Praha')
        ->and($found)->toBe($listed)
        // Tvary jména jsou v databázi jako JSON bez pořadí klíčů, proto `toEqual`.
        ->and($app['job']['customer'])->toEqual([
            'address' => "people/{$adam->customerId}",
            'name' => 'Adam Novák',
            'short_name' => 'Novák',
            'initial' => 'A',
            'name_forms' => ['genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'],
        ])
        ->and($app['job']['sentence'])->toBeNull();
});
