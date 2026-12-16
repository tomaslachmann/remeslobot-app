<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceTerms;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Snapshot\RequiredDetails;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

/*
 * Sdílené založení karty k vystavení (`issue_invoice`) z konceptu faktury (#1160), které zavolají nástroje faktury z věty
 * (#1506) a úpravy větou (#1509). Šev je přímé volání modulu z tahu řemeslníka; pravidla karty testuje
 * `InvoiceCardTest`. Koncept: neplátce, 2 ks baterie po 1 400 Kč, bezhotovostně na výchozí účet firmy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník bez kontaktu (nemá zapsaný kontakt ani místnost) | výchozí kanál `null`, karta bez kanálu s `preview.unsent = no_contact`; model dostane, že se faktura jen vystaví a má se doptat na kontakt |
 * | zákazník kontakt má, ale teď na něj psát nejde (#2035) | karta bez kanálu s `preview.unsent = unreachable`, text karty neříká „nemá kontakt“; model dostane, že se faktura jen vystaví, na kontakt se nemá ptát, odkaz do zprávy nepíše a řemeslník ho pošle sám přes Sdílet |
 * | zákazník řekl „nepište mi“ | karta bez kanálu s `preview.unsent = customer_refused`; model dostane, že se faktura jen vystaví a neodejde |
 * | koncept s řádky | karta čeká v rozhovoru řemeslníka; model dostane částku z kódu a co se po souhlasu stane se zprávou zákazníkovi (#277: zákazník scény nemá kanál, faktura se jen vystaví a Bára se doptá na kontakt; odeslání zkouší `InvoiceCardTest`) |
 * | koncept se změnil, karta znovu | stará karta stažená, čeká jen nová s novou částkou |
 * | obnovený tah | druhá karta nevznikne, model dostane tutéž částku |
 * | stejný koncept z jiného tahu | druhá karta nevznikne, nic se nestáhne; model dostane částku čekající karty |
 * | v rozhovoru čekají karty dvou konceptů, jeden z nich znovu | model dostane částku karty právě toho konceptu |
 * | firma bez účtu, zákazník bez jména | karta nevznikne, koncept zůstane; model dostane důvody, čím je doplnit, a že nemá nic dávat ke schválení |
 * | čeká karta, pak vystavení začne bránit | čekající karta se stáhne, nová nevznikne |
 * | firma bez zápisu v rejstříku | karta vznikne, model dostane upozornění |
 * | vystavit nejde a chybí zápis v rejstříku | karta nevznikne, model dostane důvod i upozornění |
 * | čekající karta vyřízená mezi nalezením a stažením | `DECIDED_MEANWHILE`, karta zůstane vyřízená |
 * | každý kód důvodu vystavení | má radu; firma bez účtu dostane i cestu hotově (#1513) |
 * | podmínky od nástroje: hotově, 0 dní, firma bez účtu | karta je nese a vznikne bez důvodu vystavení (#1513) |
 * | ID není UUID, koncept cizí firmy, vystavená faktura | karta nevznikne, model dostane čistý důvod |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->draft = Issuing::draft($this->scene->company, [Issuing::freeRow()]);
    // Upozornění na zápis v rejstříku zkouší vlastní test.
    CompanyActions::run($this->scene->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$this->scene->company->id]));
    // Zákazník scény nemá kontakt: se zapsaným číslem by mu faktura odešla SMS i bez místnosti (#1921).
    CompanyActions::run($this->scene->company, new RunStatement('delete from person_identifiers where person_id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($this->scene->company, $this->draft)->job_id]));
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Volání v rozhovoru řemeslníka scény; `$step` odliší volání různých tahů. */
function invoiceCardsRun(Appointments $scene, int $step): ToolRun
{
    $turn = new AssistantTurn('01a20000-0000-7000-8000-00000000000'.$step, $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));
}

/** @return list<array{payable: int, status: string}> karty faktury firmy v pořadí vzniku */
function invoiceCardStates(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('payload->command->type', IssueInvoiceCommand::NAME)->orderBy('created_at')->get()
        ->map(fn (Proposal $card) => ['payable' => $card->payload['command']['input']['payable'], 'status' => $card->status->value])->all());
}

