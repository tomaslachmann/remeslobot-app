<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ProposeInvoice\ChangedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\JobInvoiced;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidPaymentTerms;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\TurnKey;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\InvoiceDraftText;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Faktura z věty řemeslníka (#1506) přes šev tahu s fake modelem: Bára zavolá `propose_invoice` se zakázkou nebo
 * zákazníkem a položkami; kód založí nebo použije koncept faktury, zapíše položky a založí kartu k vystavení
 * (#1160). Že model z věty pozná zakázku, položky a jednotky, měří eval. Firma je neplátce s účtem a údaji pro doklady,
 * zákazník Jan Novák má jednu otevřenou zakázku (Koupelna Nováková); ceník má potvrzenou pokládku vinylu za 350 Kč/m².
 * Stav zakázky ani předchozí faktury výběr neomezují (zakladatel 27. 11. 2026, UC-11 až UC-15 story #51). Dokud fakturu
 * vystavit nejde, karta nevznikne a koncept zůstane (zakladatel 4. 12. 2026 ze živého zkoušení).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | podle jména, jedna otevřená zakázka: vinyl z ceníku 20 m² a práce paušálem 12 000 Kč | koncept se dvěma řádky, karta, Bára dostane částku 19 000 Kč z kódu |
 * | podle jména, jediná zakázka je hotová | vezme se bez ptání, karta |
 * | podle ID hotová / zrušená / ztracená zakázka | koncept a karta, stav nerozhoduje |
 * | zakázka s vystavenou fakturou (i hotová) | další koncept a karta bez otázky; Bára dostane jednou větou součet a počet vystavených faktur |
 * | zákazník má víc zakázek | nic se nezaloží; nabídka otevřených a nejvýš 3 naposledy dokončených, počet všech; Bára se zeptá |
 * | zákazník má jen zrušené a ztracené zakázky | nic se nezaloží; nabídka nejvýš 3 naposledy založených, ať není prázdná |
 * | job_id jako adresa `jobs/…` vedle jména | zakázka z adresy; neplatné job_id nespadne na jméno, Bára dostane, že zakázku nenajde |
 * | zákazník nemá žádnou zakázku | koncept na člověka a karta (#1880, `ProposeInvoiceOnPersonTest`) |
 * | čekající koncept téže zakázky | použije se, nová karta nahradí starou; víc konceptů: nejstarší |
 * | přepsaný koncept bez dřívější položky (z ceníku, volné, jedné ze dvou stejného názvu) | Bára dostane výčet zmizelých položek z kódu; jiná cena téže položky zmizení není |
 * | řečená cena u položky ceníku | platí (`said`); rovná ceníku je cena ceníku (`price_list`) |
 * | plátce: řečená sazba u položky ceníku / neplátce: sazba od modelu | řečená přebije ceník / kód ji zahodí |
 * | faktura zakázky zrušená dobropisem | věta o vyfakturovaném má čistý součet po dobropisech a počet vystavených faktur |
 * | plátce, volná položka bez sazby, vedle položky ceníku (#1485) | řádek s odhadem, koncept bez karty; Bára dostane položku s odhadem, že částka je odhad a ať se zeptá; po odpovědi „snížená“ karta, řádek `reduced` bez odhadu, ceník se svou sazbou |
 * | plátce řekne sazbu volné položky hned | bez odhadu, karta, Bára se neptá |
 * | přepsaný koncept, který vystavit nejde | Bára dostane důvod, čím ho doplnit, i zmizelé položky |
 * | firma bez účtu, pak účet doplněn a táž věta znovu | 1. koncept bez karty, Bára dostane důvod a čím ho doplnit; 2. karta nad týmž konceptem, verze se neposune; 3. beze změny nic nového |
 * | firma bez sídla a IČO, zákazník bez jména (živé zkoušení 4. 12. 2026) | koncept ano, karta ne; Bára dostane všechny chybějící údaje a čím je doplnit (IČO z registru, #1497); po doplnění karta nad týmž konceptem |
 * | volná položka bez jednotky / bez ceny, neznámá položka ceníku, jiná jednotka ceníku, nulové množství | nic se nezaloží, Bára dostane důvod s číslem položky |
 * | cizí firma: zakázka podle ID, zákazník podle jména | nic nevidí, nic nezmění |
 * | obnovený tah (i po schválení a vystavení) | druhá karta ani koncept nevznikne, tatáž částka |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Příkazy karet si ověřovač podpisů vezmou při prvním použití registru: falešný napřed, registr znovu.
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    $this->job = DocumentDrafts::job($company);
    $this->customer = Jobs::load($company, $this->job)->customer_person_id;
    $this->vinyl = PriceList::confirmedItem($company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání nebo z paměti nástrojů (ToolMemoryMoneyTest), test ten krok vynechává');
    BlindFake::knows($this->customer, 'zákazník zakázky z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    BlindFake::knows($this->vinyl, 'položka ceníku z přípravy testu; Bára ji má z čtení ceníku, test ten krok vynechává');
    $this->lines = [
        ['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $this->vinyl, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    // Řemeslník napíše větu a Bára zavolá nástroj s každým vstupem; vrátí výsledky nástroje [text, chyba].
    $this->call = function (array ...$inputs): array {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => null, 'name' => 'Jan Novák', 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input], id: "call_invoice_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj podlahu.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [InvoiceDraftText::of($result[0]), $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['status' => $card->status, 'input' => json_decode($card->payload, true)['command']['input']])->all());
    // Koncepty faktur firmy: verze a položky (původ, odhad sazby).
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Document $draft) => ['job' => $draft->job_id, 'version' => $draft->version, 'lines' => DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')->get(['origin', 'vat_estimated'])->map(fn (object $line) => [$line->origin, $line->vat_estimated])->all()])->all());
    // Stav zakázky přímo v tabulce: přechody stavů zkouší testy zakázek, tady jde jen o výběr.
    $this->setStatus = fn (string $job, string $status, ?string $reason = null) => CompanyActions::run($company, new RunStatement('update jobs set status = ?, close_reason = ? where id = ?', [$status, $reason, $job]));
    // Zákazník scény má zapsané číslo, takže faktura mu po souhlasu odejde SMS (#1921).
    $this->pending = fn (int $payable, string $more = ''): string => ProposeDecision::PENDING.' '.$more.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of($payable), sprintf(InvoiceCards::SENDS, 'SMS'));
    // Obnovený tah: totéž volání nástroje se stejným klíčem tahu, přímo bez modelu.
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId));
    $this->direct = function () use ($run): ToolOutcome {
        $outcome = app(ProposeInvoiceTool::class)->run(new ToolCall('call_restored', ProposeInvoiceTool::NAME, (string) json_encode(['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null])), $run);
        Turns::drainEvents();

        return InvoiceDraftText::outcome($outcome);
    };
    // Věta o změnách, když místo položky ceníku zůstane jen „Práce“ (review #1946 S1).
    $this->rewritten = sprintf(ChangedLines::SAID, '1 „Práce“ changed (name, quantity, unit, unit_price, origin, price_list_item_id)');
    $this->vats = fn (): array => CompanyContext::run($company->id, fn () => DB::table('document_lines')->orderBy('position')->pluck('vat_code')->all());
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('podle jména s jednou otevřenou zakázkou vznikne koncept se dvěma řádky a karta; Bára dostane částku z kódu', function () {
    Issuing::bankAccount($this->scene->company);

    [$result] = ($this->call)([]);

    expect($result)->toBe([($this->pending)(1900000), false])
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['payable']], ($this->cards)()))->toBe([['pending', 1900000]])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 2, 'lines' => [['price_list', false], ['said', false]]]]);
});

it('jediná zakázka zákazníka je hotová: vezme se bez ptání', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->setStatus)($this->job, 'completed');

    [$result] = ($this->call)([]);

    expect($result)->toBe([($this->pending)(1900000), false])
        ->and(array_column(($this->drafts)(), 'job'))->toBe([$this->job]);
});

it('stav zakázky podle ID nerozhoduje: koncept a karta i na hotovou, zrušenou a ztracenou zakázku', function (string $status, ?string $reason) {
    Issuing::bankAccount($this->scene->company);
    ($this->setStatus)($this->job, $status, $reason);

    [$result] = ($this->call)(['job_id' => $this->job, 'name' => null]);

    expect($result)->toBe([($this->pending)(1900000), false])
        ->and(array_column(($this->drafts)(), 'job'))->toBe([$this->job]);
})->with([
    'hotová' => ['completed', null],
    'zrušená' => ['cancelled', 'customer_cancelled'],
    'ztracená' => ['lost', 'price'],
]);

it('zakázka s vystavenou fakturou: další koncept a karta bez otázky, Bára dostane, co už je vyfakturováno', function (string $status) {
    Issuing::bankAccount($this->scene->company);
    Issuing::issue($this->scene->company, [Issuing::freeRow()], DocumentDrafts::create($this->scene->company, job: $this->job));
    Issuing::issue($this->scene->company, [Issuing::freeRow(150000)], DocumentDrafts::create($this->scene->company, job: $this->job));
    ($this->setStatus)($this->job, $status);

    [$result] = ($this->call)([]);

    // Vystavené faktury jsou hotově se lhůtou 14 dní a karta je převezme (#1513).
    expect($result)->toBe([($this->pending)(1900000).sprintf(JobInvoiced::SAID, 'Koupelna Nováková', '5 800 Kč', 2).sprintf(SaidPaymentTerms::FROM_LAST_INVOICE, 'due_days 14, payment_method cash'), false])
        ->and(array_column(($this->drafts)(), 'job'))->toBe([$this->job]);
})->with(['otevřená' => ['in_progress'], 'stará hotová' => ['completed']]);

it('zákazník s víc zakázkami: nic se nezaloží, Bára dostane nabídku otevřených a naposledy dokončených', function () {
    $company = $this->scene->company;
    $done = [];
    foreach (['Plot', 'Garáž', 'Terasa', 'Sklep'] as $title) {
        $done[] = $job = Jobs::create($company, $this->customer, $title);
        ($this->setStatus)($job, 'completed');
    }
    ($this->setStatus)(Jobs::create($company, $this->customer, 'Půda'), 'cancelled', 'customer_cancelled');

    [[$text, $error]] = ($this->call)([]);
    $body = json_decode(explode("\n\n", $text)[0], true)['body'];

    expect($error)->toBeFalse()
        ->and(array_column($body['open_jobs'], 'title'))->toBe(['Koupelna Nováková'])
        ->and(array_column($body['recently_completed_jobs'], 'title'))->toBe(['Sklep', 'Terasa', 'Garáž'])
        ->and($body['all_jobs'])->toBe(6)
        ->and($text)->toEndWith(InvoiceJob::WHICH)
        ->and(($this->cards)())->toBe([])
        ->and(($this->drafts)())->toBe([])
        ->and($done)->toHaveCount(4);
});

it('čekající koncept téže zakázky se použije a nová karta nahradí starou', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)([]);
    $this->lines[1]['unit_price'] = 15000;

    [$result] = ($this->call)(['job_id' => $this->job, 'name' => null]);

    expect($result)->toBe([($this->pending)(2200000, CommandCards::REPLACED.' ').sprintf(ChangedLines::SAID, '2 „Práce“ changed (unit_price)'), false])
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['payable']], ($this->cards)()))->toBe([['withdrawn', 1900000], ['pending', 2200000]])
        ->and(array_column(($this->drafts)(), 'version'))->toBe([3]);
});

