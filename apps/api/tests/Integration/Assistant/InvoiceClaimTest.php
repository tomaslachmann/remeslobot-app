<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DocumentsWithoutJob\DocumentsWithoutJobTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Documents\Actions\RecordManualPayment;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Tvrzení `invoice` a nástroj `list_documents_without_job` přes šev tahu s fake modelem (#1919): zákazník se zeptá na
 * svou fakturu a Bára mu řekne částku a splatnost, kterou do věty skládá kód ze zapečetěného dokladu. Faktura
 * `CreditNotes::INVOICE` je na 15 130 Kč převodem, vystavená 5. 11. 2026; „dnes“ je pondělí 9. 11. 2026.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „kolik mám zaplatit za tu fakturu?“ (faktura bez zakázky) | Bára řekne částku a splatnost |
 * | totéž u faktury zakázky | stejně |
 * | cizí doklad | nic: rada zjistit doklady nástrojem, o cizím nic |
 * | dobropis (bez vlastní úhrady) | nic, stejná rada |
 * | částečně zaplacená faktura | částka, splatnost a kolik zbývá doplatit |
 * | bez povolení oblasti | odpověď s částkou jde na kartu jako u nabídky |
 * | `list_documents_without_job` | jen doklady zákazníka místnosti bez zakázky, bez částky |
 */

uses(CleanDatabase::class);

const INVOICE_CLAIM_PHRASE = '15 130 Kč se splatností 19. listopadu';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();

    // Vystavená faktura u zakázky `$job` (výchozí zakázka scény); `$moved` ji přesune na zákazníka scény bez zakázky.
    $this->invoice = function (?string $job = null, bool $moved = false): string {
        $id = DocumentDrafts::create($this->scene->company, job: $job ?? $this->scene->jobId);
        GoldenDocuments::billedBuyer($this->scene->company, $id);
        GoldenDocuments::issue($this->scene->company, $id, CreditNotes::INVOICE);
        if ($moved) {
            PersonDocuments::move($this->scene->company, $id, $this->scene->customerId);
        }
        BlindFake::knows($id, 'doklad z přípravy testu; v rozhovoru je z get_job_details nebo list_documents_without_job');

        return $id;
    };
    // Zákazník napíše a Bára odpoví větou s tvrzením `invoice` na doklad `$id`; vrátí [model, místnost].
    $this->ask = function (string $id, Reply ...$after): array {
        $room = (string) Rooms::sms($this->scene->company, '777123456', 'Kolik mám zaplatit za tu fakturu?')->roomId;
        $model = FakeModel::swap([ReplyTurns::call('Faktura je na {claim:1}.', [['kind' => 'invoice', 'invoice_id' => $id]]), ...($after === [] ? [ReplyTurns::checkPasses()] : $after)]);
        Turns::run($this->scene->company, $room);

        return [$model, $room];
    };
    // Zákazník dostal jedinou zprávu a ta končí `$text`; první zpráva do nové místnosti začíná představením Báry.
    $this->said = function (string $room, string $text): void {
        $bodies = array_column(Turns::outbound($this->scene->company, $room), 'body');
        expect($bodies)->toHaveCount(1)->and($bodies[0])->toEndWith($text);
    };
});

afterEach(fn () => Turns::repairInserts());

it('faktura bez zakázky i u zakázky: Bára řekne částku a splatnost složenou kódem, kontrola vidí oporu', function (bool $moved) {
    $id = ($this->invoice)(moved: $moved);
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: InvoiceClaim::class);

    [$model, $room] = ($this->ask)(strtoupper($id));

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe([
        'kind' => 'invoice', 'id' => $id, 'number' => '2026000001', 'state' => 'payable', 'total' => '15 130 Kč', 'outstanding' => '15 130 Kč', 'due_date' => '2026-11-19', 'phrase' => INVOICE_CLAIM_PHRASE,
    ])->and(Turns::handoffs($this->scene->company))->toBe([]);
    ($this->said)($room, 'Faktura je na '.INVOICE_CLAIM_PHRASE.'.');
})->with(['bez zakázky' => true, 'u zakázky' => false]);

it('částečně zaplacená faktura: k částce a splatnosti i kolik zbývá doplatit', function () {
    $id = ($this->invoice)(moved: true);
    $paid = CompanyActions::run($this->scene->company, new RecordManualPayment($id, 500000), actor: $this->scene->tradesman());
    expect($paid->ok())->toBeTrue((string) $paid->reason);
    GrantedAreas::install(true);

    [, $room] = ($this->ask)($id);

    ($this->said)($room, 'Faktura je na '.INVOICE_CLAIM_PHRASE.', zbývá doplatit 10 130 Kč.');
});

it('bez povolení oblasti jde odpověď s částkou na kartu a zákazník dostane jen „ověřím a ozvu se“', function () {
    $id = ($this->invoice)(moved: true);
    GrantedAreas::install(false);

    [, $room] = ($this->ask)($id);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->toContain(InvoiceClaim::class);
    ($this->said)($room, ReplyTurns::PENDING_TEXT);
});

it('cizí doklad, dobropis ani vymyšlené id oporu nedají: rada zjistit doklady, o dokladu nic neodejde', function (string $id) {
    GrantedAreas::install(true);

    [$model, $room] = ($this->ask)($id, ReplyTurns::call('Kterou fakturu myslíte?', [], 'call_second'), ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceClaim::UNKNOWN);
    ($this->said)($room, 'Kterou fakturu myslíte?');
})->with([
    'faktura jiného zákazníka' => [fn () => ($this->invoice)(DocumentDrafts::job($this->scene->company))],
    'dobropis zákazníka' => [function () {
        $credit = CreditNotes::issue($this->scene->company, ($this->invoice)(), [CreditNotes::quantity(2, '1')], -65000);
        expect($credit->ok())->toBeTrue((string) $credit->reason);
        BlindFake::knows($credit->data['document_id'], 'dobropis z přípravy testu');

        return $credit->data['document_id'];
    }],
    'vymyšlené id' => [function () {
        BlindFake::knows($id = '0193a5f0-0000-7000-8000-000000000000', 'vymyšlené id je záměr testu');

        return $id;
    }],
]);

it('list_documents_without_job vrátí jen doklady zákazníka místnosti bez zakázky, bez částky', function () {
    $own = ($this->invoice)(moved: true);
    ($this->invoice)();
    $other = DocumentDrafts::job($this->scene->company);
    ($this->invoice)($other);
    $room = (string) Rooms::sms($this->scene->company, '777123456', 'Kolik mám zaplatit za tu fakturu?')->roomId;
    FakeModel::swap([Reply::withToolCall(DocumentsWithoutJobTool::NAME, [], id: 'call_documents'), Reply::withText('Podívám se.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, $room);
    $outcome = RecordingDecision::output('call_documents');

    expect($outcome->isError)->toBeFalse()
        ->and(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'])->toBe([
            ['id' => $own, 'doc_type' => 'invoice', 'number' => '2026000001', 'state' => 'payable'],
        ]);
});
