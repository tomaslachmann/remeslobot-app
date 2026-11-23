<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Rules;

/*
 * Migrace tématu (`params.topic`) v `EXCLUDE` vynucených dohod (#260, review #1406 L2): rollback bez souběžných oblastí vrátí omezení
 * bez oblasti; když vedle sebe platí dohody různých oblastí na stejném rozsahu, zastaví se s jasnou chybou a omezení
 * s oblastí nechá.
 */

uses(CleanDatabase::class);

const OVERLAP_TOPIC = '2027_01_05_000001_add_topic_to_rule_versions_enforced_overlap';

function overlapDefinition(): string
{
    return (string) DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'rule_versions_enforced_overlap'");
}

function insertAreaBan(string $area): void
{
    $a = Companies::create('Hájek podlahy '.$area);
    $insert = fn (string $rowArea) => Rules::run($a, new InsertRow('rule_versions', [...Rules::row($a, Rules::identity($a), 'never_initiate', 'Věta.', '[2026-11-01 00:00+00,)'), 'params' => json_encode(['forbids' => true, 'topic' => $rowArea])]));
    $insert('money');
    $insert($area);
}

it('rollback bez souběžných oblastí vrátí omezení bez oblasti a migrace jde znovu nahoru', function () {
    OwnerMigration::down(OVERLAP_TOPIC);
    $definition = overlapDefinition();
    OwnerMigration::up(OVERLAP_TOPIC);

    expect($definition)->not->toContain('rule_version_topic')
        ->and(overlapDefinition())->toContain('rule_version_topic(params)');
});

it('rollback se souběžnými oblastmi na stejném rozsahu se zastaví s jasnou chybou a omezení s oblastí zůstane', function () {
    insertAreaBan('appointments');

    expect(fn () => OwnerMigration::down(OVERLAP_TOPIC))->toThrow(RuntimeException::class, 'Vynucené dohody různých oblastí na stejném rozsahu platí vedle sebe')
        ->and(overlapDefinition())->toContain('rule_version_topic(params)');
});