it('plátce s volnou položkou bez sazby: odhad, bez karty a Bára se ptá na položku; po odpovědi karta se sníženou sazbou (#1485)', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    PriceList::vatPayer($company, true);
    $item = (string) PriceList::add($company, 'Lišty', 'metre', 10000, 'standard')->data['item_id'];
    PriceList::confirm($company, $item);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z čtení ceníku, test ten krok vynechává');
    $listed = ['name' => 'Lišty', 'quantity' => '10', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null];

    [[$asked, $error]] = ($this->call)(['lines' => [$listed, $this->lines[1]]]);
    $estimated = ($this->drafts)()[0]['lines'];
    [[$answered]] = ($this->call)(['lines' => [$listed, [...$this->lines[1], 'vat_code' => 'reduced']]]);

    expect($error)->toBeFalse()
        ->and($asked)->toBe(sprintf(InvoiceCards::NOT_ISSUABLE, '15 730 Kč s DPH', sprintf(DocumentContent::ESTIMATED, '2. Práce').' '.InvoiceCards::REMEDIES[DocumentContent::INCOMPLETE]))
        ->and($estimated)->toBe([['price_list', false], ['said', true]])
        ->and($answered)->toStartWith(ProposeDecision::PENDING)
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['preview']['blockers']], ($this->cards)()))->toBe([['pending', []]])
        ->and(($this->drafts)()[0]['lines'])->toBe([['price_list', false], ['said', false]])
        ->and(($this->vats)())->toBe(['standard', 'reduced']);
});

