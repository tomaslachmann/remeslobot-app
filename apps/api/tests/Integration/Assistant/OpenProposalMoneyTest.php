<?php

use App\Domain\Ai\Reply;
use App\Domain\Proposals\CardPreview\SpokenCardPreview;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ResendDocument\ResendDocumentCommand;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Commands\SetOverageCap\SetOverageCapCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Subscriptions;

/*
 * Příkaz čekající karty v podkladu tahu (`open_proposals[].payload.command.input`) nese částky v korunách a sazby
 * v procentech, ne haléře a setiny procenta: model je četl jako koruny (živá zkouška PR #2361: „762 300 Kč“ místo
 * 7 623 Kč). Uložená karta se nemění.
 *
 * | Karta | Uloženo | Model dostane |
 * |---|---|---|
 * | zápis platby | `amount: 100000` | „1 000 Kč“ |
 * | vystavení faktury | `payable: 280000`, náhled v haléřích | „2 800 Kč“, náhled v korunách, `vat_rate` místo `vat_rate_bp` |
 * | vystavení dobropisu | `payable: -50000`, oprava `amount: 50000` | „-500 Kč“, „500 Kč“ |
 * | odeslání nabídky, opětovné poslání dokladu | náhled v haléřích | náhled v korunách |
 * | změna ceny a úprava položky ceníku | `unit_price: 38000`, `45000` | „380 Kč“, „450 Kč“ |
 * | strop doplatku | `overage_cap: 30000` | „300 Kč“ |
 * | ID, verze, lhůta, pořadí opravené položky | | beze změny |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Celá čísla, která částka ani procento nejsou, a model je dostane, jak jsou. */
const OPEN_MONEY_PLAIN_NUMBERS = ['expected_version', 'due_days', 'line'];

/**
 * Klíče, pod kterými `$data` v jakékoli hloubce nese celé číslo, kromě {@see OPEN_MONEY_PLAIN_NUMBERS}.
 *
 * @param  array<array-key, mixed>  $data
 * @return list<string>
 */
function openMoneyRawNumbers(array $data): array
{
    $found = [];
    array_walk_recursive($data, function (mixed $value, string|int $key) use (&$found): void {
        if (is_int($value) && ! in_array($key, OPEN_MONEY_PLAIN_NUMBERS, true)) {
            $found[] = (string) $key;
        }
    });

    return $found;
}

