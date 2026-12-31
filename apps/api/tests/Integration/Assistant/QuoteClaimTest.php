<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\AssistantStep;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Tvrzení `quote` a `handoff.quote_id` přes šev tahu s fake modelem (#634, návrh §2.2). Částku a platnost
 * do věty skládá kód z poslední odeslané verze nabídky zákazníka místnosti. Oporu dá jen nabídka, kterou zákazník dostal,
 * takže ji Bára zopakuje sama i bez povolení oblasti (#1990, zakladatel 13. 12. 2026 ke známým údajům: „Zopakuje sama
 * (Doporučeno)“); na kartu ji pošle jen „mluvím jen já“ nebo nový údaj vedle ní. Dokud řemeslník
 * nabídku upravuje a novou verzi neposlal, oporu nemá vůbec. „Dnes“ je pondělí 23. 11. 2026, nabídka z `Quotes::content()` je na 7 000 Kč a platí do 5. 12. 2026.
 */

uses(CleanDatabase::class);

const QUOTE_CLAIM_PHRASE = '7 000 Kč s platností do 5. prosince';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Prague'));
});

afterEach(fn () => Turns::repairInserts());

/** @return array{Company, string, string} firma, místnost a její zákazník */
function quoteClaimRoom(string $name = 'Hájek podlahy'): array
{
    $company = Companies::create($name);
    $room = ReplyTurns::room($company);

    return [$company, $room, (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room))];
}

/**
 * Nabídka u nové zakázky člověka `$personId`; `$send` ji odešle (verze agregátu je pak 2). Tah v testu je jeden, takže
 * id nabídky fake zná z přípravy; v rozhovoru ho Bára má z výsledku get_job_details (s pamětí i z dřívější zprávy,
 * `CustomerToolMemoryToolsTest`).
 */
function quoteClaimQuote(Company $company, string $personId, ?QuoteContent $content = null, bool $send = true): string
{
    $id = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $personId), $content ?? Quotes::content()))->data['quote_id'];
    BlindFake::knows($id, 'nabídka z přípravy testu; v rozhovoru je z výsledku get_job_details');
    if ($send) {
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();
    }

    return $id;
}

function quoteClaimContent(int $unitPrice = 35000, string $vatMode = 'non_payer', ?string $vatCode = null, ?string $validUntil = '2026-12-05', PaymentMethod $paymentMethod = PaymentMethod::Cashless): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, $unitPrice, $vatMode, $vatCode, 'said')], 'net', '2026-11-05', $validUntil, $paymentMethod);
}

/** Zakázka nabídky čeká na kontrolu řemeslníka (#738): Bára na ni u zákazníka nenaváže. */
function quoteClaimUnderReview(Company $company, string $room, string $id): string
{
    Proposals::send($company, new RaiseProposal('notice', 'room', $room, ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key(Quotes::load($company, $id)->job_id), about: About::noArea()->waiting()));

    return $id;
}

function quoteClaimState(Company $company, string $id, string $state): void
{
    Quotes::setState($company, $id, $state);
}

/** @return list<object> karty schválení firmy */
function quoteClaimCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

it('bez povolení odejde částka odeslané nabídky hned: zákazník ji dostal, karta ani oznámení nevznikne (#1990)', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->not->toContain('gate_decision:propose')->not->toContain('gate_decision:execute_and_notify')
        ->and(quoteClaimCards($company))->toBe([])
        ->and(GrantedAreas::$asked)->not->toContain(QuoteClaim::class)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na '.QUOTE_CLAIM_PHRASE.'.']);
});

it('zákazník „mluvím jen já“: částka nabídky jde na kartu, složená kódem, a sama neodejde', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    Outbound::silent($company, $person);
    $model = FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $payload = json_decode(quoteClaimCards($company)[0]->payload, true);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and($model->remaining())->toBe(1)
        ->and($payload['command']['input']['reply']['text'])->toBe('Nabídka vychází na '.QUOTE_CLAIM_PHRASE.'.')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('s povolením odejde částka a platnost sama a kontrola vidí oporu z odeslané verze', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    GrantedAreas::install(true, onlyFor: $person, onlyType: QuoteClaim::class);
    $model = FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => strtoupper($id)]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe([
        'kind' => 'quote', 'id' => $id, 'state' => 'sent', 'revision_no' => 1, 'total' => '7 000 Kč', 'valid_until' => '2026-12-05', 'phrase' => QUOTE_CLAIM_PHRASE,
    ])->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na '.QUOTE_CLAIM_PHRASE.'.'])
        ->and(Turns::handoffs($company))->toBe([]);
});

