<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteTarget;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversalTarget;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\SearchBusinessRegister\SearchBusinessRegisterTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\Businesses;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\People;

/*
 * Paměť nástrojů u peněz (#1665, rodič #1492): co nástroj peněz vrátil v dřívější zprávě (výpis plateb, údaje
 * z registru, položky faktury, doklady k úhradě), Bára ve druhé zprávě použije rovnou, bez nového čtení. Odvozený
 * fake: odpověď druhého tahu je funkce, která id a údaje vyčte z bloku paměti v promptu ({@see ToolMemories::remembered()});
 * bez paměti test spadne. Pravdu drží kód při zápisu: id z paměti se ověří proti databázi a částku karty skládá kód.
 * „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy, druhá zpráva přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výpis plateb, pak „ta pětistovka“ | `reverse_payment` s `payment_id` i `job_id` z paměti, karta storna té platby, bez nového výpisu; výsledek nese text karty |
 * | registr firem vrátí IČO, DIČ a adresu, Bára se zeptá, pak „jo“ | karta fakturačních údajů nese IČO, DIČ a adresu z registru |
 * | dobropis: výpis položek, pak oprava ve druhé zprávě | `propose_credit_note` s opravou z výpisu, bez nového volání s corrections null; částku složí kód |
 * | platba po `WHICH` (výběr dokladu) | `record_payment` s `job_id` a číslem dokladu z paměti, karta k tomu dokladu |
 * | `payment_id` z paměti mezitím stornovaná | instruktivní chyba s aktuálním výpisem plateb, karta nevznikne, tah pokračuje |
 * | id z paměti jako `job_id`, které zakázka není | chyba jmenuje `search_records`, nic nevznikne, tah pokračuje |
 * | součty a částky | z paměti se nepřehrávají (`get_total`, `ToolMemoryInputOnlyTest`); tady částku karty skládá kód |
 * | karta platby založená v dřívější zprávě | v paměti jen vstup volání se značkou, ne text karty se zbytkem (#1685, review #1695 L1) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v první zprávě ji Bára má z hledání, test ten krok vynechává');
    Turns::drainEvents();

    $this->invoice = function (int $payable): string {
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        $result = CompanyActions::run($this->scene->company, new IssueDocumentContent($id, lumpSum: $payable));
        expect($result->ok())->toBeTrue((string) $result->reason);

        return $id;
    };
    $this->pay = function (string $document, int $amount): string {
        $result = CompanyActions::run($this->scene->company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId));
        expect($result->ok())->toBeTrue((string) $result->reason);

        return (string) $result->data['payment_id'];
    };
    $this->cards = fn (string $command): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$command])->where('status', 'pending')->orderBy('created_at')->get()
        ->map(fn (object $card) => json_decode($card->payload, true)['command']['input'])->all());
    // Dvě platby na dvou dokladech zakázky a výpis plateb v první zprávě; vrátí [tisícovka, pětistovka].
    $this->twoPayments = function (): array {
        $payments = [($this->pay)(($this->invoice)(237500), 100000), ($this->pay)(($this->invoice)(120000), 50000)];
        ToolMemories::say($this->scene, 'Horák nezaplatil, spletl jsem se.', Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'payment_id' => null]));
        TimeTravel::to($this, '2026-11-23 10:04');

        return $payments;
    };
    // `reverse_payment` s platbou na `$amount` haléřů a zakázkou z výpisu `WHICH` v bloku paměti.
    $this->reverseFromMemory = fn (int $amount) => function (Prompt $prompt) use ($amount): Reply {
        $remembered = ToolMemories::remembered($prompt, ReversePaymentTool::NAME);
        preg_match('~([0-9a-f-]{36}): '.preg_quote(SpokenAmount::of($amount), '~').' zaplaceno~u', $remembered['result'], $payment);

        return Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $remembered['input']['job_id'], 'document_number' => null, 'payment_id' => $payment[1] ?? 'nevim']);
    };
});

afterEach(fn () => Turns::repairInserts());

it('výpis plateb, pak „ta pětistovka“: reverse_payment s payment_id i job_id z paměti, karta storna té platby', function () {
    [, $fiveHundred] = ($this->twoPayments)();

    $model = ToolMemories::say($this->scene, 'Ta pětistovka.', ($this->reverseFromMemory)(50000));

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ProposeDecision::PENDING)->toContain('Stornovat platbu 500 Kč')
        ->and(($this->cards)(ReversePaymentCommand::NAME))->toBe([['payment_id' => $fiveHundred]]);
});

it('payment_id z paměti je mezitím stornovaná: chyba s aktuálním výpisem, karta nevznikne, tah pokračuje', function () {
    [$thousand, $fiveHundred] = ($this->twoPayments)();
    expect(CompanyActions::run($this->scene->company, new ReversePayment($fiveHundred), actor: $this->scene->tradesman())->ok())->toBeTrue();

    $model = ToolMemories::say($this->scene, 'Ta pětistovka.', ($this->reverseFromMemory)(50000));

    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeTrue()
        ->and($text)->toStartWith(explode('%s', sprintf(ReversalTarget::GONE, $fiveHundred, '%s'))[0])
        ->and(explode('Platné platby: ', $text)[1])->toContain($thousand)->not->toContain($fiveHundred)
        ->and(($this->cards)(ReversePaymentCommand::NAME))->toBe([])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))->toHaveCount(2);
});

it('id z paměti jako job_id, které zakázka není: chyba jmenuje search_records, nic nevznikne, tah pokračuje', function () {
    ($this->twoPayments)();

    $model = ToolMemories::say($this->scene, 'Ta pětistovka.', function (Prompt $prompt): Reply {
        preg_match('~([0-9a-f-]{36}): ~', ToolMemories::remembered($prompt, ReversePaymentTool::NAME)['result'], $payment);

        return Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $payment[1] ?? 'nevim', 'document_number' => null, 'payment_id' => null]);
    });

    expect(ReplyTurns::results($model)[0])->toBe([ReversalTarget::NO_JOB, true])
        ->and(ReversalTarget::NO_JOB)->toContain('search_records')
        ->and(PaymentTarget::NO_JOB)->toContain('search_records')
        ->and(CreditNoteTarget::NO_JOB)->toContain('search_records')
        ->and(($this->cards)(ReversePaymentCommand::NAME))->toBe([])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))->toHaveCount(2);
});

it('registr vrátí IČO, DIČ a adresu, Bára se zeptá, pak „jo“: karta nese údaje z registru', function () {
    Businesses::fake()->add(Businesses::prague());
    $person = People::create($this->scene->company, 'Petra Horáková', '+420603444555');
    ToolMemories::say($this->scene, 'Horákovou fakturuj na IČO 08812349.', Reply::withToolCall(SearchBusinessRegisterTool::NAME, ['ico' => '08812349']));
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'Jo, to je ona.', function (Prompt $prompt): Reply {
        $found = json_decode(ToolMemories::remembered($prompt, SearchBusinessRegisterTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['businesses'][0];

        return Reply::withToolCall(ProposeBillingDetailsTool::NAME, ['name' => 'Petra Horáková', 'billing_name' => $found['name'], 'address' => $found['address'], 'ico' => $found['ico'], 'dic' => $found['dic']]);
    });

    // Text karty z uložené karty: výsledek nástroje nese tentýž řetězec.
    $cardText = fn (): string => CompanyContext::run($this->scene->company->id, fn () => json_decode((string) DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [SetPersonBillingDetailsCommand::NAME])->value('payload'), true)['text']);

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0])->toBe([CardInResults::said($cardText()), false])
        ->and($cardText())->toContain('Zapsat fakturační údaje? Komu: Petra Horáková')
        ->and(($this->cards)(SetPersonBillingDetailsCommand::NAME)[0] ?? [])->toMatchArray([
            'person_id' => $person, 'name' => 'Jan Zkušební', 'street' => 'Zkušební', 'building_number' => '1522/53a',
            'city' => 'Praha 6', 'postal_code' => '16200', 'country' => 'CZ', 'ico' => '08812349', 'dic' => 'CZ7801011234',
        ]);
});

it('dobropis: výpis položek, pak oprava ve druhé zprávě s číslem položky z paměti, bez nového výpisu', function () {
    $invoice = DocumentDrafts::create($this->scene->company, job: $this->job);
    GoldenDocuments::issue($this->scene->company, $invoice, CreditNotes::INVOICE);
    ToolMemories::say($this->scene, 'U Horáka jsem účtoval víc.', Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'corrections' => null, 'reason' => CreditNotes::REASON]));
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'O hodinu práce.', function (Prompt $prompt): Reply {
        $remembered = ToolMemories::remembered($prompt, ProposeCreditNoteTool::NAME);
        preg_match('~(\d+)\. Práce~u', $remembered['result'], $line);

        return Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $remembered['input']['job_id'], 'document_number' => null, 'corrections' => [['line' => (int) ($line[1] ?? 0), 'quantity' => '1', 'amount' => null, 'amount_vat' => null]], 'reason' => CreditNotes::REASON]);
    });

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ProposeDecision::PENDING)
        ->and(array_column(($this->cards)(IssueCreditNoteCommand::NAME), 'payable'))->toBe([-65000]);
});

it('platba po výběru dokladu: record_payment s job_id a číslem dokladu z paměti, karta k tomu dokladu', function () {
    ($this->invoice)(237500);
    $second = ($this->invoice)(180000);
    ToolMemories::say($this->scene, 'Horák zaplatil.', Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'amount' => null, 'another_instalment' => false]));
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = ToolMemories::say($this->scene, 'Tu menší.', function (Prompt $prompt): Reply {
        $remembered = ToolMemories::remembered($prompt, RecordPaymentTool::NAME);
        preg_match('~(\S+) \(zbývá '.preg_quote(SpokenAmount::of(180000), '~').'\)~u', $remembered['result'], $number);

        return Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $remembered['input']['job_id'], 'document_number' => $number[1] ?? 'nevim', 'amount' => null, 'another_instalment' => false]);
    });

    expect(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$second]);
});

it('karta platby z dřívější zprávy: blok paměti nese vstup record_payment, ne text karty se zbytkem (#1685)', function () {
    ($this->invoice)(237500);
    $first = ToolMemories::say($this->scene, 'Horák mi dal tisícovku.', Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'amount' => 1000, 'another_instalment' => false]));
    TimeTravel::to($this, '2026-11-23 10:04');

    $remembered = null;
    ToolMemories::say($this->scene, 'Kolik mi ještě dluží?', function (Prompt $prompt) use (&$remembered): Reply {
        $remembered = ToolMemories::remembered($prompt, RecordPaymentTool::NAME);

        return Reply::withText('Podívám se.');
    });

    $cardId = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RecordPaymentCommand::NAME])->value('id'));

    expect(ReplyTurns::results($first)[0][0])->toContain('Zbude zaplatit 1 375 Kč')
        ->and($remembered['input'])->toMatchArray(['job_id' => $this->job, 'amount' => 1000])
        ->and($remembered['result'])->toBe(ToolMemoryBlock::MARKER_INPUT_ONLY.' '.sprintf(ToolOutcome::CARD_ID, $cardId));
});