it('karta z konceptu čeká u řemeslníka a model dostane částku z kódu', function () {
    Issuing::bankAccount($this->scene->company);

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);

    expect([$outcome->text, $outcome->isError])->toBe([ProposeDecision::PENDING.' Faktura na kartě je na 2 800 Kč; tuhle částku řekni řemeslníkovi tak, jak je. Zákazník nemá kontakt, kudy mu fakturu poslat, takže se po souhlasu jen vystaví: řekni to řemeslníkovi a zeptej se ho na kontakt na zákazníka.', false])
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'pending']]);
});

it('zákazník bez kontaktu: karta je bez kanálu a model dostane, že se faktura jen vystaví a má se doptat na kontakt', function () {
    Issuing::bankAccount($this->scene->company);
    $default = CompanyContext::run($this->scene->company->id, fn () => InvoiceCardInput::defaultChannel(Document::query()->findOrFail($this->draft)));

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    $input = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->findOrFail($outcome->proposalId)->payload['command']['input']);

    expect($default)->toBeNull()
        ->and([$input['channel'], $input['preview']['unsent']])->toBe([null, 'no_contact'])
        ->and($outcome->text)->toBe(ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, '2 800 Kč', InvoiceCards::UNSENT));
});

it('zákazník řekl „nepište mi“: karta kanál neslibuje a model dostane, že se faktura jen vystaví', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    $customer = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($company, $this->draft)->job_id)->value('customer_person_id'));
    CompanyActions::run($company, new SetContactRefusal($customer, true));
    Turns::drainEvents();

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    $input = CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($outcome->proposalId)->payload['command']['input']);

    expect([$input['channel'], $input['preview']['unsent']])->toBe([null, 'customer_refused'])
        ->and($outcome->text)->toBe(ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, '2 800 Kč', InvoiceCards::REFUSED));
});

it('zákazník kontakt má, ale teď na něj psát nejde: karta ani model neřeknou „nemá kontakt“ a Bára odkáže na Sdílet (#2035)', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    $customer = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($company, $this->draft)->job_id)->value('customer_person_id'));
    // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí.
    CompanyActions::run($company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $customer]));

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    $card = CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($outcome->proposalId)->payload);

    expect([$card['command']['input']['channel'], $card['command']['input']['preview']['unsent']])->toBe([null, 'unreachable'])
        ->and($card['text'])->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)? Zákazníkovi ji teď nemám kudy poslat, i když kontakt má. Odkaz do portálu mu můžeš poslat sám přes Sdílet v aplikaci.')
        ->and($outcome->text)->toBe(ProposeDecision::PENDING.' Faktura na kartě je na 2 800 Kč; tuhle částku řekni řemeslníkovi tak, jak je. Zákazník kontakt má, ale teď na něj fakturu poslat nejde, takže se po souhlasu jen vystaví: řekni to řemeslníkovi. Na kontakt se neptej, zapsaný už má, a odkaz do své zprávy nepiš: řekni řemeslníkovi, že odkaz do portálu mu může poslat sám přes Sdílet v aplikaci.');
});

it('po změně konceptu nová karta nahradí čekající kartu téhož konceptu', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    Issuing::draft($this->scene->company, [Issuing::freeRow(150000)], $this->draft);

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $this->draft, new InvoiceTerms);

    expect($outcome->text)->toBe(ProposeDecision::PENDING.' '.CommandCards::REPLACED.' Faktura na kartě je na 3 000 Kč; tuhle částku řekni řemeslníkovi tak, jak je. Zákazník nemá kontakt, kudy mu fakturu poslat, takže se po souhlasu jen vystaví: řekni to řemeslníkovi a zeptej se ho na kontakt na zákazníka.')
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'withdrawn'], ['payable' => 300000, 'status' => 'pending']]);
});

