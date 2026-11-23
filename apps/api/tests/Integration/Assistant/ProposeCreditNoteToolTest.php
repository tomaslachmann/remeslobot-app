<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteTarget;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Dobropis z věty řemeslníka (#54, B2) přes šev tahu s fake modelem: Bára zavolá `propose_credit_note`, nejdřív bez
 * oprav pro výpis položek faktury, pak s opravou. Z volání vznikne koncept dobropisu a karta `issue_credit_note`;
 * dobropis se vystaví až po souhlasu s podpisem. Že model pozná položku a o kolik, měří eval. Faktura z tabulky
 * testů #54 má 15 130 Kč (pokládka 9 930 Kč paušálem a 8 h práce po 650 Kč).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „U Svobody jsem účtoval o hodinu víc“, Bára pošle opravy null | výpis položek faktury, žádný koncept ani karta |
 * | Bára pošle opravu položky 2 o 1 h s důvodem | koncept dobropisu a karta „Vystavit dobropis na -650 Kč …“, nic se nevystaví, ani s povolenou oblastí |
 * | řemeslník kartu schválí s podpisem | vystaví se dobropis −650 Kč s důvodem |
 * | Bára pošle jinou opravu, než čeká na kartě | stará karta se stáhne, nová je nad týmž konceptem |
 * | oprava přes fakturu / bez důvodu | karta ani koncept nevznikne, Bára dostane důvod |
 * | faktura zakázky jen v konceptu | rada opravit ji přímo, dobropis netřeba |
 * | zakázka bez faktury | rada, že není co opravovat |
 * | dvě vystavené faktury bez čísla / s číslem | Bára se zeptá kterou / karta k té s číslem |
 * | zakázka s fakturou a vystaveným dobropisem | karta k faktuře bez ptaní |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    // Zákazník scény ze SMS nemá jméno a doklad bez jména odběratele nejde vystavit.
    $this->job = DocumentDrafts::job($this->scene->company);
    $this->issueInvoice = function (): string {
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        GoldenDocuments::issue($this->scene->company, $id, CreditNotes::INVOICE);

        return $id;
    };
    // Řemeslník napíše větu a Bára zavolá nástroj s každým vstupem; vrátí výsledky nástroje [text, chyba].
    $this->call = function (array ...$inputs): array {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'corrections' => null, 'reason' => CreditNotes::REASON, ...$input], id: "call_credit_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'U Svobody jsem účtoval o hodinu víc.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueCreditNoteCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->credits = fn (): array => CompanyContext::run($this->scene->company->id, fn () => Document::query()->whereNotNull('original_document_id')->get(['id', 'state'])->map(fn (Document $document) => $document->state)->all());
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('bez oprav Bára dostane položky faktury a nic nevznikne', function () {
    $invoice = ($this->issueInvoice)();

    expect(($this->call)([])[0])->toBe(['Položky faktury 2026000001: 1. Pokládka podlahy, 1 paušál × 9 930 Kč; 2. Práce, 8 h × 650 Kč. Pošli propose_credit_note znovu s corrections podle toho, co řekl řemeslník: line je číslo položky, quantity o kolik jednotek méně (text, třeba "1"), nebo amount sleva z položky v haléřích.', true])
        ->and(($this->cards)())->toBe([])
        ->and(($this->credits)())->toBe([])
        ->and($invoice)->toBeString();
});

it('s opravou vznikne koncept a karta, nic se nevystaví ani s povolenou oblastí; souhlas s podpisem vystaví −650 Kč', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->issueInvoice)();

    $results = ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);
    [$card] = ($this->cards)();

    expect($results[0])->toBe([ProposeDecision::PENDING, false])
        ->and($card['payload']['text'])->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“?')
        ->and($card['payload']['command']['input']['payable'])->toBe(-65000)
        ->and(($this->credits)())->toBe([Document::DRAFT]);

    // Skutečný klíč zařízení: souhlas i vystavení ověří tentýž podpis zprávy souhlasu.
    $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => 'approve']));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => 'approve'], new DeviceSignature($card['hash'], $signature));
    Turns::drainEvents();

    expect(($this->credits)())->toBe([Document::ISSUED]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('jiná oprava nahradí čekající kartu nad týmž konceptem', function () {
    ($this->issueInvoice)();
    ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);

    ($this->call)(['corrections' => [CreditNotes::quantity(2, '2')]]);
    [$old, $new] = ($this->cards)();

    expect([$old['status'], $new['status']])->toBe(['withdrawn', 'pending'])
        ->and($new['payload']['command']['input']['payable'])->toBe(-130000)
        ->and($new['payload']['command']['input']['document_id'])->toBe($old['payload']['command']['input']['document_id'])
        ->and(($this->credits)())->toBe([Document::DRAFT]);
});

it('neproveditelný dobropis kartu ani koncept nezaloží a Bára dostane důvod', function (array $input, string $said) {
    ($this->issueInvoice)();

    [[$text, $error]] = ($this->call)($input);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(CreditNoteTarget::NOT_PROPOSED)
        ->and($text)->toContain($said)
        ->and(($this->cards)())->toBe([])
        ->and(($this->credits)())->toBe([]);
})->with([
    'oprava přes fakturu' => [['corrections' => [CreditNotes::quantity(2, '9')]], 'víc, než je na položce faktury'],
    'bez důvodu' => [['corrections' => [CreditNotes::quantity(2, '1')], 'reason' => ' '], 'důvod'],
]);

it('faktura v konceptu se opraví přímo a zakázka bez faktury nemá co opravovat', function (bool $draft, string $said) {
    if ($draft) {
        DocumentDrafts::create($this->scene->company, job: $this->job);
    }

    expect(($this->call)([])[0])->toBe([$said, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'faktura v konceptu' => [true, CreditNoteTarget::DRAFT],
    'bez faktury' => [false, CreditNoteTarget::NO_INVOICE],
]);

it('se dvěma fakturami se Bára zeptá kterou; s číslem vznikne karta k ní', function () {
    ($this->issueInvoice)();
    ($this->issueInvoice)();

    $results = ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]], ['corrections' => [CreditNotes::quantity(2, '1')], 'document_number' => '2026000002']);
    [$card] = ($this->cards)();

    expect($results[0])->toBe([sprintf(CreditNoteTarget::WHICH, '2026000001 (15 130 Kč), 2026000002 (15 130 Kč)'), true])
        ->and($results[1])->toBe([ProposeDecision::PENDING, false])
        ->and($card['payload']['text'])->toContain('k faktuře 2026000002');
});

it('vystavený dobropis zakázky není další faktura: karta vznikne k faktuře bez ptaní', function () {
    $invoice = ($this->issueInvoice)();
    expect(CreditNotes::issue($this->scene->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();

    expect(($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]])[0])->toBe([ProposeDecision::PENDING, false]);
});
