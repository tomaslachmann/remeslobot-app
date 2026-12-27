<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\CustomerPortal\Messages\PortalMessageOutcome;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Document;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Důvod opravy dobropisu mimo doklad (#297, #296, ADR 0040). Důvod píše řemeslník a může v něm být osobní údaj zákazníka:
 * na vystaveném dokladu zůstává, z karty a ze vstupů příkazů mizí. Celou cestu z rozhovoru zkouší
 * `ProposeCreditNoteAfterErasureTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta dobropisu vymazaného schválená a vystavená | karta vyřízená a bez textu i bez jeho slov, otisk pod podpisem beze změny; důvod jen na dokladu |
 * | jiné karty téhož dobropisu | odmítnutá i schválená, která se už neprovede, bez textu; čekající stažená a bez textu |
 * | karta jiného dobropisu | beze změny |
 * | karta, podle které se nic nevystavilo (odmítnutá, koncept trvá) | beze změny |
 * | zákazník, který vymazaný není | karta i vstup důvod drží |
 * | týž zákazník se vymaže až po vystavení | důvod zmizí i ze vstupu vystavení a odmítnutého pokusu; na dokladu zůstane |
 * | odmítnutý pokus o vystavení, koncept dobropisu ještě trvá, nebo ho řemeslník zahodil | po výmazu důvod ve vstupu není (#1570) |
 * | přímé vystavení vymazanému bez karty | důvod ve vstupu není |
 * | výmaz souběžný s vystavením | vystavení počká na výmaz a důvod po sobě smaže |
 */
uses(CleanDatabase::class);

const CORRECTION_NAME = 'Účtováno Horákové o hodinu víc.';

beforeEach(function () {
    // Příkazy karet se tím sestaví znovu, už s falešným ověřovačem.
    Proposals::registerTestModules();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    $this->company = Companies::create('Hájek');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->credit = fn (string $invoice): string => CreditNotes::draft($this->company, $invoice);
    $this->customerOf = fn (string $invoice): string => Jobs::load($this->company, (string) DocumentDrafts::load($this->company, $invoice)->job_id)->customer_person_id;
    $this->erase = fn (string $invoice) => expect(CompanyActions::run($this->company, new ErasePerson(($this->customerOf)($invoice)), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    $this->card = fn (string $credit): string => Proposals::id(Proposals::raise($this->company, 'approval', ['command' => CreditNotes::card($credit, [
        'reason' => CORRECTION_NAME, 'channel' => null, 'preview' => ['unsent' => PortalMessageOutcome::NO_CONTACT],
    ])], $this->tradesman, subjectType: 'conversation'));
    $this->load = fn (string $card): Proposal => Proposals::load($this->company, $card);
    $this->approve = fn (string $card) => expect(Proposals::answer($this->company, $this->tradesman, $card, ['decision' => 'approve'], new DeviceSignature(($this->load)($card)->payload_hash, Issuing::SIGNED))->ok())->toBeTrue();
    $this->issue = fn (string $credit, int $payable = -65000) => CreditNotes::run($this->company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], $payable, CORRECTION_NAME));
    // Kolik záznamů příkazů firmy nese důvod.
    $this->kept = fn (): int => DB::connection(Connections::OWNER)->table('action_invocations')->where('company_id', $this->company->id)->whereRaw('input::text like ?', ['%Horákové%'])->count();
});

it('po vystavení dobropisu vymazanému zmizí důvod ze všech jeho karet a vstupů příkazů, na dokladu zůstane', function () {
    [$invoice, $otherInvoice] = [CreditNotes::invoice($this->company), CreditNotes::invoice($this->company)];
    ($this->erase)($invoice);
    ($this->erase)($otherInvoice);
    [$credit, $otherCredit] = [($this->credit)($invoice), ($this->credit)($otherInvoice)];
    [$declined, $issuing, $late, $waiting, $other] = [($this->card)($credit), ($this->card)($credit), ($this->card)($credit), ($this->card)($credit), ($this->card)($otherCredit)];
    Proposals::answer($this->company, $this->tradesman, $declined, ['decision' => 'decline']);
    expect(app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->tradesman), new RequestSignature($issuing, 'Jo, Horákové to vystav.'))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    // Odmítnutá karta sama nic nemaže: koncept trvá a nic se nevystavilo.
    expect(($this->load)($declined)->payload['text'])->toContain(CORRECTION_NAME)
        ->and(($this->kept)())->toBe(6);
    $signed = ($this->load)($issuing)->payload_hash;
    ($this->approve)($issuing);
    ($this->approve)($late);

    app(EventConsumers::class)->run();

    $document = DocumentDrafts::load($this->company, $credit);
    $card = ($this->load)($issuing);
    expect([$document->state, $document->correction_reason])->toBe([Document::ISSUED, CORRECTION_NAME])
        ->and([$card->outcome, $card->payload['text'], $card->payload['command']['input']['reason'], $card->payload['command']['input']['document_id'], $card->payload_hash, $card->signature_request, $card->erased_at])
        ->toBe([SettlementOutcome::Approved, '', '', $credit, $signed, null, null])
        ->and([($this->load)($declined)->payload['text'], ($this->load)($declined)->outcome])->toBe(['', SettlementOutcome::Declined])
        ->and([($this->load)($late)->payload['text'], ($this->load)($late)->outcome])->toBe(['', SettlementOutcome::Failed])
        ->and([($this->load)($waiting)->payload['text'], ($this->load)($waiting)->status, ($this->load)($waiting)->erased()])->toBe(['', ProposalStatus::Withdrawn, true])
        ->and([($this->load)($other)->payload['command']['input']['reason'], ($this->load)($other)->status])->toBe([CORRECTION_NAME, ProposalStatus::Pending])
        // Zbývá jen založení karty jiného dobropisu.
        ->and(($this->kept)())->toBe(1);
});

it('u zákazníka, který vymazaný není, karta i vstup důvod drží; pozdější výmaz ho smaže i z odmítnutého pokusu', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = ($this->credit)($invoice);
    $card = ($this->card)($credit);
    expect(($this->issue)($credit, payable: -1)->rejectionCode('ok'))->toBe('total_changed');
    ($this->approve)($card);
    app(EventConsumers::class)->run();
    expect(($this->load)($card)->payload['command']['input']['reason'])->toBe(CORRECTION_NAME)
        ->and(($this->kept)())->toBe(3);

    ($this->erase)($invoice);

    expect(($this->load)($card)->payload['command']['input']['reason'])->toBe('')
        ->and(($this->kept)())->toBe(0)
        ->and(DocumentDrafts::load($this->company, $credit)->correction_reason)->toBe(CORRECTION_NAME);
});

it('důvod z odmítnutého pokusu zmizí i u konceptu, který výmaz smaže nebo který řemeslník zahodil dřív', function (bool $discarded) {
    $invoice = CreditNotes::invoice($this->company);
    $credit = ($this->credit)($invoice);
    expect(($this->issue)($credit, payable: -1)->rejectionCode('ok'))->toBe('total_changed')
        ->and(($this->kept)())->toBe(1);
    if ($discarded) {
        expect(CompanyActions::run($this->company, new DeleteDocumentDraft($credit, 1))->ok())->toBeTrue();
    }

    ($this->erase)($invoice);

    expect(($this->kept)())->toBe(0);
})->with(['koncept trvá' => false, 'koncept zahozený' => true]);

it('přímé vystavení vymazanému důvod ve vstupu nenechá, ostatní pole ano', function () {
    $invoice = CreditNotes::invoice($this->company);
    ($this->erase)($invoice);
    $credit = ($this->credit)($invoice);

    $issued = ($this->issue)($credit);

    $input = json_decode(DB::connection(Connections::OWNER)->table('action_invocations')->where('id', $issued->invocationId)->value('input'), true);
    expect($issued->ok())->toBeTrue($issued->reason ?? '')
        ->and([$input['reason'], $input['documentId'], $input['payable']])->toBe([null, $credit, -65000])
        ->and(DocumentDrafts::load($this->company, $credit)->correction_reason)->toBe(CORRECTION_NAME);
});

it('vystavení souběžné s výmazem na něj počká a důvod ve vstupu nenechá', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = ($this->credit)($invoice);
    $customer = ($this->customerOf)($invoice);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        // Rozběhnutý výmaz: drží zámek jako `ErasePerson` a jeho zápis ještě nikdo nevidí.
        $owner->select('select id from persons where id = ? for update', [$customer]);
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'correction_reason_race'");
            $company = Tests\Support\Companies::find($argv[1]);
            $result = Tests\Support\Documents\CreditNotes::run($company, App\Domain\Documents\Actions\IssueCreditNote::direct($argv[2], 1, [Tests\Support\Documents\CreditNotes::quantity(2, '1')], -65000, $argv[3]));
            echo $result->ok() ? 'ok' : $result->rejectionCode('none');
            PHP, [$this->company->id, $credit, CORRECTION_NAME]);
        AppProcess::waitUntilBlocked('correction_reason_race', 1, [$process], seconds: 30);
        $owner->table('person_identifiers')->where('person_id', $customer)->delete();
        $owner->table('persons')->where('id', $customer)->update(['display_name' => null, 'erased_at' => now()]);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();

    expect($process->getOutput())->toBe('ok', AppProcess::output($process))
        ->and(DocumentDrafts::load($this->company, $credit)->state)->toBe(Document::ISSUED)
        ->and(($this->kept)())->toBe(0);
});