it('podklad tahu nese částky z příkazů čekajících karet v korunách, uložené karty zůstanou v haléřích', function () {
    Turns::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    PriceList::acceptSignatures();
    $scene = Appointments::scene();
    $company = $scene->company;
    Subscriptions::start($company);
    $draft = Issuing::draft($company, [Issuing::freeRow()]);
    $issued = CreditNotes::invoice($company);
    $credit = CreditNotes::draft($company, $issued);
    $quote = Quotes::create($company, '605111222');
    $price = PriceList::confirmedItem($company);
    $edited = PriceList::confirmedItem($company, 'Montáž lišt');
    $message = (string) Str::uuid7();
    $inputs = [
        RecordPaymentCommand::NAME => ['document_id' => $issued, 'amount' => 100000, 'told_at' => '2026-11-09T08:00:00+00:00', 'message_id' => $message],
        IssueInvoiceCommand::NAME => InvoiceMessages::cardInput($company, $draft),
        IssueCreditNoteCommand::NAME => CreditNotes::card($credit, ['corrections' => [CreditNotes::amount(1, 50000)], 'payable' => -50000])['input'],
        SendQuoteCommand::NAME => ['quote_id' => $quote, 'expected_version' => 1, 'channel' => 'sms', 'preview' => ['unsent' => null, ...CompanyContext::run($company->id, fn () => app(QuoteSentCardPreview::class)->of(Quotes::load($company, $quote), 'sms'))]],
        ResendDocumentCommand::NAME => ['document_id' => $issued, 'channel' => 'sms', 'preview' => CompanyContext::run($company->id, fn () => app(ResendDocumentCommand::class)->previewOf(DocumentDrafts::load($company, $issued)))],
        ChangePriceListItemPriceCommand::NAME => ['item_id' => $price, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'conversation'],
        EditConfirmedPriceListItemCommand::NAME => ['item_id' => $edited, 'expected_version' => 2, 'name' => 'Montáž lišt', 'unit' => 'hour', 'vat_code' => null, 'unit_price' => 45000],
        SetOverageCapCommand::NAME => ['overage_cap' => 30000, 'expected_version' => 1],
    ];
    $cards = [];
    foreach ($inputs as $name => $input) {
        $cards[$name] = Proposals::id(Proposals::raise($company, 'approval', ['command' => ['type' => $name, 'input' => $input]], $scene->workerId, subjectType: 'conversation'));
    }

    $model = TradesmanTurns::ask($scene, 'Co na mě čeká?', [Reply::withText('Osm věcí.')]);
    $open = collect(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['open_proposals'])->keyBy('id');
    $seen = array_map(fn (string $id): array => $open[$id]['payload']['command']['input'], $cards);

    expect(array_filter(array_map(openMoneyRawNumbers(...), $seen)))->toBe([])
        ->and($seen[RecordPaymentCommand::NAME])->toEqual([...$inputs[RecordPaymentCommand::NAME], 'amount' => '1 000 Kč'])
        ->and($seen[ChangePriceListItemPriceCommand::NAME])->toEqual([...$inputs[ChangePriceListItemPriceCommand::NAME], 'unit_price' => '380 Kč'])
        ->and($seen[EditConfirmedPriceListItemCommand::NAME])->toEqual([...$inputs[EditConfirmedPriceListItemCommand::NAME], 'unit_price' => '450 Kč'])
        ->and($seen[SetOverageCapCommand::NAME])->toEqual(['overage_cap' => '300 Kč', 'expected_version' => 1])
        ->and($seen[IssueCreditNoteCommand::NAME])->toEqual([...$inputs[IssueCreditNoteCommand::NAME], 'payable' => '-500 Kč', 'corrections' => [['line' => 1, 'quantity' => null, 'amount' => '500 Kč', 'amount_vat' => null]]])
        ->and($seen[IssueInvoiceCommand::NAME])->toMatchArray(['document_id' => $draft, 'payable' => '2 800 Kč'])
        ->and($seen[IssueInvoiceCommand::NAME]['preview'])->toMatchArray(['buyer' => $inputs[IssueInvoiceCommand::NAME]['preview']['buyer'], 'total' => '2 800 Kč'])
        ->and($seen[IssueInvoiceCommand::NAME]['preview']['lines'][0])->toMatchArray(['name' => 'baterie', 'unit_price' => '1 400 Kč', 'total' => '2 800 Kč', 'vat_rate' => '0 %'])
        ->and($seen[SendQuoteCommand::NAME]['quote_id'])->toBe($quote)
        ->and($seen[SendQuoteCommand::NAME]['preview'])->toMatchArray(['payable' => '7 000 Kč', 'message' => $inputs[SendQuoteCommand::NAME]['preview']['message']])
        ->and($seen[SendQuoteCommand::NAME]['preview']['lines'][0])->toMatchArray(['unit_price' => '350 Kč', 'total' => '7 000 Kč'])
        ->and($seen[ResendDocumentCommand::NAME]['preview']['payable'])->toBe('15 130 Kč')
        ->and(array_column($seen[ResendDocumentCommand::NAME]['preview']['lines'], 'unit_price'))->toBe(['9 930 Kč', '650 Kč'])
        ->and(array_map(fn (string $id): array => Proposals::load($company, $id)->payload['command']['input'], $cards))->toEqual($inputs);
});

it('náhled dokladu plátce: základ, daň, celkem i zaokrouhlení v korunách a sazba v procentech, u položek i v rekapitulaci', function () {
    $row = ['vat_code' => 'standard', 'vat_rate_bp' => 2100, 'base' => 100050, 'vat' => 21011, 'total' => 121061];
    $spoken = ['vat_code' => 'standard', 'vat_rate' => '21 %', 'base' => '1 000,50 Kč', 'vat' => '210,11 Kč', 'total' => '1 210,61 Kč'];
    $line = ['name' => 'Práce', 'quantity' => '1.000', 'unit' => 'hour', 'vat_estimated' => false];

    expect(SpokenCardPreview::forModel([
        'recipient' => 'Jan Novák', 'lines' => [[...$line, 'unit_price' => 100050, 'vat_code' => 'standard', 'vat_rate_bp' => 2100, 'total' => 121061]],
        'recap' => [$row], 'base' => 100050, 'vat' => 21011, 'total' => 121061, 'cash_rounding' => 39, 'payable' => 121100, 'unsent' => null,
    ]))->toEqual([
        'recipient' => 'Jan Novák', 'lines' => [[...$line, 'unit_price' => '1 000,50 Kč', 'vat_code' => 'standard', 'vat_rate' => '21 %', 'total' => '1 210,61 Kč']],
        'recap' => [$spoken], 'base' => '1 000,50 Kč', 'vat' => '210,11 Kč', 'total' => '1 210,61 Kč', 'cash_rounding' => '0,39 Kč', 'payable' => '1 211 Kč', 'unsent' => null,
    ]);
});