// Zakladatel 25. 12. 2026: „Bez ceny, starší karta neprojde (Doporučeno)“.
it('na odeslání čeká novější verze: cena odeslané verze nemá oporu, Bára odpoví bez ceny a karta nevznikne', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(31500)))->ok())->toBeTrue();
    GrantedAreas::install(false);
    $model = FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::call('Nabídku teď pan Hájek upravuje.', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain(QuoteClaim::UPDATING)->not->toContain(QuoteClaim::UNKNOWN)
        ->and(quoteClaimCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídku teď pan Hájek upravuje.']);
});

it('novější verze odešla: její cenu Bára zopakuje sama, bez karty', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(31500)))->ok())->toBeTrue()
        ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(quoteClaimCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na 6 300 Kč s platností do 5. prosince.']);
});

it('řemeslník neodeslanou úpravu zahodil: cenu odeslané verze Bára zase zopakuje sama', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(31500)))->ok())->toBeTrue()
        ->and(Quotes::run($company, new DiscardQuoteEdit($id, 3))->ok())->toBeTrue();
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(quoteClaimCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na '.QUOTE_CLAIM_PHRASE.'.']);
});

it('schválená nabídka s rozepsanou úpravou: cenu přijaté verze Bára zopakuje sama', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(31500)))->ok())->toBeTrue();
    quoteClaimState($company, $id, Quote::ACCEPTED);
    GrantedAreas::install(false);
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(quoteClaimCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na 7 000 Kč.']);
});

it('částku a platnost skládá kód podle nabídky', function (Closure $content, ?string $state, string $phrase) {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person, $content());
    if ($state !== null) {
        quoteClaimState($company, $id, $state);
    }
    GrantedAreas::install(true);
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(["Nabídka vychází na {$phrase}."]);
})->with([
    'plátce: částka s daní a „s DPH“' => [fn () => quoteClaimContent(vatMode: 'standard', vatCode: 'standard'), null, '8 470 Kč s DPH s platností do 5. prosince'],
    'přenesená daňová povinnost: daň odvede zákazník, „bez DPH“' => [fn () => quoteClaimContent(vatMode: 'reverse_charge_92e'), null, '7 000 Kč bez DPH s platností do 5. prosince'],
    'hotově s haléři: částka k úhradě po zaokrouhlení, ne součet' => [fn () => quoteClaimContent(35033, paymentMethod: PaymentMethod::Cash), null, '7 007 Kč s platností do 5. prosince'],
    'bez platnosti jen částka' => [fn () => quoteClaimContent(validUntil: null), null, '7 000 Kč'],
    'platnost končí dnes: ještě platí' => [fn () => quoteClaimContent(validUntil: '2026-11-23'), null, '7 000 Kč s platností do 23. listopadu'],
    'schválená: částka bez platnosti' => [fn () => quoteClaimContent(), Quote::ACCEPTED, '7 000 Kč'],
    'schválená po dni platnosti: částka platí dál' => [fn () => quoteClaimContent(validUntil: '2026-11-20'), Quote::ACCEPTED, '7 000 Kč'],
]);