it('plátce řekne sazbu volné položky hned: Bára se neptá a karta vznikne (#1485)', function () {
    Issuing::bankAccount($this->scene->company);
    PriceList::vatPayer($this->scene->company, true);

    [[$text]] = ($this->call)(['lines' => [[...$this->lines[1], 'vat_code' => 'standard']]]);

    expect($text)->toStartWith(ProposeDecision::PENDING)
        ->and(($this->drafts)()[0]['lines'])->toBe([['said', false]]);
});

it('firma bez účtu: koncept bez karty; po doplnění účtu táž věta založí kartu nad týmž konceptem, beze změny nic nového', function () {
    [[$first]] = ($this->call)([]);
    Issuing::bankAccount($this->scene->company);

    [[$second]] = ($this->call)([]);
    [[$third]] = ($this->call)([]);

    expect($first)->toBe(sprintf(InvoiceCards::NOT_ISSUABLE, '19 000 Kč', 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti. Bankovní účet firmy navrhneš přes propose_bank_account, až ho řemeslník řekne. Když zákazník platí hotově, pošli propose_invoice znovu s payment_method cash.'))
        ->and($second)->toBe(($this->pending)(1900000))
        ->and($third)->toBe(($this->pending)(1900000))
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['preview']['blockers']], ($this->cards)()))->toBe([['pending', []]])
        ->and(array_column(($this->drafts)(), 'version'))->toBe([2]);
});

