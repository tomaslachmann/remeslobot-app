<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteSending;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Documents\Document;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Celá cesta dobropisu po výmazu zákazníka (#297) přes šev tahu s fake modelem: řemeslník řekne číslo faktury, Bára
 * navrhne kartu a po podpisu se dobropis vystaví.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta | číslo faktury, částka a důvod; jméno vymazaného v návrhu ani ve výsledku nástroje není |
 * | věta pro Báru | dobropis se jen vystaví; na kontakt ani jméno se neptá |
 * | podpis řemeslníka | dobropis vystavený, odběratel jako na faktuře; zákazníkovi nic neodejde |
 */
uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

it('dobropis k faktuře vymazaného: karta bez jména, po podpisu vystavený a nic neodejde', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $job = DocumentDrafts::job($company);
    BlindFake::knows($job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z faktury, kterou řemeslník jmenoval číslem');
    $invoice = DocumentDrafts::create($company, job: $job);
    GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);
    $customer = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $job)->value('customer_person_id'));
    expect(CompanyActions::run($company, new ErasePerson($customer), actor: $scene->tradesman())->ok())->toBeTrue();
    Turns::drainEvents();

    $model = FakeModel::swap([
        Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $job, 'document_number' => '2026000001', 'corrections' => [CreditNotes::quantity(2, '1')], 'reason' => CreditNotes::REASON], id: 'call_credit'),
        Reply::withText('Máš to na kartě.'),
    ]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'K faktuře 2026000001 udělej dobropis, účtoval jsem o hodinu víc.']);
    TradesmanTurns::run($scene);
    Turns::drainEvents();

    [[$text, $error]] = ReplyTurns::results($model);
    $card = CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueCreditNoteCommand::NAME])->sole());

    expect($error)->toBeFalse()
        ->and(explode("\n\nV tomto tahu", $text)[0])->toBe(ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-650 Kč', '').CreditNoteSending::ERASED)
        ->and(json_decode($card->payload, true)['text'])->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 s důvodem opravy „Účtováno o hodinu víc.“? Zákazníkovi ho nemám kudy poslat.')
        ->and($card->payload)->not->toContain('Nov');

    $signature = DeviceKey::registeredFor($scene->workerId)->sign(ProposalSignature::message($company->id, $card->id, $card->payload_hash, ['decision' => 'approve']));
    Proposals::answer($company, $scene->workerId, $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, $signature));
    Turns::drainEvents();

    $credit = CompanyContext::run($company->id, fn () => Document::query()->where('original_document_id', $invoice)->sole());
    expect($credit->state)->toBe(Document::ISSUED)
        ->and($credit->buyer_snapshot['name'] ?? null)->toBe('Jan Novák')
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'outbound')->count()))->toBe(0);
});