// #1668: quote_id může být z paměti nástrojů a nabídka se mezitím změnit; tah nekončí, rada jmenuje get_job_details.
it('nabídka bez opory se zákazníkovi neřekne ani s povolením: rada zjistit stav přes get_job_details, tah pokračuje', function (Closure $quote) {
    [$company, $room, $person] = quoteClaimRoom();
    $id = $quote($company, $person, $room);
    BlindFake::knows($id, 'nabídka bez opory je záměrná příprava testu (cizí, vymyšlená, neplatná)');
    GrantedAreas::install(true);
    $model = FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::call('Kterou nabídku myslíte?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain(QuoteClaim::UNKNOWN)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Kterou nabídku myslíte?'])
        ->and(Turns::handoffs($company))->toBe([]);
})->with([
    'koncept, který neodešel' => [fn (Company $company, string $person) => quoteClaimQuote($company, $person, send: false)],
    'odmítnutá' => [function (Company $company, string $person) {
        quoteClaimState($company, $id = quoteClaimQuote($company, $person), Quote::DECLINED);

        return $id;
    }],
    'prošlá' => [function (Company $company, string $person) {
        quoteClaimState($company, $id = quoteClaimQuote($company, $person), Quote::EXPIRED);

        return $id;
    }],
    'po dni platnosti' => [fn (Company $company, string $person) => quoteClaimQuote($company, $person, quoteClaimContent(validUntil: '2026-11-22'))],
    'den po platnosti krátce po půlnoci v pásmu firmy (v UTC je ještě den platnosti)' => [function (Company $company, string $person) {
        $id = quoteClaimQuote($company, $person);
        test()->travelTo(CarbonImmutable::parse('2026-12-06 00:30', 'Europe/Prague'));

        return $id;
    }],
    'verze bez celočíselné částky k úhradě' => [function (Company $company, string $person) {
        $id = quoteClaimQuote($company, $person, send: false);
        CompanyActions::run($company, new RunStatement("update quote_revisions set totals = totals - 'payable' where quote_id = ?", [$id]));
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    }],
    'plátce: verze bez celočíselné daně v součtech' => [function (Company $company, string $person) {
        $id = quoteClaimQuote($company, $person, quoteClaimContent(vatMode: 'standard', vatCode: 'standard'), send: false);
        CompanyActions::run($company, new RunStatement("update quote_revisions set totals = jsonb_set(totals, '{vat}', 'null') where quote_id = ?", [$id]));
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    }],
    'daň zčásti v částce a zčásti ji odvede zákazník' => [fn (Company $company, string $person) => quoteClaimQuote($company, $person, new QuoteContent([
        new QuoteLine('Materiál', '1.000', Unit::Piece, 100000, 'standard', 'standard', 'said'),
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'reverse_charge_92e', null, 'said'),
    ], 'net', '2026-11-05', '2026-12-05'))],
    'režim DPH, který registr nezná' => [function (Company $company, string $person) {
        $id = quoteClaimQuote($company, $person, send: false);
        CompanyActions::run($company, new RunStatement("update quote_revisions set totals = jsonb_set(totals, '{recap,0,vat_mode}', '\"unknown\"') where quote_id = ?", [$id]));
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    }],
    'nabídka zakázky ke kontrole řemeslníka (#738)' => [fn (Company $company, string $person, string $room) => quoteClaimUnderReview($company, $room, quoteClaimQuote($company, $person))],
    'vymyšlená' => [fn () => '0190a0a0-0000-7000-8000-000000000001'],
    'bez platného id' => [fn () => 'nesmysl'],
    'nabídka jiného zákazníka téže firmy' => [fn (Company $company) => quoteClaimQuote($company, People::create($company, 'Jana Dvořáková', '602111222'))],
    'nabídka jiné firmy' => [function () {
        $other = Companies::create('Malíři');

        return quoteClaimQuote($other, People::create($other, 'Jan Novák', '602999888'));
    }],
]);

it('nabídka se mezi kartou a schválením změnila: odpověď neodejde', function (Closure $change, string $reason = ReplyClaims::CHANGED) {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    Outbound::silent($company, $person);
    $before = array_column(Turns::outbound($company, $room), 'body');
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $card = quoteClaimCards($company)[0]->id;
    $change($company, $id);

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $settled = CompanyContext::run($company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe($reason)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([...$before, ReplyTurns::HANDOFF_TEXT]);
})->with([
    'odešla nová verze s jinou cenou' => [function (Company $company, string $id) {
        expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(50000)))->ok())->toBeTrue()
            ->and(Quotes::run($company, SendQuote::direct($id, 3))->ok())->toBeTrue();
    }],
    'řemeslník ji upravil a novou verzi neposlal' => [fn (Company $company, string $id) => expect(CompanyActions::run($company, new EditQuote($id, 2, quoteClaimContent(50000)))->ok())->toBeTrue(), QuoteClaim::OUTDATED],
    'zákazník ji odmítl' => [fn (Company $company, string $id) => quoteClaimState($company, $id, Quote::DECLINED)],
    'platnost mezitím uplynula' => [fn () => test()->travelTo(CarbonImmutable::parse('2026-12-06 08:00', 'Europe/Prague'))],
]);

it('po schválení karty odejde částka beze změny', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    Outbound::silent($company, $person);
    $before = array_column(Turns::outbound($company, $room), 'body');
    FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => $id]]), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    Proposals::answer($company, Proposals::tradesman($company), quoteClaimCards($company)[0]->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([...$before, ReplyTurns::HANDOFF_TEXT, 'Nabídka vychází na '.QUOTE_CLAIM_PHRASE.'.']);
});