it('obnovený tah druhou kartu nezaloží a řekne tutéž částku', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $run = invoiceCardsRun($this->scene, 1);
    $call = new ToolCall('call_a', 'propose_test', '{}');

    $first = $cards->raise($call, $run, $this->draft, new InvoiceTerms);
    $again = $cards->raise($call, $run, $this->draft, new InvoiceTerms);

    expect([$again->text, $again->proposalId])->toBe([$first->text, $first->proposalId])
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'pending']]);
});

it('stejný koncept z jiného tahu: druhá karta nevznikne a nic se nestáhne', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);

    $again = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $this->draft, new InvoiceTerms);

    expect([$again->text, $again->isError])->toBe([ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, '2 800 Kč', InvoiceCards::UNSENT), false])
        ->and(invoiceCardStates($this->scene))->toBe([['payable' => 280000, 'status' => 'pending']]);
});

it('čekají karty dvou konceptů: opakované volání řekne částku karty téhož konceptu', function () {
    Issuing::bankAccount($this->scene->company);
    $other = Issuing::draft($this->scene->company, [Issuing::freeRow(150000)]);
    $cards = app(InvoiceCards::class);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $other, new InvoiceTerms);

    $first = $cards->raise(new ToolCall('call_c', 'propose_test', '{}'), invoiceCardsRun($this->scene, 3), $this->draft, new InvoiceTerms);
    $second = $cards->raise(new ToolCall('call_d', 'propose_test', '{}'), invoiceCardsRun($this->scene, 4), $other, new InvoiceTerms);

    // Zákazník druhého konceptu má zapsané číslo, takže jeho faktura odejde SMS (#1921).
    expect([$first->text, $second->text])->toBe([ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, '2 800 Kč', InvoiceCards::UNSENT), ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, '3 000 Kč', sprintf(InvoiceCards::SENDS, 'SMS'))])
        ->and(array_column(invoiceCardStates($this->scene), 'status'))->toBe(['pending', 'pending']);
});

it('dokud fakturu vystavit nejde, karta nevznikne a model dostane důvod i čím ho doplnit (živé zkoušení 4. 12. 2026)', function (Closure $before, string $reasons) {
    $before($this->scene->company, $this->draft);

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);

    expect([$outcome->text, $outcome->isError])->toBe([sprintf(InvoiceCards::NOT_ISSUABLE, '2 800 Kč', $reasons), false])
        ->and($outcome->proposalId)->toBeNull()
        ->and(invoiceCardStates($this->scene))->toBe([])
        ->and(DocumentDrafts::load($this->scene->company, $this->draft)->state)->toBe('draft');
})->with([
    'firma bez účtu: důvod vystavení i cesta hotově (#1513)' => [fn () => null, 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti. Bankovní účet firmy navrhneš přes propose_bank_account, až ho řemeslník řekne. Když zákazník platí hotově, pošli propose_invoice znovu s payment_method cash.'],
    'zákazník bez jména' => [function (Company $company, string $draft) {
        Issuing::bankAccount($company);
        CompanyActions::run($company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($company, $draft)->job_id]));
    }, 'Doklad nejde vystavit: zákazník zakázky nemá jméno. Jméno zákazníka ulož přes name_person, až ho řemeslník řekne; fakturuje-li se na firmu, navrhni její údaje přes propose_billing_details.'],
]);

it('čekající karta ke konceptu, který teď vystavit nejde, se stáhne a nová nevznikne', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);
    CompanyActions::run($this->scene->company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($this->scene->company, $this->draft)->job_id]));

    $outcome = $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $this->draft, new InvoiceTerms);

    expect($outcome->text)->toStartWith('Koncept faktury je uložený na 2 800 Kč.')->toContain('zákazník zakázky nemá jméno', InvoiceCards::WITHDRAWN)
        ->and(array_column(invoiceCardStates($this->scene), 'status'))->toBe(['withdrawn']);
});