it('neplatná položka koncept ani kartu nezaloží a Bára dostane důvod s číslem položky', function (Closure $line, string $said) {
    Issuing::bankAccount($this->scene->company);

    $invalid = $line($this);
    if (is_string($invalid['price_list_item_id'] ?? null)) {
        BlindFake::knows($invalid['price_list_item_id'], 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');
    }

    [[$text, $error]] = ($this->call)(['lines' => [$this->lines[1], $invalid]]);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(InvoiceJob::NOT_PROPOSED.'Položka 2: ')
        ->and($text)->toContain($said)
        ->and(($this->cards)())->toBe([])
        ->and(($this->drafts)())->toBe([]);
})->with([
    'volná položka s cenou za jednotku bez jednotky' => [fn ($test) => [...$test->lines[1], 'unit' => null], 'chybí jednotka'],
    'volná položka bez ceny' => [fn ($test) => [...$test->lines[1], 'unit_price' => null], 'chybí cena'],
    'neznámá položka ceníku' => [fn ($test) => [...$test->lines[0], 'price_list_item_id' => (string) Str::uuid7()], 'v ceníku firmy ji nenajdu'],
    'jiná jednotka než v ceníku' => [fn ($test) => [...$test->lines[0], 'unit' => 'piece'], 'Jiná jednotka je jiná položka'],
    'nulové množství' => [fn ($test) => [...$test->lines[1], 'quantity' => '0'], 'Množství musí být kladné'],
    'řečená cena položky ceníku s třemi desetinnými místy' => [fn ($test) => [...$test->lines[0], 'unit_price' => 380.555], MoneyInput::INVALID],
    'záporná řečená cena volné položky' => [fn ($test) => [...$test->lines[1], 'unit_price' => -350], MoneyInput::INVALID],
]);

it('cizí firma: zakázku ani zákazníka nevidí a nic nezmění', function (Closure $input, array $said) {
    $other = Companies::create('Svoboda');
    $foreign = Jobs::create($other, People::create($other, 'Petr Dvořák', '777000222'));
    BlindFake::knows($foreign, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');

    [[$text, $error]] = ($this->call)($input($foreign));

    expect([$text, $error])->toBe($said)
        ->and(($this->cards)())->toBe([])
        ->and(($this->drafts)())->toBe([])
        ->and(CompanyContext::run($other->id, fn () => Document::query()->count()))->toBe(0);
})->with([
    'zakázka podle ID' => [fn (string $job) => ['job_id' => $job, 'name' => null], [InvoiceJob::NO_JOB, true]],
    'zákazník podle jména' => [fn () => ['name' => 'Petr Dvořák'], [PersonTargets::NOBODY, false]],
]);

it('obnovený tah nezaloží druhou kartu ani koncept a řekne tutéž částku', function () {
    Issuing::bankAccount($this->scene->company);

    $first = ($this->direct)();
    $again = ($this->direct)();

    expect([$again->text, $again->proposalId])->toBe([$first->text, $first->proposalId])
        ->and($first->text)->toBe(($this->pending)(1900000))
        ->and(count(($this->cards)()))->toBe(1)
        ->and(count(($this->drafts)()))->toBe(1);
});

it('obnovený tah po schválení karty a vystavení faktury nezaloží nový koncept, nesáhne na jiný a řekne totéž', function () {
    Issuing::bankAccount($this->scene->company);
    $first = ($this->direct)();
    $hash = Proposals::load($this->scene->company, (string) $first->proposalId)->payload_hash;
    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $first->proposalId, ['decision' => 'approve'], new DeviceSignature($hash, Issuing::SIGNED));
    Turns::drainEvents();
    // Mezitím vznikl u zakázky jiný koncept (třeba z aplikace): obnovený tah do něj nic nezapíše.
    DocumentDrafts::create($this->scene->company, job: $this->job);

    $again = ($this->direct)();

    expect([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 1, 'lines' => []]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('state', Document::ISSUED)->count()))->toBe(1);
});