it('předání nese nabídku zákazníka, které se sleva týká', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    GrantedAreas::install(true);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => strtoupper($id)]])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $id]);
});

it('předání vedle částky nabídky: kontrola vidí, které nabídky se otázka týká, a otázka ji nese', function () {
    [$company, $room, $person] = quoteClaimRoom();
    $id = quoteClaimQuote($company, $person);
    GrantedAreas::install(true);
    $claims = [['kind' => 'quote', 'quote_id' => $id], ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => null, 'quote_id' => $id]];
    $model = FakeModel::swap([ReplyTurns::call('Nabídka vychází na {claim:1}, {claim:2}.', $claims), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Nabídka vychází na '.QUOTE_CLAIM_PHRASE.', na slevu se zeptám řemeslníka.'])
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[1])->toMatchArray(['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => ['topic_kind' => 'discount', 'quote_id' => $id]])
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => null, 'quote_id' => $id]);
});

it('nabídka, kterou zákazník neviděl nebo není jeho, se u předání bere jako neřečená a téma zůstane', function (Closure $quote) {
    [$company, $room, $person] = quoteClaimRoom();
    GrantedAreas::install(true);
    $id = $quote($company, $person, $room);
    BlindFake::knows($id, 'nabídka bez opory je záměrná příprava testu (vymyšlená, neplatná)');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $id]])]);

    Turns::run($company, $room);

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => null]);
})->with([
    'koncept, který neodešel' => [fn (Company $company, string $person) => quoteClaimQuote($company, $person, send: false)],
    'nabídka zakázky ke kontrole řemeslníka (#738)' => [fn (Company $company, string $person, string $room) => quoteClaimUnderReview($company, $room, quoteClaimQuote($company, $person))],
    'vymyšlená' => [fn () => '0190a0a0-0000-7000-8000-000000000001'],
    'bez platného id' => [fn () => 'nesmysl'],
    'nabídka jiného zákazníka téže firmy' => [fn (Company $company) => quoteClaimQuote($company, People::create($company, 'Jana Dvořáková', '602111222'))],
    'nabídka jiné firmy' => [function () {
        $other = Companies::create('Malíři');

        return quoteClaimQuote($other, People::create($other, 'Jan Novák', '602999888'));
    }],
]);

it('čeká otázka na slevu a zákazník chce slevu z jiné nabídky: řemeslník dostane novou kartu, k téže nabídce jen zprávu', function (bool $other, int $cards) {
    [$company, $room, $person] = quoteClaimRoom();
    $first = quoteClaimQuote($company, $person);
    $second = quoteClaimQuote($company, $person);
    $claim = fn (string $id) => ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => null, 'quote_id' => $id];
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [$claim($first)])]);
    Turns::run($company, $room);
    Rooms::sms($company, '+420777123456', 'A jak je to se slevou?');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [$claim($other ? $second : $first)])]);

    Turns::run($company, $room);

    expect(array_map(fn (array $handoff) => $handoff['payload']['quote_id'], Turns::handoffs($company)))->toBe($other ? [$first, $second] : [$first])
        ->and(Turns::handoffs($company))->toHaveCount($cards);
})->with(['jiná nabídka' => [true, 2], 'táž nabídka' => [false, 1]]);

it('odmítnutou nabídku předání nese: zákazník ji viděl a řemeslník o ní rozhoduje', function () {
    [$company, $room, $person] = quoteClaimRoom();
    quoteClaimState($company, $id = quoteClaimQuote($company, $person), Quote::DECLINED);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => null, 'quote_id' => $id]])]);

    Turns::run($company, $room);

    expect(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'quote_id' => $id]);
});

it('nástroj nabízí quote ve společné větvi a handoff s vlastním polem nabídky', function () {
    $schema = json_decode(app(ReplyCustomerTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $of = fn (string $name) => array_find($schema['properties']['claims']['items']['anyOf'], fn (array $branch) => in_array($name, $branch['properties']['kind']['enum'], true));

    expect($of('quote')['required'])->toBe(['kind', 'id'])
        ->and($of('quote')['additionalProperties'])->toBeFalse()
        ->and($of('quote')['properties']['id']['type'])->toBe('string')
        ->and($of('handoff')['properties']['quote_id']['type'])->toBe(['string', 'null']);
});
