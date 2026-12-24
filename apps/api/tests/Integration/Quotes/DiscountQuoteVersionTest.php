<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Company\Company;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DiscountQuote\DiscountQuoteCommand;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Execution\FailedSteps;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Sleva do nabídky jako nová verze (#1537, story #47 UC-5): řemeslník na kartě předání slevy ťukne na volbu a Bára
 * z odeslané verze zapíše novou verzi se sníženými cenami položek (zakladatel 17. 12. 2026: „Snížit ceny položek
 * (Doporučeno)“) a navrhne mu kartu „Poslat nabídku?“ s podpisem. Nabídka z `Quotes::content()` je 20 m² po 350 Kč,
 * 7 000 Kč (neplátce, převodem, platnost do 5. 12.).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ťuknutí na volbu se slevou | koncept nové verze: tytéž položky se sníženou cenou, žádná záporná položka, částka přesně z volby; karta `send_quote` s podpisem v rozhovoru řemeslníka; slevu zákazník dostane nabídkou z té karty, navazující tah nevznikne (#1819, živé přehrání #2336 K4c a K4d) |
 * | kartu k odeslání řemeslník odmítl | navazující tah nevznikne ani potom |
 * | z provedení vznikla karta, která zákazníkovi zprávu nenese | odpověď předá navazující tah |
 * | rozdíl zaokrouhlení ceny za jednotku | nese ho první položka skupiny, u které vyjde na haléř a cena zůstane mezi 0 a původní cenou (položka za 0 Kč ani levná položka nezdraží); jinak zůstane a volba ukazuje tutéž částku jako verze |
 * | množství s desetinami (2,5 m², 0,5 h) | volba i verze vyjdou stejně, rozdíl nese položka, u které vyjde |
 * | zákazník nabídku mezi kartou a ťuknutím odmítl | verze se slevou vznikne a karta k odeslání taky: sleva je odpověď na odmítnutí |
 * | souhlas s kartou s podpisem | odejde verze se slevou |
 * | bez slevy, vlastní slova | nabídka se nemění, karta k odeslání nevznikne |
 * | odešla nová verze, karta slevy čeká | karta slevy se stáhne |
 * | nad verzí z volby je koncept | koncept se nepřepíše, karta k odeslání nevznikne, odpověď zákazníkovi nejde |
 * | platnost uplynula / nabídka přijatá mezi kartou a ťuknutím | verze nevznikne, karta předání `failed` s důvodem, zákazníkovi nic |
 * | přehrání příkazu po zápisu | druhé `ok`, jedna verze, jedna karta k odeslání |
 * | druhá sleva po odeslané první | další verze ze zlevněných cen; čekající starší karta k odeslání téže nabídky se stáhne |
 * | přijatá zlevněná nabídka | položky jdou do faktury i do další úpravy nabídky se sníženými cenami |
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

it('ťuknutí na volbu se slevou: nová verze se sníženou cenou položky a karta „Poslat nabídku?“ s podpisem', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    $lines = array_map(fn (array $line) => [$line['name'], $line['quantity'], $line['unit'], $line['unit_price'], $line['vat_mode']], Quotes::lines($this->company, $quote));
    $send = discountVersionSendCards($this->company)->sole();
    expect($revision->revision_no)->toBe(2)
        ->and($revision->sent_at)->toBeNull()
        ->and($revision->totals['payable'])->toBe(665000)
        ->and($revision->valid_until)->toBe('2026-12-05')
        ->and($lines)->toBe([['Pokládka vinylu', '20.000', 'square_metre', 33250, 'non_payer']])
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::SENT)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and($send->subject_type)->toBe('conversation')
        ->and($send->subject_id)->toBe($this->tradesman)
        // Karta ví, že vznikla ze slevy: po jejím vyřízení je v rozhovoru na řadě (#2336).
        ->and($send->follows_id)->toBe($card)
        ->and($send->requires_signature)->toBeTrue()
        ->and($send->payload['text'])->toBe('Poslat nabídku na 6 650 Kč (+420 777 123 456) s platností do 5. prosince zákazníkovi SMS?')
        ->and(data_get($send->payload, 'command.input.expected_version'))->toBe(3);
    // Jedna odpověď, jeden odesílatel (#1819): slevu zákazníkovi doručí nabídka z karty, navazující tah by k ní přidal
    // druhou kartu se zprávou „slevu udělá“ (K4c) nebo nové předání téže žádosti (K4d).
    Queue::assertNotPushed(RunFollowUpTurn::class);
    expect(discountVersionProposals($this->company, 'question')->where('status', ProposalStatus::Pending))->toBeEmpty()
        ->and(discountVersionProposals($this->company, 'approval'))->toHaveCount(1);
});

