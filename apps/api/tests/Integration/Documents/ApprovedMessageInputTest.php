<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Podepsaná zpráva karty ve vstupu vystavení dokladu (`approvedMessage`, #1570): po výmazu smí zůstat, protože nenese osobní
 * údaj. Exekutor návrhů je konzument logu, proto se skutečným commitem.
 *
 * | Situace (karta faktury i dobropisu) | Vstup vystavení |
 * |---|---|
 * | karta schválená podpisem | `approvedMessage` má jen ID firmy, ID návrhu, otisk obsahu a `{"decision": "approve"}` |
 * | schválení větou, vedle které by se uložila slova řemeslníka | odmítne se (`signature_required`), vystavení neproběhne |
 * | výmaz zákazníka | `approvedMessage` beze změny |
 */

uses(CleanDatabase::class);

it('podepsaná zpráva karty nese jen ID, otisk a rozhodnutí a výmaz ji nechá', function (string $type, Closure $card) {
    Proposals::registerTestModules();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    $company = Companies::create('Hájek');
    [$document, $command] = $card($company);
    $proposal = Proposals::approval($company, CreditNotes::room($company, $document), $command, text: null);
    $customer = Jobs::load($company, (string) DocumentDrafts::load($company, $document)->job_id)->customer_person_id;
    $inputs = fn (): array => CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', $type)->pluck('input')
        ->map(fn (string $input) => json_decode($input, true)['approvedMessage'])->all());

    $sentence = new AnswerCardBySentence($proposal, ['decision' => 'approve'], 'Jo, pošli to Novákovi', 'Novák volal, pošli to');
    $refused = CompanyActions::run($company, $sentence, actor: Actor::assistantFor($company->id, Proposals::tradesman($company)));
    expect($refused->rejectionCode(''))->toBe('signature_required')->and($inputs())->toBe([]);

    CreditNotes::approveCard($company, $proposal);
    $messages = $inputs();
    expect($messages)->toHaveCount(1)
        ->and(json_decode($messages[0], true))->toEqual([
            'company_id' => $company->id,
            'proposal_id' => $proposal,
            'payload_hash' => Proposals::load($company, $proposal)->payload_hash,
            'answer' => ['decision' => 'approve'],
        ]);

    expect(CompanyActions::run($company, new ErasePerson($customer), actor: Actor::tradesman($company->id, Proposals::tradesman($company)))->ok())->toBeTrue()
        ->and($inputs())->toBe($messages);
})->with([
    'faktura' => [IssueDocument::class, function ($company): array {
        $draft = Issuing::draft($company, [Issuing::freeRow()]);

        return [$draft, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($company, $draft)]];
    }],
    'dobropis' => [IssueCreditNote::class, function ($company): array {
        $invoice = CreditNotes::invoice($company);

        return [$invoice, CreditNotes::card(CreditNotes::draft($company, $invoice))];
    }],
]);
