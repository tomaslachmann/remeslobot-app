<?php

use App\Domain\Ai\Reply;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\RecordingStream;

/*
 * Odpověď, kterou jádro po řádném konci vrátí modelu (#1727), už odtekla proudem: aplikace dostane
 * `text_retracted` a nová odpověď přijde jako další text. Cesta je jedna pro každý důvod vrácení
 * (tady výtka za písmo mimo latinku); řádná odpověď jde proudem beze změny.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
});

it('odpověď vrácená výtkou se v aplikaci stáhne a nová jde proudem za ní', function () {
    TradesmanTurns::ask(Appointments::scene(), 'Kdy mám zítra volno?', [
        Reply::withText('Zítra máš volno odpoledne, ale Dělаš malování?'),
        Reply::withText('Zítra máš volno odpoledne.'),
    ]);

    expect(array_slice(RecordingStream::messages(), 0, 5))->toBe([
        'text_delta:Zítra máš volno odpoledne, ale Dělаš malování?',
        'done:end_turn',
        'text_retracted:',
        'text_delta:Zítra máš volno odpoledne.',
        'done:end_turn',
    ]);
});

it('vyčerpané pokusy: i poslední vrácená odpověď se stáhne, dřív než přijde záloha', function () {
    TradesmanTurns::ask(Appointments::scene(), 'Kdy mám zítra volno?', [
        Reply::withText('Zítra máš volno, Dělаš malování?'),
        Reply::withText('Zítra máš volno, Dělаš malování?'),
        Reply::withText('Zítra máš volno, Dělаš malování?'),
    ]);
    $messages = RecordingStream::messages();
    $lastRetraction = array_key_last(array_filter($messages, fn (string $message) => $message === 'text_retracted:'));
    $lastText = array_key_last(array_filter($messages, fn (string $message) => str_starts_with($message, 'text_delta:')));

    expect(array_count_values($messages)['text_retracted:'])->toBe(3)
        ->and($lastRetraction)->toBeGreaterThan($lastText);
});
