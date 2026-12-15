<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * Pozdrav lepený kódem podle obsahu zprávy, ne podle původu (#2033): před šablonu ho převzetí (`ClaimMessage`) přidá,
 * před text od modelu nikdy, ten pozdraví sám. Přes skutečného dispečera; představení (oznámení AI) je beze změny.
 *
 * | Zpráva | Pozdrav lepený kódem |
 * |---|---|
 * | šablona Báry (připomínka) | ano, jako dosud |
 * | šablona z karty Hlídače (`template` na kartě) | ano, jako dosud |
 * | `write_customer` (text modelu) | ne |
 * | schválený text karty Hlídače (text modelu) | ne |
 * | `reply_customer` | ne, beze změny |
 * | představení při prvním kontaktu | beze změny: oznámení AI a text modelu, nic dalšího |
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

const GREETED_MODEL_TEXT = 'Dobrý den, pane Nováku, jen připomínám fotky koupelny. Pošlete je prosím sem.';

const REMINDER_TEXT = 'Připomínám nabídku na podlahu.';

/**
 * Zákazník SMS, kterému už došla odpověď Báry s představením; vrátí firmu a zákazníka.
 *
 * @return array{Company, array{room: string, input: string, person: string}}
 */
function greetingIntroduced(): array
{
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');
    Outbound::queued($company, Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    return [$company, $customer];
}

/** Karta s textem `$reply`, kterou řemeslník schválil. @param array<string, mixed> $reply */
function greetingCard(Company $company, string $room, array $reply): ApprovedReply
{
    $proposal = Proposals::approval($company, $room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'assistant', 'reply' => $reply, 'reply_to_input_id' => null]]);

    return new ApprovedReply($proposal, $reply, Proposals::tradesman($company));
}

it('druhá zpráva v kanálu: pozdrav lepí kód jen před šablonu', function (Closure $content, InitiatedBy $origin, bool $replies, string $body) {
    [$company, $customer] = greetingIntroduced();
    $result = app(CustomerOutbox::class)->send(Actor::assistant($company->id), $customer['room'], $content($company, $customer['room']), $origin, 'test:'.Str::uuid7(), $replies ? $customer['input'] : null);
    $message = Outbound::queued($company, $result);

    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($company, $message->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse()->body->toBe($body);
})->with([
    'šablona Báry (připomínka)' => [fn () => Outbound::rendered((new ReminderTemplate)->name()), InitiatedBy::Assistant, false, 'Dobrý den. '.REMINDER_TEXT],
    'šablona z karty Hlídače' => [fn (Company $c, string $room) => greetingCard($c, $room, ['text' => REMINDER_TEXT, 'template' => (new ReminderTemplate)->name()]), InitiatedBy::Assistant, false, 'Dobrý den. '.REMINDER_TEXT],
    'write_customer (text modelu)' => [fn () => (new CheckedReply(GREETED_MODEL_TEXT, topic: 'messages'))->initiated(), InitiatedBy::Assistant, false, GREETED_MODEL_TEXT],
    'schválený text karty Hlídače' => [fn (Company $c, string $room) => greetingCard($c, $room, ['text' => GREETED_MODEL_TEXT]), InitiatedBy::Assistant, false, GREETED_MODEL_TEXT],
    'reply_customer' => [fn () => new CheckedReply(GREETED_MODEL_TEXT), InitiatedBy::Reply, true, GREETED_MODEL_TEXT],
]);

it('představení při prvním kontaktu beze změny: vlastní text modelu dostane jen oznámení AI', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');
    $text = 'Jen připomínám fotky koupelny. Pošlete je prosím sem.';
    $message = Outbound::queued($company, app(CustomerOutbox::class)->send(Actor::assistant($company->id), $customer['room'], (new CheckedReply($text, topic: 'messages'))->initiated(), InitiatedBy::Assistant, 'test:'.Str::uuid7()));

    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($company, $message->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeTrue()
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. '.$text);
});
