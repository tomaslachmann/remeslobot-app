<?php

use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\LabelsKind;
use Tests\TestCase;

/*
 * Paměť o třikrát zahozeném druhu návrhu (#228) vznikne jen u příkazu s českým popisem druhu (`LabelsKind`):
 * identifikátor příkazu řemeslník v Šuplíku vidět nemá. Nový odložený příkaz proto buď popis dostane, nebo se
 * s důvodem zapíše mezi výjimky; bez rozhodnutí test spadne a paměť o něm netiše nechybí.
 */

uses(TestCase::class);

/** Příkazy bez popisu, s důvodem. */
const UNLABELLED_COMMANDS = [
    'confirm_appointment' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'decline_appointment' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'extend_appointment_hold' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'propose_appointment_time' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'release_appointment' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'release_lost_collision' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'remember_customer_note' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'send_over_initiated_limit' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
    'set_weekend_reminders' => 'běží z otázky (obsah otázky), ne ze schválení: zamítnout ho nejde',
];

test('každý odložený příkaz má český popis druhu, nebo výslovnou výjimku s důvodem', function () {
    $commands = app(DeferredCommands::class)->all();
    $unlabelled = array_values(array_map(fn ($command) => $command->name(), array_filter($commands, fn ($command) => ! $command instanceof LabelsKind)));
    sort($unlabelled);
    $exceptions = array_keys(UNLABELLED_COMMANDS);
    sort($exceptions);

    expect($unlabelled)->toBe($exceptions, 'Příkaz bez `LabelsKind` je buď nový (doplň popis), nebo má zastaralou výjimku.')
        ->and(array_filter(UNLABELLED_COMMANDS, fn (string $reason) => trim($reason) === ''))->toBe([]);
});

test('popis druhu je česká fráze, ne identifikátor ani prázdný text', function () {
    $labels = array_map(fn (LabelsKind $command) => $command->kindLabel(), array_filter(app(DeferredCommands::class)->all(), fn ($command) => $command instanceof LabelsKind));

    expect($labels)->not->toBe([]);
    foreach ($labels as $label) {
        expect(trim($label))->not->toBe('')->and($label)->not->toContain('_');
    }
});