it('chybí sídlo a IČO firmy a jméno zákazníka: koncept ano, karta ne, Bára dostane všechny chybějící; po doplnění karta nad týmž konceptem', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    CompanyActions::run($company, new RunStatement('update companies set ico = null, address_building_number = null where id = ?', [$company->id]));
    CompanyActions::run($company, new RunStatement('update persons set display_name = null, short_name = null where id = ?', [$this->customer]));

    [[$blocked, $error]] = ($this->call)(['job_id' => $this->job, 'name' => null]);
    $draftsBefore = ($this->drafts)();
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update persons set display_name = 'Jan Novák' where id = ?", [$this->customer]));
    [[$raised]] = ($this->call)(['job_id' => $this->job, 'name' => null]);

    expect($error)->toBeFalse()
        ->and($blocked)->toStartWith('Koncept faktury je uložený na 19 000 Kč.')
        ->and($blocked)->toContain('chybí úplné sídlo', 'chybí IČO', 'zákazník zakázky nemá jméno', 'propose_company_details', 'IČO firmy doplníš z registru', 'search_business_register', 'name_person')
        ->and($blocked)->not->toContain(ProposeDecision::PENDING)
        ->and($draftsBefore)->toHaveCount(1)
        ->and($raised)->toBe(($this->pending)(1900000))
        ->and(array_column(($this->cards)(), 'status'))->toBe(['pending'])
        ->and(($this->drafts)())->toBe($draftsBefore);
});

it('přepsaný koncept: Bára dostane položky, které z něj zmizely', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)([]);

    [$result] = ($this->call)(['lines' => [$this->lines[1]]]);

    expect($result)->toBe([($this->pending)(1200000, CommandCards::REPLACED.' ').sprintf(ReplacedLines::SAID, 'Pokládka vinylu, 20 m² × 350 Kč').$this->rewritten, false])
        ->and(array_column(($this->drafts)(), 'lines'))->toBe([[['said', false]]]);
});

