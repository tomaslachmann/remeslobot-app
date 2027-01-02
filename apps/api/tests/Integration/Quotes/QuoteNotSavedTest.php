<?php

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Quotes\QuoteNotSaved;
use Illuminate\Support\Facades\Log;

/*
 * Obsah slevy, který neprošel kontrolou jen kvůli chybě v kódu, nedá řemeslníkovi technickou větu (zakladatel
 * 27. 12. 2026: „Nahradit“; review #2484 kolo 4 L3): příkaz slevy, žádost o slevu v otázce a volba slevy v otázce
 * odmítnou větou {@see QuoteNotSaved::SAID} a technický důvod jde do logu. Čtvrté místo, klíče řádků při zápisu verze,
 * hlídá `DiscountQuoteVersionTest`.
 */

const NOT_SAVED_QUOTE = '0190a0a0-0000-7000-8000-000000000001';

/** @return array{string, string} kód a věta odmítnutí */
function quoteNotSavedRejection(Closure $call): array
{
    try {
        $call();
    } catch (Rejection $rejection) {
        return [$rejection->reasonCode, $rejection->getMessage()];
    }

    return ['', ''];
}

beforeEach(fn () => Log::spy());

it('příkaz slevy s částkou, která není celé číslo, nebo se dvěma slevami: jedna věta bez interních pojmů', function (array $input) {
    $command = app(DiscountQuoteCommand::class);

    $rejection = quoteNotSavedRejection(fn () => $command->validate(['quote_id' => NOT_SAVED_QUOTE, 'quote_revision_id' => NOT_SAVED_QUOTE, ...$input], new SubjectRef('quote', NOT_SAVED_QUOTE)));

    expect($rejection)->toBe(['invalid_payload', QuoteNotSaved::SAID]);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'částka jako text' => [['discount_bp' => 1000, 'payable' => '100']],
    'procenta i koruny' => [['discount_bp' => 1000, 'discount_amount' => 100, 'payable' => 100]],
    'bez slevy' => [['payable' => 100]],
]);

it('žádost o slevu v otázce mimo meze: jedna věta bez interních pojmů', function (array $requested) {
    $rejection = quoteNotSavedRejection(fn () => HandoffContent::validateRequest($requested, 'invalid'));

    expect($rejection)->toBe(['invalid', QuoteNotSaved::SAID]);
    Log::shouldHaveReceived('warning')->once();
})->with([
    'nula procent' => [['requested_discount_bp' => 0]],
    'procenta i koruny' => [['requested_discount_bp' => 1000, 'requested_discount_amount' => 100]],
]);

it('volba slevy v otázce se slevou mimo meze: jedna věta bez interních pojmů', function () {
    $payload = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => NOT_SAVED_QUOTE, 'pending_tools' => [], 'customer_notified' => true,
        'discount_options' => [['discount_bp' => 10001, 'payable' => 100, 'currency' => 'CZK', 'tax_note' => '']]];

    $rejection = quoteNotSavedRejection(fn () => (new HandoffContent)->validate($payload, 'invalid'));

    expect($rejection)->toBe(['invalid', QuoteNotSaved::SAID]);
    Log::shouldHaveReceived('warning')->once();
});
