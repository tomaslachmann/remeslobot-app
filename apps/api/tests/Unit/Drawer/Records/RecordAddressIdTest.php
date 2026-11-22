<?php

use App\Domain\Drawer\Records\RecordAddress;

/*
 * ID záznamu z toho, co poslal model (review #1349 kolo 4 L2): holé UUID i adresa `druh/uuid` dají totéž ID,
 * druh se kontroluje, jen když ho volající chce. Text s jiným tvarem ID nedá.
 */

const RECORD_ID = '019a0000-0000-7000-8000-00000000abcd';

it('holé UUID i adresa dají totéž ID, malými písmeny a bez mezer', function (string $given, ?string $kind) {
    expect(RecordAddress::idOf($given, $kind))->toBe(RECORD_ID);
})->with([
    'holé UUID' => [RECORD_ID, null],
    'holé UUID s mezerami a velkými písmeny' => ['  '.strtoupper(RECORD_ID)." \n", null],
    'holé UUID s druhem: druh nenese, projde' => [strtoupper(RECORD_ID), 'appointments'],
    'adresa bez druhu' => ['people/'.RECORD_ID, null],
    'adresa s velkými písmeny a mezerami' => [' appointments/'.strtoupper(RECORD_ID).' ', 'appointments'],
]);

it('text bez tvaru UUID ani druh/uuid, nebo adresa jiného druhu ID nedá', function (string $given, ?string $kind) {
    expect(RecordAddress::idOf($given, $kind))->toBeNull();
})->with([
    'prázdný řetězec' => ['', null],
    'jen mezery' => ['   ', null],
    'tři části a/b/c' => ['a/b/c', null],
    'tři části s UUID' => ['people/x/'.RECORD_ID, null],
    'text' => ['termín ve čtvrtek', null],
    'druh bez UUID' => ['people/ctvrtek', null],
    'UUID bez druhu za lomítkem' => ['/'.RECORD_ID, null],
    'adresa jiného druhu' => ['people/'.RECORD_ID, 'appointments'],
]);