it('přepsaný koncept, který vystavit nejde: Bára dostane důvod i položky, které zmizely', function () {
    ($this->call)([]);

    [[$result, $error]] = ($this->call)(['lines' => [$this->lines[1]]]);

    expect([$result, $error])->toBe([sprintf(InvoiceCards::NOT_ISSUABLE, '12 000 Kč', 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti. '.InvoiceCards::REMEDIES[PaymentTerms::BANK_ACCOUNT_REQUIRED]).sprintf(ReplacedLines::SAID, 'Pokládka vinylu, 20 m² × 350 Kč').$this->rewritten, false])
        ->and(($this->cards)())->toBe([]);
});

it('zmizení volné položky i jedné ze dvou položek stejného názvu se hlásí', function (array $before, array $after, string $said) {
    Issuing::bankAccount($this->scene->company);
    $free = fn (string $name, int $price) => ['name' => $name, 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => $price, 'price_list_item_id' => null, 'vat_code' => null];
    ($this->call)(['lines' => array_map(fn (array $line) => $free(...$line), $before)]);

    [[$text]] = ($this->call)(['lines' => array_map(fn (array $line) => $free(...$line), $after)]);

    expect($text)->toContain(sprintf(ReplacedLines::SAID, $said));
})->with([
    'volná položka nahrazená jinou' => [[['Práce', 12000], ['Doprava', 800]], [['Práce', 12000], ['Materiál', 500]], 'Doprava, 1 paušál × 800 Kč'],
    'dvě etapy stejného názvu' => [[['Práce', 12000], ['Práce', 9000]], [['Práce', 12000]], 'Práce, 1 paušál × 9 000 Kč'],
]);

it('upravená cena téže položky není zmizení', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)([]);
    $this->lines[0]['unit_price'] = 400;

    [$result] = ($this->call)([]);

    expect($result)->toBe([($this->pending)(2000000, CommandCards::REPLACED.' ').sprintf(ChangedLines::SAID, '1 „Pokládka vinylu“ changed (unit_price, origin)'), false]);
});

it('job_id jako adresa záznamu jobs/… určí zakázku i vedle jména', function () {
    Issuing::bankAccount($this->scene->company);
    Jobs::create($this->scene->company, $this->customer, 'Plot');

    [$result] = ($this->call)(['job_id' => "jobs/{$this->job}"]);

    expect($result)->toBe([($this->pending)(1900000), false])
        ->and(array_column(($this->drafts)(), 'job'))->toBe([$this->job]);
});

it('neplatné job_id vedle jména nevezme zakázku podle jména', function () {
    Issuing::bankAccount($this->scene->company);

    [$result] = ($this->call)(['job_id' => 'Koupelna Nováková']);

    expect($result)->toBe([InvoiceJob::NO_JOB, true])
        ->and(($this->drafts)())->toBe([]);
});

it('zákazník jen se zrušenou a ztracenou zakázkou: nabídka je nabídne', function () {
    ($this->setStatus)($this->job, 'cancelled', 'customer_cancelled');
    ($this->setStatus)(Jobs::create($this->scene->company, $this->customer, 'Plot'), 'lost', 'price');

    [[$text, $error]] = ($this->call)([]);
    $body = json_decode(explode("\n\n", $text)[0], true)['body'];

    expect($error)->toBeFalse()
        ->and(array_column($body['recent_jobs'], 'title'))->toBe(['Plot', 'Koupelna Nováková'])
        ->and($body['all_jobs'])->toBe(2)
        ->and(($this->drafts)())->toBe([]);
});

it('víc čekajících konceptů zakázky: použije se nejstarší', function () {
    Issuing::bankAccount($this->scene->company);
    DocumentDrafts::create($this->scene->company, job: $this->job);
    DocumentDrafts::create($this->scene->company, job: $this->job);

    ($this->call)([]);

    expect(array_column(($this->drafts)(), 'version'))->toBe([2, 1]);
});

it('řečená cena u položky ceníku platí; rovná ceníku je cena ceníku', function (int $price, int $payable, string $origin) {
    Issuing::bankAccount($this->scene->company);
    $this->lines[0]['unit_price'] = $price;

    [$result] = ($this->call)([]);

    expect($result)->toBe([($this->pending)($payable), false])
        ->and(($this->drafts)()[0]['lines'][0])->toBe([$origin, false]);
})->with([
    'jiná než v ceníku' => [400, 2000000, 'said'],
    'rovná ceníku' => [350, 1900000, 'price_list'],
]);

it('plátce: řečená sazba u položky ceníku přebije sazbu ceníku', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    PriceList::vatPayer($company, true);
    $item = (string) PriceList::add($company, 'Lišty', 'metre', 10000, 'standard')->data['item_id'];
    PriceList::confirm($company, $item);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z čtení ceníku, test ten krok vynechává');

    ($this->call)(['lines' => [['name' => 'Lišty', 'quantity' => '10', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => 'reduced']]]);

    expect(($this->vats)())->toBe(['reduced']);
});

it('neplátce: sazbu od modelu kód zahodí', function () {
    Issuing::bankAccount($this->scene->company);

    [$result] = ($this->call)(['lines' => [[...$this->lines[1], 'vat_code' => 'standard']]]);

    expect($result)->toBe([($this->pending)(1200000), false])
        ->and(($this->vats)())->toBe([null]);
});

it('zakázka s fakturou zrušenou dobropisem: Bára dostane čistý součet a počet vystavených faktur', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    $invoice = DocumentDrafts::create($company, job: $this->job);
    Issuing::issue($company, [Issuing::freeRow()], $invoice);
    expect(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '2')], -280000)->ok())->toBeTrue();

    [$result] = ($this->call)([]);

    expect($result)->toBe([($this->pending)(1900000).sprintf(JobInvoiced::SAID, 'Koupelna Nováková', '0 Kč', 1).sprintf(SaidPaymentTerms::FROM_LAST_INVOICE, 'due_days 14, payment_method cash'), false]);
});
