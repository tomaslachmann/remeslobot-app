<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Odmítnutá karta „Poslat nabídku?“ (zakladatel 25. 12. 2026 na otázku, jestli má odmítnutí rozepsanou verzi samo
 * zahodit: „Ano, odmítnutí ji zahodí“). Nabídka na 7 000 Kč odešla, řemeslník ji upravil na 8 750 Kč a kartu k odeslání
 * úpravy nechce. Exekutor návrhů je konzument logu, proto se skutečným commitem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | odmítne ťuknutím, větou, nebo po dni potvrdí nabídnuté zrušení | úprava je pryč, platí odeslaná verze, zákazník ji přijme; Bára dostane, co se zahodilo a co zůstává |
 * | nabídka odešla bez zprávy zákazníkovi (přímo, tak jako tady) | Bára netvrdí, že ji zákazník dostal; se zprávou `QuoteMessageTest` |
 * | druhé odmítnutí, exekutor zpracuje odpověď znovu | nic dalšího se nestane |
 * | nabídka ještě nikdy neodešla | koncept zůstane, věta je jen „Nechci to.“ |
 * | zákazník nabídku odmítl, řemeslník ji stáhl, nebo jí prošla platnost | úprava zůstane, nic neblokuje; věta je jen „Nechci to.“ |
 * | po vzniku karty vznikla další úprava | zůstane, karta se na ni neptala |
 * | kartu stáhne Bára (nahrazuje ji novou) | úprava zůstane |
 */

uses(CleanDatabase::class);

const DECLINED_SEND_KEPT = 'Úprava nabídky, která ještě neodešla, je zahozená. Zůstává nabídka na 7 000 Kč (Jan Novák, +420 777 123 456) s platností do 5. prosince.';

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    $this->room = Proposals::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

afterEach(fn () => Outbound::resetClock());

/** Odešle nabídku, upraví ji na 25 m² (8 750 Kč) a založí kartu k odeslání úpravy; vrátí kartu. */
function declinedSendEdited(object $test): string
{
    expect(Quotes::run($test->company, SendQuote::direct($test->quote, 1))->ok())->toBeTrue()
        ->and(Quotes::run($test->company, new EditQuote($test->quote, 2, declinedSendContent('25.000')))->ok())->toBeTrue();

    return declinedSendCard($test);
}

function declinedSendContent(string $quantity): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', $quantity, Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
}

/** Karta „Poslat nabídku?“ nad poslední verzí nabídky. */
function declinedSendCard(object $test): string
{
    $input = CompanyContext::run($test->company->id, function () use ($test): array {
        $quote = Quote::query()->findOrFail($test->quote);

        return ['quote_id' => $quote->id, 'expected_version' => $quote->version, ...app(QuoteSentMessage::class)->input($quote)];
    });
    $card = Proposals::approval($test->company, $test->room, ['type' => SendQuoteCommand::NAME, 'input' => $input], text: null);
    app(EventConsumers::class)->run();

    return $card;
}

function declinedSendTap(object $test, string $card): Result
{
    $result = Proposals::answer($test->company, $test->tradesman, $card, ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    return $result;
}

/** Co o výsledku karty dostane Bára. */
function declinedSendSpoken(Company $company, string $card): ?string
{
    return CompanyContext::run($company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card)));
}

/** Zákazník přes svůj odkaz přijme verzi, kterou naposledy dostal. */
function declinedSendAccept(object $test): Result
{
    return declinedSendCustomer($test, fn (string $revision) => new AcceptQuote($test->quote, $revision));
}

/**
 * Zákazník přes svůj odkaz odpoví na verzi, kterou naposledy dostal.
 *
 * @param  Closure(string): Action  $answer
 */
function declinedSendCustomer(object $test, Closure $answer): Result
{
    $job = Quotes::load($test->company, $test->quote)->job_id;
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($test->company), $job, CompanyContext::run($test->company->id, fn () => JobCustomer::of($job)));

    return CompanyContext::run($test->company->id, fn () => app(Actions::class)->run(
        $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')),
        $answer(SentQuotes::latest($test->quote)->id ?? throw new LogicException('Nabídka neodešla.')),
    ));
}

/** Počet verzí nabídky v databázi. */
function declinedSendRevisions(object $test): int
{
    return CompanyContext::run($test->company->id, fn () => DB::table('quote_revisions')->where('quote_id', $test->quote)->count());
}

