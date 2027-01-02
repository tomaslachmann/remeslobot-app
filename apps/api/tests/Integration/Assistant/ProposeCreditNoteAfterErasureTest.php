<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteSending;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalRefKind;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Documents\Document;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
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
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Signatures\DeviceKey;

/*
 * Celá cesta dobropisu po výmazu zákazníka (#297) přes šev tahu s fake modelem: řemeslník řekne číslo faktury, Bára
 * navrhne kartu a po podpisu se dobropis vystaví.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta | číslo faktury, částka a důvod; jméno vymazaného v návrhu ani ve výsledku nástroje není |
 * | věta pro Báru | dobropis se jen vystaví; na kontakt ani jméno se neptá |
 * | podpis řemeslníka | dobropis vystavený, odběratel jako na faktuře; zákazníkovi nic neodejde; věta po podpisu „Zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.“ |
 * | po vystavení (rozhodnutí orchestrátora 24. 12. 2026) | důvod zůstane na dokladu, z karty a vstupů příkazů zmizí; karta má v rozhovoru dál místo i s dokladem k otevření a Bára dostane výsledek jako vstup tahu, i když se potom vymaže jiný zákazník |
 * | zákazník před výmazem řekl „nepište mi“ | karta končí „Zákazník řekl, ať mu nepíšeme, takže ho jen vystavím.“, věta po podpisu „Zákazníkovi neodešel: řekl, ať mu nepíšeme.“ |
 */
uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

it('dobropis k faktuře vymazaného: karta bez jména, po podpisu vystavený a nic neodejde', function (bool $refused, string $cardEnding, string $unsent) {
    $scene = Appointments::scene();
    $company = $scene->company;
    $job = DocumentDrafts::job($company);
    BlindFake::knows($job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z faktury, kterou řemeslník jmenoval číslem');
    $invoice = DocumentDrafts::create($company, job: $job);
    GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);
    $customer = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $job)->value('customer_person_id'));
    // Zákaz kontaktu výmaz přežívá: karta i věta po podpisu ho říkají dál.
    expect(! $refused || CompanyActions::run($company, new SetContactRefusal($customer, true))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new ErasePerson($customer), actor: $scene->tradesman())->ok())->toBeTrue();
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
        ->and(json_decode($card->payload, true)['text'])->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 s důvodem opravy „Účtováno o hodinu víc.“'.$cardEnding)
        ->and($card->payload)->not->toContain('Nov');

    $withReason = fn (): int => CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereRaw('input::text like ?', ['%'.CreditNotes::REASON.'%'])->count());
    expect($withReason())->toBe(1);

    $answer = SendAt::tapped($company, $card->id, ['decision' => 'approve']);
    $signature = DeviceKey::registeredFor($scene->workerId)->sign(ProposalSignature::message($company->id, $card->id, $card->payload_hash, $answer));
    Proposals::answer($company, $scene->workerId, $card->id, $answer, new DeviceSignature($card->payload_hash, $signature));
    Turns::drainEvents();

    $credit = CompanyContext::run($company->id, fn () => Document::query()->where('original_document_id', $invoice)->sole());
    $spoken = CompanyContext::run($company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card->id)));
    expect($credit->state)->toBe(Document::ISSUED)
        ->and($spoken)->toEndWith('Dobropis D'.DiscountedInvoices::number($company, 1).' k faktuře 2026000001 je vystavený, zbývá zaplatit 14 480 Kč. Zákazníkovi neodešel: '.$unsent)
        ->and($spoken)->not->toContain('Nov')
        ->and($credit->buyer_snapshot['name'] ?? null)->toBe('Jan Novák')
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'outbound')->count()))->toBe(0);

    // Důvod zůstal jen na dokladu; výmaz jiného zákazníka vyřízenou kartu z rozhovoru nevezme.
    expect(CompanyActions::run($company, new ErasePerson(People::create($company, 'Petr Malý', '+420606000111')), actor: $scene->tradesman())->ok())->toBeTrue();
    $settled = CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($card->id));
    $entries = DB::connection(Connections::OWNER)->table('conversation_entries')->where('proposal_id', $card->id)->pluck('body', 'kind')->all();
    expect($credit->correction_reason)->toBe(CreditNotes::REASON)
        ->and($withReason())->toBe(0)
        ->and(json_encode($settled->payload, JSON_UNESCAPED_UNICODE))->not->toContain(CreditNotes::REASON)
        ->and(CompanyContext::run($company->id, fn () => app(ApprovalType::class)->issuedDocument($settled)))->toBe($credit->id)
        ->and(array_keys($entries))->toEqualCanonicalizing([ProposalRefKind::NAME, ProposalOutcomeKind::NAME])
        ->and(json_decode($entries[ProposalOutcomeKind::NAME], true))->toBe([SystemInput::STARTS_TURN => true]);
})->with([
    'bez zákazu kontaktu' => [false, '? Zákazníkovi ho nemám kudy poslat.', 'nemá kontakt, kudy mu ho poslat.'],
    'zákazník dřív řekl „nepište mi“' => [true, '? Zákazník řekl, ať mu nepíšeme, takže ho jen vystavím.', 'řekl, ať mu nepíšeme.'],
]);
