<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Jobs\FinishedJobItems;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Tools\AssignDocumentToJob\AssignDocumentToJobTool;
use App\Domain\Assistant\Tools\DraftHandoverProtocol\HandoverSources;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobWorkBalance\JobWorkBalanceTool;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftTarget;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\RemindInvoice\RemindInvoiceTool;
use App\Domain\Assistant\Tools\ResendDocument\ResendDocumentTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversalTarget;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\RequestedInvoiceReminder;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\Jobs\JobAcceptedQuotes;
use App\Domain\Drawer\Records\Jobs\JobInvoiceDraft;
use App\Domain\Drawer\Records\OfferedRecords;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Finances\JobWorkBalance;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Jobs;
use Tests\Support\Quotes;

/*
 * Nástroje Báry nad doklady vymazaného zákazníka (#297) přes šev tahu s fake modelem: pracuje jen s dokladem, který
 * řemeslník jmenoval číslem, a jen pro dobropis a platbu. Vystavení dobropisu zkouší `ProposeCreditNoteAfterErasureTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | platba, storno nebo dobropis bez čísla dokladu, i když má zákazník doklad jediný | rada zeptat se na číslo, žádné číslo z dokladů, nic nevznikne |
 * | číslo, které mezi jeho doklady není | totéž |
 * | hledání číslem a pak platba s číslem | karta platby, jméno vymazaného nikde |
 * | storno platby s číslem dokladu | karta storna |
 * | poslat doklad znovu | karta nevznikne, na kontakt se Bára neptá |
 * | připomenout fakturu na pokyn (#53) | karta nevznikne, nic neodejde, na kontakt se Bára neptá |
 * | přiřadit doklad k zakázce | rada, nic se nezmění |
 * | dokončená zakázka vymazaného ve složce | nic, ani „bez dokladu“ |
 * | brána dohod u volání bez čísla | zákazníka dokladu zná dál (strop dohod platí pro něj) |
 * | číslo zaplaceného dokladu, nebo `payment_id` platby na jiném dokladu | rada bez čísel, zbytků a plateb jeho dalších dokladů |
 * | karta platby a storna | bez „od …“ a bez „člověk bez jména a kontaktu“: doklad určuje číslo |
 * | nová faktura k jeho zakázce | nevznikne ani koncept; výsledek řekne, co nejde a že jde faktura bez zakázky na nového zákazníka z nově zadaných údajů |
 * | `job_work_balance` u jeho zakázky | nic nespočítá a řekne, kolik dokladů v tom chybí; detail zakázky v aplikaci částky má dál |
 * | rozdělaný koncept faktury jeho zakázky (`invoice_id`, čtení zakázky) | výmaz ho smazal (#1570), Bára ho nenajde |
 * | koncept psaný pro předchozího zákazníka, který u jeho zakázky zůstal | Bára nedostane položky ani radu poslat ho znovu |
 * | podklady protokolu jeho zakázky | bez položek přijaté nabídky |
 * | upomínka k jeho nezaplacené faktuře | tah nad zakázkou se nespustí, složka fakturu nenese, nic nevznikne ani neodejde |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = DocumentDrafts::job($company);
    $this->person = CompanyContext::run($company->id, fn () => (string) Job::query()->findOrFail($this->job)->customer_person_id);
    $this->invoice = DocumentDrafts::create($company, job: $this->job);
    GoldenDocuments::issue($company, $this->invoice, CreditNotes::INVOICE);
    foreach ([$this->job, $this->person, $this->invoice] as $known) {
        BlindFake::knows($known, 'z přípravy testu; v rozhovoru ho Bára má z hledání číslem dokladu, test ten krok vynechává');
    }
    $this->asApp = Actor::tradesman($company->id, $this->scene->workerId);
    $this->called = 0;
    $this->erase = function (): void {
        expect(CompanyActions::run($this->scene->company, new ErasePerson($this->person), actor: $this->asApp)->ok())->toBeTrue();
        Turns::drainEvents();
    };
    // Řemeslník napíše větu a Bára zavolá nástroje po sobě; vrátí výsledky [text, chyba].
    $this->say = function (string $said, array ...$calls): array {
        // ID volání je jedinečné i přes víc tahů jednoho testu.
        $replies = array_map(fn (array $call) => Reply::withToolCall($call[0], $call[1], id: 'call_erased_'.(++$this->called)), $calls);
        $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command' is not null")->pluck('payload')->all());
    $this->payment = [RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'amount' => null, 'another_instalment' => false]];
    $this->reversal = [ReversePaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'payment_id' => null]];
    $this->credit = [ProposeCreditNoteTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'corrections' => null, 'reason' => CreditNotes::REASON]];
});

afterEach(fn () => Turns::repairInserts());

it('bez čísla dokladu nebo s cizím číslem Bára k dokladům vymazaného nic neudělá a čísla nedostane', function (string $tool, ?string $number) {
    ($this->erase)();
    [$name, $input] = $this->{$tool};

    expect(($this->say)('Vyřiď to u té staré zakázky.', [$name, [...$input, 'document_number' => $number]]))->toBe([[JobDocumentChoice::ERASED, true]])
        ->and(($this->cards)())->toBe([])
        // Brána dohod zákazníka dokladu zná i bez čísla: strop jeho dohod platí dál.
        ->and(JobDocumentChoice::customer(new ToolCall('call_gate', $name, json_encode([...$input, 'document_number' => $number], JSON_THROW_ON_ERROR)), Turns::first($this->scene->company)))->toBe($this->person);
})->with(['platba' => 'payment', 'storno' => 'reversal', 'dobropis' => 'credit'])->with(['bez čísla' => [null], 'neznámé číslo' => ['2026000099']]);

it('totéž přes person_id vymazaného', function () {
    ($this->erase)();

    expect(($this->say)('Zaplatil.', [RecordPaymentTool::NAME, [...$this->payment[1], 'job_id' => null, 'person_id' => $this->person]]))->toBe([[JobDocumentChoice::ERASED, true]]);
});

it('řemeslník řekne číslo: Bára doklad najde, navrhne platbu a jméno vymazaného nikde není', function () {
    ($this->erase)();

    [[$found], [$paid, $error]] = ($this->say)('Faktura 2026000001 je zaplacená.',
        [SearchRecordsTool::NAME, ['query' => '2026000001', 'kinds' => ['invoices']]],
        [$this->payment[0], [...$this->payment[1], 'document_number' => '2026000001']]);
    $cards = ($this->cards)();

    expect($found)->toContain($this->invoice)->not->toContain('Novák')
        ->and($error)->toBeFalse()
        ->and($paid)->toContain('k dokladu 2026000001')->not->toContain('Novák')
        ->and($cards)->toHaveCount(1)
        ->and($cards[0])->toContain(RecordPaymentCommand::NAME)->toContain($this->invoice)->not->toContain('Nov')
        ->and(json_decode($cards[0], true)['text'] ?? null)->toBe('Zapsat platbu 15 130 Kč k dokladu 2026000001? Doklad tím bude uhrazený.');
});

it('storno platby s číslem dokladu vymazaného: karta storna', function () {
    expect(CompanyActions::run($this->scene->company, new RecordManualPayment($this->invoice, 100000), actor: $this->asApp)->ok())->toBeTrue();
    ($this->erase)();

    [[, $error]] = ($this->say)('Platba k 2026000001 nepřišla.', [$this->reversal[0], [...$this->reversal[1], 'document_number' => '2026000001']]);
    $cards = ($this->cards)();

    $paidOn = CompanyContext::run($this->scene->company->id, fn () => CarbonImmutable::parse((string) DB::table('payments')->value('paid_on'))->format('j. n. Y'));

    expect($error)->toBeFalse()->and($cards)->toHaveCount(1)
        ->and($cards[0])->toContain(ReversePaymentCommand::NAME)->not->toContain('Nov')
        ->and(json_decode($cards[0], true)['text'] ?? null)->toBe("Stornovat platbu 1 000 Kč zaplacenou {$paidOn} (doklad 2026000001)? Doklad bude znovu k úhradě.");
});

it('doklad vymazaného znovu poslat nejde a na kontakt se Bára neptá', function () {
    ($this->erase)();

    expect(($this->say)('Pošli mu ji znovu.', [ResendDocumentTool::NAME, ['document_id' => $this->invoice]]))->toBe([[ResendDocumentTool::ERASED, false]])
        // Kde doklad je, platí pro fakturu i dobropis: seznam dokladů v aplikaci dobropisy neukazuje.
        ->and(ResendDocumentTool::ERASED)->toBe('Karta k opětovnému poslání dokladu nevznikla: zákazník má vymazané osobní údaje, takže mu doklad poslat nejde. '
            .'Řekni to řemeslníkovi; na kontakt ani jméno se neptej. Fakturu má v aplikaci v dokladech; PDF dobropisu otevře tady v rozhovoru u vyřízené karty.')
        ->and(($this->cards)())->toBe([]);
});

it('nezaplacenou fakturu vymazaného Bára nepřipomene a na kontakt se neptá (#53)', function () {
    ($this->erase)();

    expect(($this->say)('Připomeň mu tu fakturu.', [RemindInvoiceTool::NAME, ['document_id' => $this->invoice]]))->toBe([[sprintf(RequestedInvoiceReminder::REFUSED, RemindInvoiceTool::ERASED), true]])
        ->and(($this->cards)())->toBe([])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('doklad vymazaného Bára k zakázce nepřiřadí', function () {
    $second = Jobs::create($this->scene->company, $this->person, 'Koupelna');
    BlindFake::knows($second, 'druhá zakázka z přípravy testu');
    ($this->erase)();

    expect(($this->say)('Přiřaď ji ke koupelně.', [AssignDocumentToJobTool::NAME, ['job_id' => $second, 'document_number' => '2026000001']]))->toBe([[AssignDocumentToJobTool::ERASED, true]])
        ->and(DocumentDrafts::load($this->scene->company, $this->invoice)->job_id)->toBe($this->job);
});

it('dokončená zakázka vymazaného ve složce není, ani jako zakázka bez dokladu', function () {
    $company = $this->scene->company;
    expect(Jobs::run($company, new OverrideJobStatus($this->job, JobStatus::Completed, Jobs::load($company, $this->job)->version))->ok())->toBeTrue();
    $finished = fn (): ?array => Dossiers::of($company, CueSubject::JOB, $this->job)['open_items'][FinishedJobItems::NAME] ?? null;
    expect($finished())->toHaveCount(1);

    ($this->erase)();

    expect($finished())->toBeNull();
});

it('po zadání čísla Bára nevypíše další doklady ani platby téhož vymazaného', function () {
    $company = $this->scene->company;
    $second = DocumentDrafts::create($company, job: $this->job);
    GoldenDocuments::issue($company, $second, CreditNotes::INVOICE);
    expect(CompanyActions::run($company, new RecordManualPayment($this->invoice, null), actor: $this->asApp)->ok())->toBeTrue();
    $other = CompanyActions::string(CompanyActions::run($company, new RecordManualPayment($second, 100000), actor: $this->asApp)->data['payment_id'] ?? null, 'Platba se nezapsala.');
    BlindFake::knows($other, 'platba z přípravy testu; Bára ji má z dřívějšího výpisu plateb');
    ($this->erase)();

    [[$paid, $paidError], [$reversed, $reversedError]] = ($this->say)('Faktura 2026000001 je zaplacená a ta druhá platba nepřišla.',
        [$this->payment[0], [...$this->payment[1], 'document_number' => '2026000001']],
        [$this->reversal[0], [...$this->reversal[1], 'document_number' => '2026000001', 'payment_id' => $other]]);

    expect([$paid, $paidError])->toBe([PaymentTarget::PAID, true])
        ->and($reversedError)->toBeTrue()
        ->and($reversed)->toStartWith(ReversalTarget::NOT_REVERSED)->toContain('2026000001')->not->toContain('2026000002')
        ->and(($this->cards)())->toBe([]);
});

it('novou fakturu k zakázce vymazaného Bára nezaloží, neříká vyfakturovanou částku a neradí uložit jméno', function () {
    ($this->erase)();
    $lines = [['name' => 'Práce', 'quantity' => '2', 'unit' => 'hour', 'unit_price' => 650, 'price_list_item_id' => null, 'vat_code' => null]];
    $input = ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null];

    expect(($this->say)('Vyfakturuj mu ještě dvě hodiny.', [ProposeInvoiceTool::NAME, $input]))->toBe([[InvoiceJob::ERASED, true]])
        // Fakt, ne příkaz (zakladatel 24. 12. 2026): co nejde a jaká cesta je; bez částek a bez výzvy uložit jméno.
        ->and(InvoiceJob::ERASED)->toBe('Faktura nevznikla: zákazník má vymazané osobní údaje a nová faktura na něj ani k jeho zakázce vystavit nejde, doklad by neměl odběratele. '
            .'Vystavit jde faktura bez zakázky na nového zákazníka: toho založíš, až řemeslník zadá údaje odběratele znovu. '
            .'Údaje vymazaného sama nedohledáváš ani nedoplňuješ z toho, co víš z dřívějška.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('documents')->where('state', Document::DRAFT)->count()))->toBe(0)
        ->and(($this->cards)())->toBe([]);
});

it('zůstatek zakázky vymazaného Bára nespočítá a řekne, kolik dokladů v něm chybí; detail v aplikaci částky má dál', function () {
    $ask = fn (): array => ($this->say)('Kolik mi u té zakázky zbývá na práci?', [JobWorkBalanceTool::NAME, ['job_id' => $this->job]]);
    [[$before, $beforeError]] = $ask();
    ($this->erase)();

    expect($beforeError)->toBeFalse()->and($before)->toContain('15 130 Kč')
        ->and($ask())->toBe([[JobWorkBalanceTool::ERASED.sprintf(OfferedRecords::HIDDEN, 1), true]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => JobWorkBalance::of($this->asApp, $this->job)->spoken()['invoiced']))->toBe('15 130 Kč');
});

it('upomínka k faktuře vymazaného nevznikne: tah nad jeho zakázkou se nespustí a složka fakturu nenese', function () {
    $company = $this->scene->company;
    $closed = fn (): bool => CompanyContext::run($company->id, fn () => app(JobTurnSubject::class)->closedWithoutOpenDocuments($this->job));
    $open = fn (): array => array_column(Dossiers::of($company, CueSubject::JOB, $this->job, Appointments::at('2026-12-20 10:00'))['open_items'][DocumentItems::NAME] ?? [], 'document_id');
    expect($closed())->toBeFalse()->and($open())->toBe([$this->invoice]);

    ($this->erase)();
    InvoiceReminders::thought($company, $this->job, $this->invoice);
    Turns::drainEvents();

    expect($closed())->toBeTrue()->and($open())->toBe([])
        ->and(($this->cards)())->toBe([])
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'outbound')->count()))->toBe(0);
});

it('rozdělaný koncept faktury, vyfakturovanou částku ani položky přijaté nabídky zakázky vymazaného Bára nedostane', function () {
    $company = $this->scene->company;
    $draft = DocumentDrafts::create($company, job: $this->job);
    BlindFake::knows($draft, 'koncept z přípravy testu; Bára ho má z dřívějšího výsledku propose_invoice');
    $kept = DocumentDrafts::create($company);
    BlindFake::knows($kept, 'koncept předchozího zákazníka z přípravy testu; Bára ho má z dřívějšího výsledku propose_invoice');
    expect(CompanyActions::run($company, new ChangeJobCustomer((string) DocumentDrafts::load($company, $kept)->job_id, $this->person, 1))->ok())->toBeTrue();
    $quote = CompanyActions::string(CompanyActions::run($company, new CreateQuote($this->job, Quotes::content('Obklad koupelny')))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    Quotes::setState($company, $quote, Quote::ACCEPTED);
    $read = fn (): array => CompanyContext::run($company->id, fn () => [
        array_keys([...JobAcceptedQuotes::of(Job::query()->findOrFail($this->job), $this->asApp), ...JobInvoiceDraft::of(Job::query()->findOrFail($this->job), $this->asApp)]),
        array_key_exists('accepted_quote_lines', HandoverSources::of($this->job) ?? []),
    ]);
    expect($read())->toBe([['accepted_quotes', 'already_invoiced', 'invoice_draft'], true]);

    ($this->erase)();
    // Úprava se starou verzí by jinak vrátila položky konceptu a radu poslat ho znovu.
    $lines = [['name' => 'Práce', 'quantity' => '2', 'unit' => 'hour', 'unit_price' => 650, 'price_list_item_id' => null, 'vat_code' => null]];
    $input = ['invoice_id' => $draft, 'version' => 999, 'job_id' => null, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null];

    expect($read())->toBe([[], false])
        ->and(($this->say)('Co je v té rozdělané faktuře?', [ProposeInvoiceTool::NAME, $input], [ProposeInvoiceTool::NAME, [...$input, 'invoice_id' => $kept]]))->toBe([[InvoiceDraftTarget::NOT_FOUND, true], [InvoiceJob::ERASED, true]])
        ->and(($this->cards)())->toBe([]);
});
