<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OfferQuickReplies\OfferQuickRepliesTool;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\QuickReplies;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Rychlé odpovědi pod zprávou Báry (#1816): nabídne je nástroj `offer_quick_replies`, uloží se k závěrečné odpovědi
 * tahu a API je vrací jen u zprávy, po které nepřišla další. Tah zapisuje kroky a záznamy volání vlastním spojením,
 * proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
});

const QUICK_QUESTION = 'Mám se mu omluvit a nabídnout jiný čas, nebo se ozveš sám?';

const QUICK_REPLIES = ['Omluv se a nabídni jiný čas', 'Ozvu se mu sám'];

/** Tah, ve kterém Bára nabídne `$replies` a zeptá se. */
function quickRepliesTurn(Appointments $scene, mixed $replies, string $answer = QUICK_QUESTION): void
{
    TradesmanTurns::ask($scene, 'Zákazník zítra nestihne termín.', [
        Reply::withToolCall(OfferQuickRepliesTool::NAME, ['replies' => $replies]),
        Reply::withText($answer),
    ]);
}

it('Bára nabídne rychlé odpovědi: uloží se k její odpovědi a API je vrátí', function () {
    $scene = Appointments::scene();
    quickRepliesTurn($scene, QUICK_REPLIES);

    $entries = TradesmanTurns::api($scene);
    $answer = end($entries);

    expect($answer)->kind->toBe('text_assistant')->text->toBe(QUICK_QUESTION)
        ->and($answer['quick_replies'])->toBe(QUICK_REPLIES)
        ->and($entries[0])->not->toHaveKey('quick_replies')
        ->and(TradesmanTurns::entries($scene)[1][1]['quick_replies'])->toBe(QUICK_REPLIES);
});

it('otevřená otázka a tah bez nástroje jsou bez možností', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Zákazník chce slevu.', [Reply::withText('Na kolik to vidíš?')]);

    $entries = TradesmanTurns::api($scene);

    expect(end($entries))->not->toHaveKey('quick_replies')
        ->and(array_key_exists('quick_replies', TradesmanTurns::entries($scene)[1][1]))->toBeFalse();
});

it('nabídka zmizí, jakmile po zprávě přijde další: ťuknutí je obyčejná zpráva řemeslníka', function () {
    $scene = Appointments::scene();
    quickRepliesTurn($scene, QUICK_REPLIES);
    TradesmanTurns::ask($scene, QUICK_REPLIES[1], [Reply::withText('Dobře, nechám to na tobě.')]);

    $entries = TradesmanTurns::api($scene);

    // Ťuknutí je text_user jako každý jiný, bez zvláštního druhu nebo pole; první odpověď o nabídku přišla.
    expect($entries[2])->kind->toBe('text_user')->text->toBe(QUICK_REPLIES[1])
        ->and($entries[1])->not->toHaveKey('quick_replies')
        ->and(end($entries))->not->toHaveKey('quick_replies')
        // V záznamu zůstaly, jen je API po další zprávě nevrací.
        ->and(TradesmanTurns::entries($scene)[1][1]['quick_replies'])->toBe(QUICK_REPLIES);
});

it('vstup, který schéma nepustí, se nenabídne a odpověď tím neutrpí', function (mixed $replies) {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Zákazník zítra nestihne termín.', [
        Reply::withToolCall(OfferQuickRepliesTool::NAME, ['replies' => $replies]),
        Reply::withText(QUICK_QUESTION),
    ]);

    $entries = TradesmanTurns::api($scene);

    expect(end($entries))->text->toBe(QUICK_QUESTION)
        ->and(end($entries))->not->toHaveKey('quick_replies');
})->with([
    'jedna' => [['Jen jedna']],
    'pět' => [['a', 'b', 'c', 'd', 'e']],
    'dlouhá' => [['Omluv se a nabídni mu jiný čas ještě tento týden', 'Ozvu se mu sám']],
    'prázdná' => [['Ano', ' ']],
    'stejné' => [['Ano', 'Ano']],
]);

it('tvar rychlých odpovědí hlídá záznam i sdílené pravidlo', function (array $body, bool $valid) {
    $check = fn () => (new TextAssistantKind)->validate(new EntryContent($body));

    $valid ? expect($check)->not->toThrow(Rejection::class) : expect($check)->toThrow(Rejection::class);
})->with([
    'dvě' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', 'Ne']], true],
    'čtyři' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a', 'b', 'c', 'd']], true],
    'jedna' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano']], false],
    'pět' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a', 'b', 'c', 'd', 'e']], false],
    'dlouhá' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', str_repeat('x', QuickReplies::MAX_LENGTH + 1)]], false],
    'nejdelší' => [['text' => 'Otázka?', QuickReplies::FIELD => ['Ano', str_repeat('x', QuickReplies::MAX_LENGTH)]], true],
    'ne seznam' => [['text' => 'Otázka?', QuickReplies::FIELD => 'Ano'], false],
    'objekt' => [['text' => 'Otázka?', QuickReplies::FIELD => ['a' => 'Ano', 'b' => 'Ne']], false],
]);