it('kartu k odeslání řemeslník odmítl: slevu zákazníkovi nepředá ani navazující tah', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    discountVersionAnswer($this->company, discountVersionSendCards($this->company)->sole()->id, ['decision' => 'decline']);
    CardAnswers::redeliver($this->company->id, $card, 'proposal.settled');

    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('z provedení vznikla jen karta, která zákazníkovi zprávu nenese: odpověď předá navazující tah', function () {
    [, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    // Karta k odeslání z provedení nevznikla; místo ní jiná karta bez zprávy zákazníkovi.
    $other = Proposals::approval($this->company, $this->room);
    DB::connection('pgsql_owner')->table('proposals')->where('follows_id', $card)->update(['follows_id' => null]);
    DB::connection('pgsql_owner')->table('proposals')->where('id', $other)->update(['follows_id' => $card]);

    CardAnswers::redeliver($this->company->id, $card, 'proposal.settled');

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

it('nová verze vyjde přesně na částku z volby: DPH po sazbách, ceny s daní, hotovost, rozdíl zaokrouhlení', function (QuoteContent $content, string $option, int $payable, array $prices) {
    [$quote, $card] = discountVersionCard($this->company, $this->room, $content);

    discountVersionAnswer($this->company, $card, ['option' => $option]);

    $revision = Quotes::revision($this->company, $quote);
    $lines = Quotes::lines($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe($payable)
        ->and(array_column($lines, 'unit_price'))->toBe($prices)
        ->and(array_column($lines, 'quantity'))->toBe(array_map(fn (QuoteLine $line) => number_format((float) $line->quantity, 3, '.', ''), $content->lines))
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
})->with([
    'plátce, 21 % a 12 %' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']]), 'Po slevě 10 %: 8 631 Kč s DPH', 863100, [31500, 9000]],
    'plátce, ceny s daní' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35000, 'standard', 'standard'], ['Lišty', '10.000', 10000, 'standard', 'reduced']], 'gross'), 'Po slevě 5 %: 7 600 Kč s DPH', 760000, [33250, 9500]],
    'plátce hotově, dvě sazby' => [fn () => discountVersionContent([['Pokládka vinylu', '3.000', 33333, 'standard', 'standard'], ['Lišty', '1.000', 10001, 'standard', 'reduced']], payment: PaymentMethod::Cash), 'Po slevě 5 %: 1 256 Kč s DPH', 125600, [31666, 9501]],
    'hotově se zaokrouhlí na koruny, rozdíl 20 m² nenese' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35050, 'non_payer', null]], payment: PaymentMethod::Cash), 'Po slevě 5 %: 6 660 Kč', 666000, [33298]],
    'tři položky po 333,33 Kč' => [fn () => discountVersionContent(array_fill(0, 3, ['Montáž', '1.000', 33333, 'non_payer', null])), 'Po slevě 5 %: 949,98 Kč', 94998, [31666, 31666, 31666]],
    'rozdíl haléře nese první položka, u které vyjde' => [fn () => discountVersionContent([['Montáž', '3.000', 33333, 'non_payer', null], ['Doprava', '1.000', 10001, 'non_payer', null]]), 'Po slevě 5 %: 1 045 Kč', 104500, [31666, 9502]],
    'položka za 0 Kč rozdíl nenese' => [fn () => discountVersionContent([['Doprava', '1.000', 0, 'non_payer', null], ['Pokládka vinylu', '20.000', 35011, 'non_payer', null]]), 'Po slevě 5 %: 6 652 Kč', 665200, [0, 33260]],
    'levná položka nezdraží' => [fn () => discountVersionContent([['Pokládka vinylu', '20.000', 35011, 'non_payer', null], ['Hmoždinka', '1.000', 100, 'non_payer', null]]), 'Po slevě 5 %: 6 652,95 Kč', 665295, [33260, 95]],
    'množství s desetinami' => [fn () => discountVersionContent([['Pokládka vinylu', '2.500', 35011, 'non_payer', null], ['Práce', '0.500', 45033, 'non_payer', null]]), 'Po slevě 5 %: 1 045,43 Kč', 104543, [33260, 42786]],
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
        ->and(discountVersionReason($this->company, $card))->toBe('Nabídka má rozpracovanou úpravu, sleva se do ní nezapsala.')
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    Queue::assertNotPushed(RunFollowUpTurn::class);
});

it('nabídku se slevou by nešlo poslat: verze nevznikne, karta předání skončí s důvodem a zákazníkovi se nic nepředá', function (Closure $meanwhile, string $reason) {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    $meanwhile($this, $quote);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    expect(Quotes::revision($this->company, $quote)->revision_no)->toBe(1)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(discountVersionReason($this->company, $card))->toBe($reason)
        ->and(discountVersionSendCards($this->company))->toBeEmpty();
    Queue::assertNotPushed(RunFollowUpTurn::class);
})->with([
    'platnost mezitím uplynula' => [fn (object $t) => $t->travelTo(CarbonImmutable::parse('2026-12-06 10:00', 'Europe/Prague')), 'Sleva se do nabídky nezapsala, nabídku by nešlo poslat. Platnost nabídky už uplynula.'],
    'zákazník mezitím nabídku přijal' => [fn (object $t, string $quote) => Quotes::setState($t->company, $quote, Quote::ACCEPTED), 'Schválenou nabídku už nelze upravit. Vícepráce patří do nové nabídky.'],
]);

