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
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\JobInvoiced;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;

/*
 * Faktura z věty řemeslníka (#1506) přes šev tahu s fake modelem: Bára zavolá `propose_invoice` se zakázkou nebo
 * zákazníkem a položkami; kód založí nebo použije koncept faktury, zapíše položky a založí kartu „Vystavit a poslat“
 * (#1160). Že model z věty pozná zakázku, položky a jednotky, měří eval. Firma je neplátce s účtem a údaji pro doklady,
 * zákazník Jan Novák má jednu otevřenou zakázku (Koupelna Nováková); ceník má potvrzenou pokládku vinylu za 350 Kč/m².
 * Stav zakázky ani předchozí faktury výběr neomezují (zakladatel 27. 11. 2026, UC-11 až UC-15 story #51).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | podle jména, jedna otevřená zakázka: vinyl z ceníku 20 m² a práce paušálem 12 000 Kč | koncept se dvěma řádky, karta, Bára dostane částku 19 000 Kč z kódu |
 * | podle jména, jediná zakázka je hotová | vezme se bez ptání, karta |
 * | podle ID hotová / zrušená / ztracená zakázka | koncept a karta, stav nerozhoduje |
 * | zakázka s vystavenou fakturou (i hotová) | další koncept a karta bez otázky; Bára dostane jednou větou součet a počet vystavených faktur |
 * | zákazník má víc zakázek | nic se nezaloží; nabídka otevřených a nejvýš 3 naposledy dokončených, počet všech; Bára se zeptá |
 * | zákazník nemá žádnou zakázku | nic se nezaloží, Bára dostane, že fakturu bez zakázky zatím neumí (#1659) |
 * | čekající koncept téže zakázky | použije se, nová karta nahradí starou |
 * | plátce, volná položka bez sazby | řádek s odhadem sazby, karta s důvodem; Bára má se doptat a pak kartu obnovit |
 * | firma bez účtu, pak účet doplněn a táž věta znovu | 1. karta s důvodem a pokynem obnovit; 2. nová karta bez důvodu nahradí starou, verze konceptu se neposune; 3. beze změny nic nového |
 * | volná položka bez jednotky / bez ceny, neznámá položka ceníku, jiná jednotka ceníku, nulové množství | nic se nezaloží, Bára dostane důvod s číslem položky |
 * | cizí firma: zakázka podle ID, zákazník podle jména | nic nevidí, nic nezmění |
 * | obnovený tah | druhá karta ani koncept nevznikne, tatáž částka |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    $this->job = DocumentDrafts::job($company);
    $this->customer = Jobs::load($company, $this->job)->customer_person_id;
    PriceList::acceptSignatures();
    $this->vinyl = PriceList::confirmedItem($company);
    $this->lines = [
        ['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $this->vinyl, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    // Řemeslník napíše větu a Bára zavolá nástroj s každým vstupem; vrátí výsledky nástroje [text, chyba].
    $this->call = function (array ...$inputs): array {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(ProposeInvoiceTool::NAME, ['job_id' => null, 'name' => 'Jan Novák', 'person_id' => null, 'lines' => $this->lines, ...$input], id: "call_invoice_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj podlahu.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['status' => $card->status, 'input' => json_decode($card->payload, true)['command']['input']])->all());
    // Koncepty faktur firmy: verze a položky (původ, odhad sazby).
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Document $draft) => ['job' => $draft->job_id, 'version' => $draft->version, 'lines' => DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')->get(['origin', 'vat_estimated'])->map(fn (object $line) => [$line->origin, $line->vat_estimated])->all()])->all());
    // Stav zakázky přímo v tabulce: přechody stavů zkouší testy zakázek, tady jde jen o výběr.
    $this->setStatus = fn (string $job, string $status, ?string $reason = null) => CompanyActions::run($company, new RunStatement('update jobs set status = ?, close_reason = ? where id = ?', [$status, $reason, $job]));
    $this->pending = fn (int $payable, string $more = ''): string => ProposeDecision::PENDING.' '.$more.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of($payable), '');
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

    expect($result)->toBe([($this->pending)(1900000).sprintf(JobInvoiced::SAID, 'Koupelna Nováková', '5 800 Kč', 2), false])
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

it('zákazník bez zakázky: nic se nezaloží a Bára dostane, že fakturu bez zakázky zatím neumí', function () {
    People::create($this->scene->company, 'Eva Malá', '777000111');

    [$result] = ($this->call)(['name' => 'Eva Malá']);

    expect($result)->toBe([sprintf(InvoiceJob::NO_JOB_FOR_CUSTOMER, 'Eva Malá'), true])
        ->and(($this->cards)())->toBe([])
        ->and(($this->drafts)())->toBe([]);
});

it('čekající koncept téže zakázky se použije a nová karta nahradí starou', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)([]);
    $this->lines[1]['unit_price'] = 1500000;

    [$result] = ($this->call)(['job_id' => $this->job, 'name' => null]);

    expect($result)->toBe([($this->pending)(2200000, CommandCards::REPLACED.' '), false])
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['payable']], ($this->cards)()))->toBe([['withdrawn', 1900000], ['pending', 2200000]])
        ->and(array_column(($this->drafts)(), 'version'))->toBe([3]);
});

it('plátce s volnou položkou bez sazby: řádek s odhadem, karta s důvodem a Bára se má doptat a kartu obnovit', function () {
    Issuing::bankAccount($this->scene->company);
    PriceList::vatPayer($this->scene->company, true);

    [[$text, $error]] = ($this->call)(['lines' => [$this->lines[1]]]);
    [$card] = ($this->cards)();

    expect($error)->toBeFalse()
        ->and($text)->toContain(sprintf(InvoiceCards::BLOCKED, $card['input']['preview']['blockers'][0]['reason']))
        ->and($text)->toEndWith(ProposeInvoiceTool::REFRESH)
        ->and($card['input']['preview']['blockers'][0]['code'])->toBe('document_incomplete')
        ->and(($this->drafts)()[0]['lines'])->toBe([['said', true]]);
});

it('po doplnění účtu založí táž věta novou kartu bez důvodu, která starou nahradí; beze změny nic nového', function () {
    [[$first]] = ($this->call)([]);
    Issuing::bankAccount($this->scene->company);

    [[$second]] = ($this->call)([]);
    [[$third]] = ($this->call)([]);

    expect($first)->toEndWith(ProposeInvoiceTool::REFRESH)
        ->and($second)->toBe(($this->pending)(1900000, CommandCards::REPLACED.' '))
        ->and($third)->toBe(ProposeDecision::PENDING)
        ->and(array_map(fn (array $card) => [$card['status'], $card['input']['preview']['blockers']], ($this->cards)()))->toBe([['withdrawn', [['code' => 'bank_account_required', 'reason' => 'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.']]], ['pending', []]])
        ->and(array_column(($this->drafts)(), 'version'))->toBe([2]);
});

it('neplatná položka koncept ani kartu nezaloží a Bára dostane důvod s číslem položky', function (Closure $line, string $said) {
    Issuing::bankAccount($this->scene->company);

    [[$text, $error]] = ($this->call)(['lines' => [$this->lines[1], $line($this)]]);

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
]);

it('cizí firma: zakázku ani zákazníka nevidí a nic nezmění', function (Closure $input, array $said) {
    $other = Companies::create('Svoboda');
    $foreign = Jobs::create($other, People::create($other, 'Petr Dvořák', '777000222'));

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
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_restored', ProposeInvoiceTool::NAME, (string) json_encode(['job_id' => $this->job, 'name' => null, 'person_id' => null, 'lines' => $this->lines]));
    $direct = function () use ($call, $run): ToolOutcome {
        $outcome = app(ProposeInvoiceTool::class)->run($call, $run);
        Turns::drainEvents();

        return $outcome;
    };

    $first = $direct();
    $again = $direct();

    expect([$again->text, $again->proposalId])->toBe([$first->text, $first->proposalId])
        ->and($first->text)->toBe(($this->pending)(1900000))
        ->and(count(($this->cards)()))->toBe(1)
        ->and(count(($this->drafts)()))->toBe(1);
});