it('řemeslník kartu odmítne: úprava je pryč, zákazník přijme verzi, kterou má, a Bára ví, co platí', function (Closure $refuse, SettlementOutcome $outcome, string $words) {
    $card = declinedSendEdited($this);
    $blocked = declinedSendAccept($this);

    $refuse($this, $card);
    app(EventConsumers::class)->run();
    $kept = Quotes::revision($this->company, $this->quote);
    $spoken = declinedSendSpoken($this->company, $card);
    $told = CompanyContext::run($this->company->id, fn () => app(CardOutcomes::class)->of([$card => Proposals::load($this->company, $card)])[$card]['answer'] ?? null);

    expect($blocked->ok())->toBeFalse()
        ->and(Proposals::load($this->company, $card)->outcome)->toBe($outcome)
        ->and(declinedSendRevisions($this))->toBe(1)
        ->and([$kept->revision_no, $kept->totals['payable']])->toBe([1, 700000])
        ->and(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::SENT)
        ->and($spoken)->toBe("{$words} ".DECLINED_SEND_KEPT)
        ->and($told)->toBe($spoken)
        ->and(declinedSendAccept($this)->outcome)->toBe(Outcome::Ok)
        ->and(Quotes::load($this->company, $this->quote)->accepted_revision_id)->toBe($kept->id);
})->with([
    'ťuknutím' => [fn (object $test, string $card) => declinedSendTap($test, $card), SettlementOutcome::Declined, 'Nechci to.'],
    'větou v rozhovoru' => [fn (object $test, string $card) => expect(app(Actions::class)->run(
        Actor::assistantFor($test->company->id, $test->tradesman),
        new AnswerCardBySentence($card, ['decision' => 'decline'], 'Teď ne, pošlu to večer.'),
    )->ok())->toBeTrue(), SettlementOutcome::Declined, 'Nechci to.'],
    'potvrzením nabídnutého zrušení po dni' => [function (object $test, string $card) {
        Outbound::at('2026-11-24 12:00');
        Proposals::followUp();
        expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($test->company->id, $test->tradesman), $card, (string) Str::uuid7())->ok())->toBeTrue();
    }, SettlementOutcome::Withdrawn, 'Zrušeno, už to nechci.'],
]);

it('opakované odmítnutí i opakované zpracování odpovědi nic dalšího nezmění', function () {
    $card = declinedSendEdited($this);
    declinedSendTap($this, $card);
    $version = Quotes::load($this->company, $this->quote)->version;

    $again = declinedSendTap($this, $card);
    InvoiceMessages::reexecute($this->company);

    expect($again->data['code'] ?? null)->toBe('already_decided')
        ->and(Quotes::load($this->company, $this->quote)->version)->toBe($version)
        ->and(CompanyActions::events($this->company, 'quote.edit_discarded'))->toHaveCount(1)
        ->and(declinedSendRevisions($this))->toBe(1)
        ->and(declinedSendSpoken($this->company, $card))->toBe('Nechci to. '.DECLINED_SEND_KEPT);
});

it('koncept nabídky, která ještě nikdy neodešla, po odmítnutí zůstane a jde poslat později', function () {
    $card = declinedSendCard($this);

    declinedSendTap($this, $card);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(declinedSendSpoken($this->company, $card))->toBe('Nechci to.')
        ->and(declinedSendRevisions($this))->toBe(1)
        ->and(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
});

it('odeslanou nabídku zákazník přijmout nemůže: odmítnutí úpravu nechá a Bára netvrdí, že nabídka zůstává', function (Closure $before, string $answeredAt, string $state) {
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $before($this);
    $version = Quotes::load($this->company, $this->quote)->version;
    expect(Quotes::run($this->company, new EditQuote($this->quote, $version, declinedSendContent('25.000')))->ok())->toBeTrue();
    $card = declinedSendCard($this);

    Outbound::at($answeredAt);
    declinedSendTap($this, $card);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(Quotes::load($this->company, $this->quote)->state)->toBe($state)
        ->and(declinedSendRevisions($this))->toBe(2)
        ->and(Quotes::revision($this->company, $this->quote)->totals['payable'])->toBe(875000)
        ->and(declinedSendSpoken($this->company, $card))->toBe('Nechci to.');
})->with([
    'zákazník ji odmítl' => [fn (object $test) => expect(declinedSendCustomer($test, fn (string $revision) => new DeclineQuote($test->quote, $revision))->ok())->toBeTrue(), '2026-11-23 10:00', Quote::DECLINED],
    'řemeslník ji stáhl' => [fn (object $test) => expect(Quotes::run($test->company, new WithdrawQuote($test->quote, 2))->ok())->toBeTrue(), '2026-11-23 10:00', Quote::WITHDRAWN],
    'prošla jí platnost' => [fn (object $test) => null, '2026-12-06 10:00', Quote::SENT],
]);

it('odeslané verzi po odmítnutí prošla platnost: Bára už netvrdí, že nabídka zůstává', function () {
    $card = declinedSendEdited($this);
    declinedSendTap($this, $card);

    Outbound::at('2026-12-06 10:00');

    expect(declinedSendSpoken($this->company, $card))->toBe('Nechci to. Úprava nabídky, která ještě neodešla, je zahozená.');
});

it('úpravu novější, než na kterou se karta ptala, odmítnutí nechá', function () {
    $card = declinedSendEdited($this);
    expect(Quotes::run($this->company, new EditQuote($this->quote, 3, declinedSendContent('30.000')))->ok())->toBeTrue();

    declinedSendTap($this, $card);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(Quotes::revision($this->company, $this->quote)->totals['payable'])->toBe(1050000)
        ->and(declinedSendSpoken($this->company, $card))->toBe('Nechci to.');
});

it('kartu stáhne Bára: není to odmítnutí a úprava zůstane', function () {
    $card = declinedSendEdited($this);

    expect(app(DomainProposals::class)->withdraw(Actor::assistantFor($this->company->id, $this->tradesman), $card, (string) Str::uuid7())->ok())->toBeTrue();
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Withdrawn)
        ->and(Quotes::revision($this->company, $this->quote)->totals['payable'])->toBe(875000);
});
