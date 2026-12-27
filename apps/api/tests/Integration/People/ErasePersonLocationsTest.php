<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Geocoding\Drivers\GooglePlaces\CachedLocation;
use App\Domain\Location\GeoPoint;
use App\Domain\People\Actions\EraseLateWrites;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Výmaz člověka a paměť poloh z geocodingu (#1569, ADR 0040). Fronta je databázová jako v provozu: job se zapisuje
 * v transakci výmazu a maže až po ní. Řádky se čtou pod vlastníkem schématu, mimo RLS.
 *
 * | Paměť poloh | Po výmazu |
 * |---|---|
 * | firmy, kde výmaz proběhl | celá smazaná, i s místy, která vymazanému nepatřila |
 * | jiné firmy | beze změny |
 * | po odmítnutém výmazu | beze změny |
 * | poloha, kterou uložil tah běžící při výmazu | smaže ji dočištění |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    config(['queue.default' => 'database']);
    [$this->company, $this->other] = Companies::two();
    $this->personId = People::create($this->company, 'Jana Testová', '+420777000111');
    foreach ([$this->company, $this->other] as $company) {
        rememberPlace($company, 'misto-1');
        rememberPlace($company, 'misto-2');
    }
    $this->erase = fn () => CompanyActions::run($this->company, new ErasePerson($this->personId), actor: Actor::system($this->company->id));
});

function rememberPlace(Company $company, string $placeId): void
{
    CompanyContext::actingFor($company->id, fn () => CachedLocation::remember($placeId, new GeoPoint(50.1, 14.4), 28));
}

/** @return list<string> */
function placesOf(Company $company): array
{
    return DB::connection(Connections::OWNER)->table('geocoded_locations')->where('company_id', $company->id)->orderBy('place_id')->pluck('place_id')->all();
}

function runQueue(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--memory' => 4096])->assertSuccessful();
}

it('výmaz kohokoli smaže paměť poloh celé firmy a jiné firmy se nedotkne', function () {
    expect(($this->erase)()->ok())->toBeTrue();
    runQueue();

    expect(placesOf($this->company))->toBe([])->and(placesOf($this->other))->toBe(['misto-1', 'misto-2']);
});

it('odmítnutý výmaz paměť poloh nechá', function () {
    $refusing = new class implements ErasureStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function erase($context, $person, array $personIds): void
        {
            throw new Rejection('erasure_refused', 'Krok výmazu odmítl.');
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([...app(ErasureSteps::class)->all(), $refusing]));

    expect(($this->erase)()->rejectionCode(''))->toBe('erasure_refused');
    runQueue();

    expect(placesOf($this->company))->toBe(['misto-1', 'misto-2']);
});

it('polohu, kterou uložil tah běžící při výmazu, smaže dočištění', function () {
    expect(($this->erase)()->ok())->toBeTrue();
    runQueue();
    rememberPlace($this->company, 'misto-pozdni');

    expect(CompanyActions::run($this->company, new EraseLateWrites($this->personId), actor: Actor::system($this->company->id))->ok())->toBeTrue();
    runQueue();

    expect(placesOf($this->company))->toBe([])->and(placesOf($this->other))->toBe(['misto-1', 'misto-2']);
});