it('fakturu vystavit nejde a na faktuře by něco chybělo: model dostane důvod i upozornění', function () {
    CompanyActions::run($this->scene->company, new RunStatement('update companies set registry_entry = null where id = ?', [$this->scene->company->id]));

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);

    expect($outcome->text)->toStartWith('Koncept faktury je uložený na 2 800 Kč.')
        ->toEndWith(sprintf(InvoiceCards::WARNED, 'Na faktuře bude chybět údaj o zápisu v rejstříku; faktura platí i tak, doplnit ho jde v údajích firmy.'))
        ->and(invoiceCardStates($this->scene))->toBe([]);
});

it('čekající kartu, kterou řemeslník mezitím vyřídil, stažení nestáhne a model ví proč', function () {
    Issuing::bankAccount($this->scene->company);
    $cards = app(InvoiceCards::class);
    $old = $cards->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms)->proposalId;
    CompanyActions::run($this->scene->company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($this->scene->company, $this->draft)->job_id]));
    // Souhlas projde mezi tím, co modul kartu najde jako čekající, a jejím stažením (jiné spojení, mimo transakci tahu).
    Proposal::retrieved(function (Proposal $card) use (&$old) {
        if ($card->id === $old) {
            DB::connection('pgsql_owner')->table('proposals')->where('id', $old)->update(['status' => 'answered', 'answer' => '{"decision":"approve"}', 'answered_at' => now()]);
            $old = null;
        }
    });

    $outcome = $cards->raise(new ToolCall('call_b', 'propose_test', '{}'), invoiceCardsRun($this->scene, 2), $this->draft, new InvoiceTerms);

    expect([$outcome->text, $outcome->isError])->toBe([CommandCards::DECIDED_MEANWHILE, true])
        ->and(array_column(invoiceCardStates($this->scene), 'status'))->toBe(['answered']);
});

it('každý kód, kterým moduly registru IssueBlockers vystavení brání, má radu, čím ho doplnit', function () {
    $codes = [...array_keys(RequiredDetails::REASONS), PaymentTerms::BANK_ACCOUNT_REQUIRED, DocumentContent::INCOMPLETE];

    expect(array_diff($codes, array_keys(InvoiceCards::REMEDIES)))->toBe([]);
});

it('firma bez zápisu v rejstříku: karta vznikne a model dostane upozornění', function () {
    Issuing::bankAccount($this->scene->company);
    CompanyActions::run($this->scene->company, new RunStatement('update companies set registry_entry = null where id = ?', [$this->scene->company->id]));

    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms);

    expect($outcome->text)->toEndWith(sprintf(InvoiceCards::WARNED, 'Na faktuře bude chybět údaj o zápisu v rejstříku; faktura platí i tak, doplnit ho jde v údajích firmy.'));
});

it('karta nevznikne nad tím, co fakturou z karty není; model dostane čistý důvod', function (Closure $draft, string $text) {
    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $draft($this->scene->company), new InvoiceTerms);

    expect([$outcome->text, $outcome->isError])->toBe([InvoiceCards::NOT_PROPOSED.$text, true])
        ->and(invoiceCardStates($this->scene))->toBe([]);
})->with([
    'ID není UUID' => [fn () => 'not-a-uuid', 'Koncept faktury neexistuje.'],
    'koncept cizí firmy' => [fn () => Issuing::draft(Companies::create('Svoboda'), [Issuing::freeRow()]), 'Koncept faktury neexistuje.'],
    'vystavená faktura' => [fn (Company $company) => CreditNotes::invoice($company), 'Doklad už je vystavený.'],
]);

it('karta nese podmínky od nástroje: hotově se splatností v den vystavení vznikne i bez účtu firmy (#1513)', function () {
    $outcome = app(InvoiceCards::class)->raise(new ToolCall('call_a', 'propose_test', '{}'), invoiceCardsRun($this->scene, 1), $this->draft, new InvoiceTerms(PaymentMethod::Cash, 0));
    $input = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->findOrFail($outcome->proposalId)->payload['command']['input']);

    expect($outcome->isError)->toBeFalse()
        ->and([$input['payment_method'], $input['due_days'], $input['bank_account_id'], $input['preview']['blockers']])->toBe(['cash', 0, null, []]);
});
