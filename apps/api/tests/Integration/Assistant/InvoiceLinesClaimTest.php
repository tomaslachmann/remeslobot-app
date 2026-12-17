<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tvrzení `invoice_lines` přes šev tahu se slepým fake modelem (#635, zakladatel 17. 12. 2026: „Doplnit položky do
 * tohoto PR (Doporučeno)“): zákazník se zeptá, co je na faktuře, a Bára mu řekne položky. Model dá jen id faktury;
 * název, množství s jednotkou a cenu položky skládá kód z řádků dokladu v databázi. Faktura `CreditNotes::INVOICE`
 * (neplátce, pokládka paušálem 9 930 Kč a 8 h práce po 650 Kč, 15 130 Kč, splatná 19. 11. 2026); „dnes“ je 9. 11. 2026.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „co je na faktuře?“, bez dohod | karta; po schválení věta s položkami z dokladu, opora kontroly nese položky |
 * | položky i částka v jedné odpovědi (`invoice_lines` + `invoice`) | obě fráze z dokladu |
 * | víc než 8 položek | prvních 8 a „, další položky najdete na faktuře“ |
 * | faktura, kterou zákazník dostal, i po části úhrady | známý údaj: odejde rovnou (položky se platbami nemění) |
 * | cizí doklad (jiný zákazník, jiná firma), dobropis | nic: rada zjistit doklady nástrojem |
 */

uses(CleanDatabase::class);

const INVOICE_LINES_PHRASE = 'Pokládka podlahy (1 paušál, 9 930 Kč), Práce (8 h, 5 200 Kč)';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();

    // Vystavená faktura s obsahem `$input` u zakázky `$job` (výchozí zakázka scény `$scene`).
    $this->invoice = function (array $input = CreditNotes::INVOICE, ?string $job = null, ?Appointments $scene = null): string {
        $scene ??= $this->scene;
        $id = DocumentDrafts::create($scene->company, job: $job ?? $scene->jobId);
        GoldenDocuments::billedBuyer($scene->company, $id);
        GoldenDocuments::issue($scene->company, $id, $input);
        BlindFake::knows($id, 'doklad z přípravy testu; v rozhovoru je z get_job_details');

        return $id;
    };
    // Zákazník napíše a Bára odpoví větou `$text` s tvrzeními `$claims`; vrátí [model, místnost].
    $this->ask = function (string $text, array $claims, Reply ...$after): array {
        $room = (string) Rooms::sms($this->scene->company, '777123456', 'Co všechno je na té faktuře?')->roomId;
        $model = FakeModel::swap([ReplyTurns::call($text, $claims), ...($after === [] ? [ReplyTurns::checkPasses()] : $after)]);
        Turns::run($this->scene->company, $room);

        return [$model, $room];
    };
    $this->bodies = fn (string $room): array => array_column(Turns::outbound($this->scene->company, $room), 'body');
    // Řemeslník schválí kartu s odpovědí.
    $this->approve = function (): void {
        $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->value('id'));
        Proposals::answer($this->scene->company, Proposals::tradesman($this->scene->company), $card, ['decision' => 'approve']);
        Turns::drainEvents();
    };
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('položky faktury skládá kód z dokladu: opora kontroly nese položky, po schválení karty odejdou', function () {
    $id = ($this->invoice)();

    [$model, $room] = ($this->ask)('Na faktuře je: {claim:1}.', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();
    $bodies = ($this->bodies)($room);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe([
        'kind' => InvoiceLinesClaim::NAME, 'id' => $id, 'number' => '2026000001', 'lines' => [
            ['name' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '9 930 Kč'],
            ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '5 200 Kč'],
        ], 'phrase' => INVOICE_LINES_PHRASE,
    ])->and($bodies)->toHaveCount(2)
        ->and($bodies[0])->toEndWith(ReplyTurns::PENDING_TEXT)
        ->and($bodies[1])->toBe('Na faktuře je: '.INVOICE_LINES_PHRASE.'.');
});

it('položky i částka v jedné odpovědi: obě fráze z dokladu', function () {
    $id = ($this->invoice)();

    [, $room] = ($this->ask)('Faktura je na {claim:1}. Na faktuře je: {claim:2}.', [['kind' => InvoiceClaim::NAME, 'id' => $id], ['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();

    expect(($this->bodies)($room)[1])->toBe('Faktura je na 15 130 Kč, splatná 19. listopadu. Na faktuře je: '.INVOICE_LINES_PHRASE.'.');
});

it('dlouhá faktura: ve zprávě prvních 8 položek a dovětek, že další jsou na faktuře', function () {
    $lines = array_map(fn (int $n) => ['description' => "Položka {$n}", 'quantity' => '2.500', 'unit' => 'square_metre', 'unit_price' => 10000, 'vat_mode' => 'non_payer', 'vat_code' => null], range(1, 9));
    $id = ($this->invoice)([...CreditNotes::INVOICE, 'lines' => $lines]);

    [, $room] = ($this->ask)('Na faktuře je: {claim:1}.', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();
    $spoken = implode(', ', array_map(fn (int $n) => "Položka {$n} (2,5 m², 250 Kč)", range(1, 8)));

    expect(($this->bodies)($room)[1])->toBe("Na faktuře je: {$spoken}, další položky najdete na faktuře.");
});

it('faktura, kterou zákazník dostal, je známá i po části úhrady: položky odejdou rovnou', function () {
    Outbound::at('2026-11-09 10:00');
    $id = ($this->invoice)();
    $document = DocumentDrafts::load($this->scene->company, $id);
    app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->scene->company), $document, 'sms', IssuedMessageKey::of($document), false);
    Outbound::dispatch('2026-11-09 10:05');
    expect(CompanyActions::run($this->scene->company, new RecordManualPayment($id, 500000), actor: $this->scene->tradesman())->ok())->toBeTrue();

    [, $room] = ($this->ask)('Na faktuře je: {claim:1}.', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);

    expect(Turns::steps($this->scene->company))->not->toContain('gate_decision:propose')
        ->and(($this->bodies)($room))->toContain('Na faktuře je: '.INVOICE_LINES_PHRASE.'.');
});

it('cizí doklad ani dobropis oporu nedají: rada zjistit doklady, o položkách nic neodejde', function (string $id) {
    [$model, $room] = ($this->ask)('Na faktuře je: {claim:1}.', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]], ReplyTurns::call('Kterou fakturu myslíte?', [], 'call_second'), ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceClaim::UNKNOWN)
        ->and(($this->bodies)($room))->toHaveCount(1)
        ->and(($this->bodies)($room)[0])->toEndWith('Kterou fakturu myslíte?');
})->with([
    'faktura jiného zákazníka' => [fn () => ($this->invoice)(job: DocumentDrafts::job($this->scene->company))],
    'faktura jiné firmy' => [fn () => ($this->invoice)(scene: Appointments::scene(Companies::create('Malíři')))],
    'dobropis zákazníka' => [function () {
        $credit = CreditNotes::issue($this->scene->company, ($this->invoice)(), [CreditNotes::quantity(2, '1')], -65000);
        expect($credit->ok())->toBeTrue((string) $credit->reason);
        BlindFake::knows($credit->data['document_id'], 'dobropis z přípravy testu');

        return $credit->data['document_id'];
    }],
]);