it('zákazník nabídku mezi kartou a ťuknutím odmítl: verze se slevou i karta k odeslání vzniknou', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    Quotes::setState($this->company, $quote, Quote::DECLINED);

    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    expect($revision->revision_no)->toBe(2)
        ->and($revision->totals['payable'])->toBe(665000)
        ->and(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
});

it('přehrání příkazu po zápisu verze: druhé ok, jedna verze a jedna karta k odeslání', function () {
    [$quote] = discountVersionCard($this->company, $this->room);
    $command = discountVersionCommand($this, $quote, 665000);
    $actor = Actor::tradesman($this->company->id, $this->tradesman);

    $first = app(DiscountQuoteCommand::class)->execute($actor, $command);
    $second = app(DiscountQuoteCommand::class)->execute($actor, $command);

    expect($first->ok())->toBeTrue()
        ->and($second->ok())->toBeTrue()
        ->and($second->data)->toBe($first->data)
        ->and(Quotes::revision($this->company, $quote)->revision_no)->toBe(2)
        ->and(discountVersionSendCards($this->company))->toHaveCount(1);
});

it('druhá sleva po odeslané první: verze ze zlevněných cen, starší čekající karta k odeslání se stáhne', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    $older = discountVersionSendCards($this->company)->sole();
    // Řemeslník verzi odeslal napřímo, karta „Poslat?“ zůstala čekat.
    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Turns::drainEvents();
    Rooms::sms($this->company, '+420777123456', 'A nešlo by to ještě levněji?');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $quote]])]);
    Turns::run($this->company, $this->room);
    $second = discountVersionProposals($this->company, 'question')->firstWhere('status', ProposalStatus::Pending)->id;
    expect(Proposals::load($this->company, $older->id)->status)->toBe(ProposalStatus::Pending);

    discountVersionAnswer($this->company, $second, ['option' => 'Po slevě 10 %: 5 985 Kč']);

    $revision = Quotes::revision($this->company, $quote);
    $cards = discountVersionSendCards($this->company);
    expect($revision->revision_no)->toBe(3)
        ->and($revision->totals['payable'])->toBe(598500)
        ->and(array_column(Quotes::lines($this->company, $quote), 'unit_price'))->toBe([29925])
        ->and(Proposals::load($this->company, $older->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($cards)->toHaveCount(2)
        // Čas testu stojí, karty mají stejný okamžik vzniku: novou pozná podle ID.
        ->and($cards->firstWhere('id', '!==', $older->id)?->status)->toBe(ProposalStatus::Pending);
});

it('přijatá zlevněná nabídka: faktura i další úprava nabídky vezmou snížené ceny', function () {
    [$quote, $card] = discountVersionCard($this->company, $this->room);
    discountVersionAnswer($this->company, $card, ['option' => 'Po slevě 5 %: 6 650 Kč']);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    Quotes::setState($this->company, $quote, Quote::ACCEPTED);

    // Faktura z přijaté nabídky (#1539) i nástroj `draft_quote` oceňují položky přes `DraftLines::priced()`.
    $priced = CompanyContext::run($this->company->id, function () use ($quote) {
        $prices = CompanyPrices::current([]);

        return DraftLines::priced(AcceptedQuoteLines::of(Quotes::load($this->company, $quote)), $prices, $prices->taxableDate, PaymentMethod::Cashless);
    });
    Quotes::setState($this->company, $quote, Quote::SENT);
    $edited = CompanyActions::run($this->company, new EditQuote($quote, 4, $priced->quoteContent('2026-12-05')));

    expect($priced->totals->payable)->toBe(665000)
        ->and(array_map(fn (DraftLine $line) => $line->unitPrice, $priced->lines))->toBe([33250])
        ->and($edited->ok())->toBeTrue()
        ->and(Quotes::revision($this->company, $quote)->totals['payable'])->toBe(665000);
});

it('příkaz slevy odmítne částku, která nesedí s novou verzí', function () {
    [$quote] = discountVersionCard($this->company, $this->room);
    $command = discountVersionCommand($this, $quote, 665001);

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

/** Schválený příkaz slevy 5 % nad odeslanou verzí nabídky `$quote` s částkou `$payable` z volby. */
function discountVersionCommand(object $t, string $quote, int $payable): ApprovedCommand
{
    $revision = Quotes::revision($t->company, $quote);

    return new ApprovedCommand($t->company->id, $t->tradesman, (string) Str::uuid7(), 'hash', new SubjectRef('room', $t->room), ['quote_id' => $quote, 'quote_revision_id' => $revision->id, 'discount_bp' => 500, 'payable' => $payable], [], 'discount-test');
}

/** Proč karta `$card` neprošla, jak to vidí řemeslník. */
function discountVersionReason(Company $company, string $card): ?string
{
    return CompanyContext::run($company->id, fn () => app(FailedSteps::class)->reasons([$card])[$card]['failure_reason'] ?? null);
}
