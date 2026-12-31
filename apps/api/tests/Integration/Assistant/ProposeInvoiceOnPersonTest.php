<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ProposeInvoice\AgreedPaymentTerms;
use App\Domain\Assistant\Tools\ProposeInvoice\ChangedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\InvoiceDraftText;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rules;

/*
 * Faktura z věty řemeslníka na člověka bez zakázky (#1880, story #1659, ADR 0002) přes šev tahu s fake modelem. Že model
 * z řeči pozná, že faktura k žádné zakázce nepatří (`without_job`), měří eval; kód jen plní, co model řekne (ADR 0041).
 * Firma je neplátce s účtem a údaji pro doklady; Eva Malá žádnou zakázku nemá a píše SMS, Jan Novák má jednu (Koupelna Nováková),
 * nenapsal, ale má zapsané číslo: karta mu fakturu pošle SMS na zapsaný kontakt (#1921).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Vystav Evě Malé fakturu na 2 000 za zaměření“ (zakázku nemá) | koncept na člověka, karta s kanálem SMS jako u zakázky (#1907); Bára dostane, že po souhlasu odkaz odejde |
 * | Novák má zakázku, nic neupřesní | faktura k zakázce jako dnes (`ProposeInvoiceToolTest`) |
 * | Novák, „k žádné zakázce to nepatří“ (`without_job: true`) | koncept na Nováka bez zakázky; čekající koncept jeho zakázky se nepoužije ani nezmění |
 * | `without_job: true` s `job_id` | nic se nezaloží, Bára dostane, ať pošle job_id null |
 * | `without_job: true` bez zákazníka | nic se nezaloží, Bára dostane, ať pošle zákazníka |
 * | Novák s víc zakázkami, `without_job: true` | koncept na Nováka bez zakázky, bez otázky na zakázku |
 * | Novákovi čeká faktura bez zakázky, další úprava bez `without_job` a bez `job_id` | nic se nezaloží ani nezmění, Bára dostane radu (review #1906 S1) |
 * | totéž s výslovným `job_id` | nový koncept u zakázky, faktura bez zakázky dál čeká |
 * | totéž s `without_job: true` | upraví se faktura bez zakázky, čeká jedna karta |
 * | Eva řekla „nepište mi“ | karta bez kanálu, důvod `customer_refused` jako u zakázky |
 * | schválení větou (`answer_card`) | žádost o podpis, po podpisu vystavená faktura na Evu a odkaz na ni odchází SMS |
 * | druhá faktura Evě | použije se čekající koncept na ni, nová karta nahradí starou |
 * | Eva už má vystavenou fakturu | věta o vyfakturovaném na zakázce není |
 * | souhlas s podpisem na kartě | faktura vystavená na Evu, PDF se renderuje; zpráva s odkazem do portálu na Evu (bez zakázky); věta souhlasu „Odkaz na ni odchází zákazníkovi SMS.“ |
 * | dohoda u Evy, podmínky neřekl | nic se nezapíše, Bára dostane dohody zákazníka |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Pondělí dopoledne na hodinách PHP i databáze: zpráva zákazníkovi odchází hned, ne až ráno (věta souhlasu „Odkaz na ni odchází…“);
    // odchozí fronta bere čas z `app_clock()`, takže holé `travelTo` v noci nestačí (tiché hodiny).
    Outbound::at('2026-11-09 10:00');
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    $this->novak = Jobs::load($company, $this->job)->customer_person_id;
    $this->eva = People::create($company, 'Eva Malá', '777000111');
    // Eva píše SMS: má místnost, kudy jí fakturu poslat.
    Proposals::room($company, '+420777000111');
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $this->lines = [['name' => 'Zaměření', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 2000, 'price_list_item_id' => null, 'vat_code' => null]];
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->call = function (array $input): array {
        $call = ['invoice_id' => null, 'version' => null, 'job_id' => null, 'name' => 'Eva Malá', 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
        $model = FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, $call, id: 'call_person_invoice'), Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Vystav fakturu na 2 000 za zaměření.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        $result = ReplyTurns::results($model)[0];

        return [InvoiceDraftText::of($result[0]), $result[1]];
    };
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()->all());
    // Koncepty faktur firmy: komu patří a verze.
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Document $draft) => ['job' => $draft->job_id, 'person' => $draft->person_id, 'version' => $draft->version])->all());
    $this->pending = fn (int $payable, string $more = '', string $after = '', ?string $sends = null): string => ProposeDecision::PENDING.' '.$more.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of($payable), $sends ?? sprintf(InvoiceCards::SENDS, 'SMS')).$after;
    // Čekající karty faktur: koncept a splatnost.
    $this->waiting = fn (): array => array_values(array_map(fn (Proposal $card) => [$card->payload['command']['input']['document_id'], $card->payload['command']['input']['due_days']], array_filter(($this->cards)(), fn (Proposal $card) => $card->status->value === 'pending')));
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('zákazník bez zakázky: koncept na člověka a karta, která fakturu po souhlasu vystaví a pošle SMS', function () {
    $result = ($this->call)([]);
    [$card] = ($this->cards)();
    $input = $card->payload['command']['input'];

    expect($result)->toBe([($this->pending)(200000), false])
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->eva, 'version' => 2]])
        ->and([$input['channel'], $input['preview']['unsent'], $input['preview']['buyer']['person_id']])->toBe(['sms', null, $this->eva])
        ->and($card->payload['text'])->toBe('Vystavit fakturu na 2 000 Kč (Eva Malá) a poslat ji zákazníkovi SMS?');
});

it('„k žádné zakázce to nepatří“: koncept na zákazníka bez zakázky, koncept jeho zakázky se nepoužije', function () {
    $jobDraft = DocumentDrafts::create($this->scene->company, job: $this->job);

    $result = ($this->call)(['name' => 'Jan Novák', 'without_job' => true]);

    // Bára dostane jednou větou, že faktura k zakázce dál čeká (review #1906 S1).
    expect($result)->toBe([($this->pending)(200000, after: sprintf(InvoiceJob::JOB_DRAFT_WAITS, '„Koupelna Nováková“')), false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'person' => null, 'version' => 1], ['job' => null, 'person' => $this->novak, 'version' => 2]])
        ->and(($this->cards)()[0]->payload['command']['input']['document_id'])->not->toBe($jobDraft);
});

it('without_job s job_id: nic se nezaloží a Bára dostane, ať pošle job_id null', function () {
    $result = ($this->call)(['job_id' => $this->job, 'name' => null, 'without_job' => true]);

    expect($result)->toBe([InvoiceJob::JOB_AND_WITHOUT_JOB, true])
        ->and(($this->drafts)())->toBe([])
        ->and(($this->cards)())->toBe([]);
});

it('druhá faktura témuž člověku použije čekající koncept na něj a nová karta nahradí starou', function () {
    ($this->call)([]);
    $this->lines[0]['unit_price'] = 2500;

    $result = ($this->call)([]);

    expect($result)->toBe([($this->pending)(250000, CommandCards::REPLACED.' ', sprintf(ChangedLines::SAID, '1 „Zaměření“ changed (unit_price)')), false])
        ->and(array_map(fn (Proposal $card) => [$card->status->value, $card->payload['command']['input']['payable']], ($this->cards)()))->toBe([['withdrawn', 200000], ['pending', 250000]])
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->eva, 'version' => 3]]);
});

it('člověk s vystavenou fakturou bez zakázky: věta o vyfakturovaném na zakázce není', function () {
    $company = $this->scene->company;
    $issued = CompanyActions::string(CompanyActions::run($company, CreateDocumentDraft::forPerson($this->eva, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept na člověka nevznikl.');
    Issuing::issue($company, [Issuing::freeRow()], $issued);

    // Podmínky řečené, ať výsledek nemá větu o poslední faktuře (`ProposeInvoiceTermsTest`).
    expect(($this->call)(['due_days' => 14, 'payment_method' => 'cashless']))->toBe([($this->pending)(200000), false]);
});

it('souhlas s podpisem na kartě: faktura na člověka se vystaví, renderuje a odkaz na ni odchází SMS', function () {
    Queue::fake([RenderDocumentPdf::class]);
    ($this->call)([]);
    [$card] = ($this->cards)();

    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, Issuing::SIGNED));
    Turns::drainEvents();
    $invoice = CompanyContext::run($this->scene->company->id, fn () => Document::query()->sole());
    $spoken = CompanyContext::run($this->scene->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card->id)));

    expect([$invoice->state, $invoice->job_id, $invoice->person_id])->toBe([Document::ISSUED, null, $this->eva])
        ->and(array_map(fn (RenderDocumentPdf $job) => $job->documentId, Queue::pushed(RenderDocumentPdf::class)->all()))->toBe([$invoice->id])
        ->and($spoken)->toStartWith('Schváleno, je to hotové. Faktura ')
        ->and($spoken)->toEndWith(' Odkaz na ni odchází zákazníkovi SMS.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('portal_links')->get(['job_id', 'person_id'])->map(fn ($link) => [$link->job_id, $link->person_id])->all()))->toBe([[null, $this->eva]]);
});

it('dohoda u člověka bez zakázky a podmínky neřekl: nic se nezapíše, Bára dostane dohody', function () {
    Rules::id(Rules::agree($this->scene->company, 'free', 'person', $this->eva, 'Eva platí vždycky hotově.'));

    [$text, $error] = ($this->call)([]);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(sprintf(AgreedPaymentTerms::FROM_AGREEMENTS, 'due_days 14, payment_method cashless')."\n\n".DossierAgreements::HEADING)
        ->and($text)->toContain('Eva platí vždycky hotově.')
        ->and(($this->drafts)())->toBe([])
        ->and(($this->cards)())->toBe([]);
});

it('without_job bez zákazníka: nic se nezaloží a Bára dostane, ať pošle zákazníka', function () {
    expect(($this->call)(['name' => null, 'without_job' => true]))->toBe([InvoiceJob::NO_CUSTOMER, true])
        ->and(($this->drafts)())->toBe([])
        ->and(($this->cards)())->toBe([]);
});

it('Novák s víc zakázkami a „k žádné zakázce to nepatří“: koncept na Nováka bez otázky na zakázku', function () {
    Jobs::create($this->scene->company, $this->novak, 'Půda');

    expect(($this->call)(['name' => 'Jan Novák', 'without_job' => true]))->toBe([($this->pending)(200000), false])
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->novak, 'version' => 2]]);
});

it('Novákovi čeká faktura bez zakázky a další úprava bez without_job i job_id: nic se nezaloží ani nezmění', function (bool $withLines) {
    ($this->call)(['name' => 'Jan Novák', 'without_job' => true]);
    $before = [($this->drafts)(), ($this->waiting)()];

    $result = ($this->call)(['name' => 'Jan Novák', 'lines' => $withLines ? $this->lines : null, 'due_days' => 30]);

    expect($result)->toBe([InvoiceJob::PERSON_DRAFT_WAITING, true])
        ->and([($this->drafts)(), ($this->waiting)()])->toBe($before)
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->novak, 'version' => 2]])
        ->and(($this->cards)())->toHaveCount(1);
})->with(['jen splatnost' => [false], 's položkami' => [true]]);

it('Novákovi čeká faktura bez zakázky a další volání s job_id: nový koncept u zakázky, faktura bez zakázky dál čeká', function () {
    ($this->call)(['name' => 'Jan Novák', 'without_job' => true]);
    [[$personDraft]] = ($this->waiting)();

    [, $error] = ($this->call)(['job_id' => $this->job, 'name' => null]);

    expect($error)->toBeFalse()
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->novak, 'version' => 2], ['job' => $this->job, 'person' => null, 'version' => 2]])
        ->and(array_column(($this->waiting)(), 0))->toHaveCount(2)
        ->and(array_column(($this->waiting)(), 0)[0])->toBe($personDraft);
});

it('Novákovi čeká faktura bez zakázky a úprava s without_job true: upraví se ona a čeká jedna karta', function () {
    ($this->call)(['name' => 'Jan Novák', 'without_job' => true]);
    [[$personDraft]] = ($this->waiting)();

    [, $error] = ($this->call)(['name' => 'Jan Novák', 'without_job' => true, 'lines' => null, 'due_days' => 30]);

    expect($error)->toBeFalse()
        ->and(($this->drafts)())->toBe([['job' => null, 'person' => $this->novak, 'version' => 2]])
        ->and(($this->waiting)())->toBe([[$personDraft, 30]])
        ->and(($this->cards)())->toHaveCount(2);
});

it('Eva řekla „nepište mi“: karta bez kanálu s důvodem jako u zakázky', function () {
    CompanyActions::run($this->scene->company, new RunStatement('update persons set contact_refused = true where id = ?', [$this->eva]));

    $result = ($this->call)([]);
    [$card] = ($this->cards)();

    expect($result)->toBe([($this->pending)(200000, sends: InvoiceCards::REFUSED), false])
        ->and([$card->payload['command']['input']['channel'], $card->payload['command']['input']['preview']['unsent']])->toBe([null, PortalMessageOutcome::CUSTOMER_REFUSED]);
});

it('schválení karty bez zakázky větou: žádost o podpis, po podpisu faktura na Evu vystavená a odkaz odchází', function () {
    Queue::fake([RenderDocumentPdf::class]);
    ($this->call)([]);
    [$card] = ($this->cards)();

    $results = SentenceAnswers::turn($this, $this->scene, 'Jo, vystav ji.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card->id, 'said' => 'Jo, vystav ji', 'answer' => SendAt::now($this->scene->company, $card->id)], id: 'call_approve'));
    expect($results)->toBe([[AnswerCardTool::SIGNATURE_REQUESTED, false]])
        ->and(Proposals::load($this->scene->company, $card->id)->status->value)->toBe('pending');

    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, Issuing::SIGNED));
    Turns::drainEvents();
    $invoice = CompanyContext::run($this->scene->company->id, fn () => Document::query()->sole());

    expect([$invoice->state, $invoice->job_id, $invoice->person_id])->toBe([Document::ISSUED, null, $this->eva])
        ->and(InvoiceMessages::portalLinks($this->scene->company))->toBe(1);
});
