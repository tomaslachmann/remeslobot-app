<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;

/*
 * Sleva do nabídky jako nová verze (#1537, story #47 UC-5): řemeslník na kartě předání slevy ťukne na volbu a Bára
 * z odeslané verze zapíše novou verzi se slevou jako zápornou položkou za skupinu rekapitulace a navrhne mu kartu
 * „Poslat nabídku?“ s podpisem. Nabídka z `Quotes::content()` je na 7 000 Kč (neplátce, převodem, platnost do 5. 12.).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ťuknutí na volbu se slevou | koncept nové verze: položky beze změny a „Sleva 5 %“, částka přesně z volby; karta `send_quote` s podpisem v rozhovoru řemeslníka; odpověď jde zákazníkovi až po zápisu |
 * | souhlas s kartou s podpisem | odejde verze se slevou |
 * | bez slevy, vlastní slova | nabídka se nemění, karta k odeslání nevznikne |
 * | odešla nová verze, karta slevy čeká | karta slevy se stáhne |
 * | nad verzí z volby je koncept | koncept se nepřepíše, karta k odeslání nevznikne, odpověď zákazníkovi nejde |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Prague'));
    app(EventConsumers::class)->run();
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

afterEach(fn () => Turns::repairInserts());

/** Odeslaná nabídka zákazníka místnosti s obsahem `$content` a karta předání slevy, kterou zákazník chce `$discount`; vrátí [nabídka, karta]. */
function discountVersionCard(Company $company, string $room, ?QuoteContent $content = null, int $discount = 1000): array
{
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $quote = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $person), $content ?? Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    BlindFake::knows($quote, 'nabídka z přípravy testu, tah je jeden; v rozhovoru je id z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => $discount, 'quote_id' => $quote]])]);
    Turns::run($company, $room);

    return [$quote, discountVersionProposals($company, 'question')->sole()->id];
}

/** @return Collection<int, Proposal> návrhy druhu `$type` ve firmě v pořadí vzniku */
function discountVersionProposals(Company $company, string $type): Collection
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', $type)->orderBy('created_at')->get()->toBase());
}

/** Řemeslník ťukne na volbu `$option` (nebo napíše `text`) a exekutor vyřídí odpověď. */
function discountVersionAnswer(Company $company, string $card, array $answer): void
{
    expect(Proposals::answer($company, test()->tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Karty k odeslání nabídky ve firmě. */
function discountVersionSendCards(Company $company): Collection
{
    return discountVersionProposals($company, 'approval')->filter(fn (Proposal $card) => data_get($card->payload, 'command.type') === SendQuoteCommand::NAME)->values();
}

it('ťuknutí na volbu se slevou: nová verze se zápornou položkou slevy a karta „Poslat nabídku?“ s podpisem', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    $lines = array_map(fn (array $line) => [$line['name'], $line['quantity'], $line['unit'], $line['unit_price'], $line['vat_mode']], Quotes::lines($this->company, $quote));
    $send = discountVersionSendCards($this->company)->sole();
    expect($revision->revision_no)->toBe(2)
        ->and($revision->sent_at)->toBeNull()
        ->and($revision->totals['payable'])->toBe(665000)
        ->and($revision->valid_until)->toBe('2026-12-05')
        ->and($lines)->toBe([['Pokládka vinylu', '20.000', 'square_metre', 35000, 'non_payer'], ['Sleva 5 %', '1.000', 'lump_sum', -35000, 'non_payer']])
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::SENT)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($send->subject_type)->toBe('conversation')
        ->and($send->subject_id)->toBe($this->tradesman)
        ->and($send->requires_signature)->toBeTrue()
        ->and($send->payload['text'])->toBe('Poslat nabídku na 6 650 Kč (+420 777 123 456) s platností do 5. prosince zákazníkovi SMS?')
        ->and(data_get($send->payload, 'command.input.expected_version'))->toBe(3);
    Queue::assertPushed(RunFollowUpTurn::class, 1);
});

it('souhlas s kartou s podpisem odešle verzi se slevou', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 10 %: 6 300 Kč']);
    $send = discountVersionSendCards($this->company)->sole();

    Proposals::answer($this->company, $this->tradesman, $send->id, ['decision' => 'approve'], new DeviceSignature($send->payload_hash, Quotes::SIGNED));
    Turns::drainEvents();

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->sent_at)->not->toBeNull()
        ->and($revision->totals['payable'])->toBe(630000)
        ->and(Proposals::load($this->company, $send->id)->outcome)->toBe(SettlementOutcome::Approved);
});

