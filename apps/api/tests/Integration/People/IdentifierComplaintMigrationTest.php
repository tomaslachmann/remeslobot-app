<?php

use App\Domain\People\Actions\AddPersonIdentifier;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\People;

/*
 * Migrace stížnosti z identifikátoru na adresu ve firmě (#244): stížnosti přežijí nasazení i vrácení, každá jen
 * ve své firmě a u své adresy.
 */

uses(CleanDatabase::class);

const COMPLAINTS_MIGRATION = '2027_02_14_162500_create_identifier_complaints';

it('stížnost přejde ze sloupce identifikátoru do záznamu adresy a při vrácení zpátky, jiné firmy ani adresy se netýká', function () {
    [$a, $b] = Companies::two();
    foreach ([$a, $b] as $company) {
        $person = People::create($company, 'Jana Horáková', '+420777000111');
        expect(People::run($company, new AddPersonIdentifier($person, 'email', 'jana@example.cz'))->ok())->toBeTrue();
    }
    $owner = DB::connection(Connections::OWNER);
    $complained = fn (): array => $owner->table('person_identifiers')->whereNotNull('complained_at')->get(['company_id', 'type', 'value_normalized', 'complained_at'])->map(fn (object $row) => (array) $row)->all();

    OwnerMigration::rollbackFrom(COMPLAINTS_MIGRATION);
    $owner->table('person_identifiers')->where('company_id', $a->id)->where('type', 'email')->update(['complained_at' => '2026-12-01 10:00:00+00']);
    $before = $complained();
    OwnerMigration::restore();
    $moved = $owner->table('identifier_complaints')->get(['company_id', 'type', 'value_normalized', 'complained_at'])->map(fn (object $row) => (array) $row)->all();
    $columnLeft = Schema::connection(Connections::OWNER)->hasColumn('person_identifiers', 'complained_at');
    OwnerMigration::rollbackFrom(COMPLAINTS_MIGRATION);
    $after = $complained();
    OwnerMigration::restore();

    expect($before)->toHaveCount(1)
        ->and($moved)->toBe($before)
        ->and($columnLeft)->toBeFalse()
        ->and($after)->toBe($before);
});