it('nová verze vyjde přesně na částku z volby: DPH po sazbách, ceny s daní, hotovost, sleva po položkách', function (QuoteContent $content, string $option, int $payable, array $discounts) {
    [$quote, $card] = discountVersionCard($this->company, $this->room, $content);

    discountVersionAnswer($this->company, $card, ['option' => $option]);

    $revision = Quotes::revision($this->company, $quote);
    $added = array_slice(Quotes::lines($this->company, $quote), count($content->lines));
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe($payable)
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price'], $line['vat_code']], $added))->toBe($discounts)
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
})->with([
    'plátce, 21 % a 12 %' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']]), 'Po slevě 10 %: 8 631 Kč s DPH', 863100, [['Sleva 10 %', -70000, 'standard'], ['Sleva 10 %', -10000, 'reduced']]],
    'plátce, ceny s daní' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']], 'gross'), 'Po slevě 5 %: 7 600 Kč s DPH', 760000, [['Sleva 5 %', -35000, 'standard'], ['Sleva 5 %', -5000, 'reduced']]],
    'hotově se zaokrouhlí na koruny' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35050, 'non_payer', null]], payment: PaymentMethod::Cash), 'Po slevě 5 %: 6 660 Kč', 666000, [['Sleva 5 %', -35050, null]]],
    'tři položky po 333,33 Kč: sleva se zaokrouhlí u každé' => [fn () => discountVersionContent(array_fill(0, 3, ['Montáž', '1.000', 33333, 'non_payer', null])), 'Po slevě 5 %: 949,98 Kč', 94998, [['Sleva 5 %', -5001, null]]],
]);

it('bez slevy nebo vlastními slovy se nabídka nemění a karta k odeslání nevznikne', function (array $answer, int $relayed) {
    [$quote, $card] = discountVersionCard($this->company, $this->room);

    discountVersionAnswer($this->company, $card, $answer);

    expect(Quotes::revision($this->company, $quote)->revision_no)->toBe(1)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    // Volbu bez slevy Bára předá zákazníkovi hned, vlastní slova zůstávají u řemeslníka.
    Queue::assertPushed(RunFollowUpTurn::class, $relayed);
})->with([
    'bez slevy' => [['option' => 'Bez slevy: 7 000 Kč'], 1],
    'vlastní slova' => [['text' => 'Zavolám mu sám.'], 0],
]);

it('odejde nová verze nabídky: čekající karta slevy ze starší verze se stáhne', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, discountVersionContent([['Pokládka vinylu', '20.000', 50000, 'non_payer', null]])))->ok())->toBeTrue();
    Turns::drainEvents();
    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);

    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Withdrawn);
});

it('nad verzí z volby je koncept: nepřepíše se, karta k odeslání nevznikne a zákazníkovi se nic nepředá', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, discountVersionContent([['Pokládka vinylu', '20.000', 50000, 'non_payer', null]])))->ok())->toBeTrue();

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe(1000000)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('příkaz slevy odmítne částku, která nesedí s novou verzí', function () {
    [$quote] = discountVersionCard($this->company, $this->room);
    $revision = Quotes::revision($this->company, $quote);
    $command = new ApprovedCommand($this->company->id, $this->tradesman, (string) Str::uuid7(), 'hash', new SubjectRef('room', $this->room), ['quote_id' => $quote, 'quote_revision_id' => $revision->id, 'discount_bp' => 500, 'payable' => 665001], [], 'discount-test');

    $result = app(DiscountQuoteCommand::class)->execute(Actor::tradesman($this->company->id, $this->tradesman), $command);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe(DiscountQuoteCommand::MISMATCH)
        ->and(Quotes::revision($this->company, $quote)->revision_no)->toBe(1);
});

/**
 * Obsah nabídky z položek `[název, množství, cena za jednotku v haléřích, režim DPH, kód sazby]` (kus).
 *
 * @param  list<array{string, string, int, string, ?string}>  $lines
 */
function discountVersionContent(array $lines, string $basis = 'net', PaymentMethod $payment = PaymentMethod::Cashless): QuoteContent
{
    return new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::Piece, $line[2], $line[3], $line[4], 'said'), $lines), $basis, '2026-11-05', '2026-12-05', $payment);
}
