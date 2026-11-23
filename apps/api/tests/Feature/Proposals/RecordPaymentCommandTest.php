<?php

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Příkaz karty „Zapsat platbu“ (#52 část B) přímo, bez tahu: klíč akce je ze zprávy, ne z karty, takže dvě
 * schválené karty téže platby z téže zprávy zapíšou platbu jednou; jiná zpráva je nová platba.
 */

/** @return array{0: Company, 1: string, 2: string} firma, vlastník a doklad na 2 375 Kč */
function paymentCommandScene(): array
{
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $document = DocumentDrafts::create($company);
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));

    return [$company, $owner->id, $document];
}

/** Schválí kartu `$proposalId` s příkazem platby a příkaz provede, jak by ho provedlo vyřízení karty. */
function approvePaymentCard(Company $company, string $owner, string $proposalId, array $input): Result
{
    $approved = new ApprovedCommand($company->id, $owner, $proposalId, 'hash', new SubjectRef('job', (string) Str::uuid7()), $input, ['decision' => 'approve'], "proposal:{$proposalId}:command");
    $command = app(RecordPaymentCommand::class);

    return CompanyContext::run($company->id, fn () => $command->execute($command->actor($approved), $approved));
}

function paymentInput(string $document, ?int $amount, string $message): array
{
    return ['document_id' => $document, 'amount' => $amount, 'told_at' => now()->subMinute()->utc()->toAtomString(), 'message_id' => $message];
}

it('dvě schválené karty téže platby z téže zprávy zapíšou platbu jednou', function () {
    [$company, $owner, $document] = paymentCommandScene();
    $input = paymentInput($document, 100000, (string) Str::uuid7());

    $first = approvePaymentCard($company, $owner, (string) Str::uuid7(), $input);
    $second = approvePaymentCard($company, $owner, (string) Str::uuid7(), $input);

    expect($first->ok())->toBeTrue()
        ->and($second->ok())->toBeTrue()
        ->and($second->data['payment_id'] ?? null)->toBe($first->data['payment_id'])
        ->and(CompanyActions::count($company, 'payments'))->toBe(1);
});

it('táž částka z jiné zprávy je nová platba', function () {
    [$company, $owner, $document] = paymentCommandScene();

    approvePaymentCard($company, $owner, (string) Str::uuid7(), paymentInput($document, 100000, (string) Str::uuid7()));
    approvePaymentCard($company, $owner, (string) Str::uuid7(), paymentInput($document, 100000, (string) Str::uuid7()));

    expect(CompanyActions::count($company, 'payments'))->toBe(2)
        ->and(CompanyContext::run($company->id, fn () => (int) DB::table('payment_allocations')->sum('amount')))->toBe(200000);
});

it('platbu zapíše řemeslník, který kartu schválil', function () {
    [$company, $owner, $document] = paymentCommandScene();

    approvePaymentCard($company, $owner, (string) Str::uuid7(), paymentInput($document, null, (string) Str::uuid7()));

    expect(CompanyContext::run($company->id, fn () => DB::table('payments')->value('told_by')))->toBe($owner);
});

it('vstup karty mimo doklad, částku, čas a zprávu příkaz odmítne', function (array $extra) {
    [$company, , $document] = paymentCommandScene();
    $input = [...paymentInput($document, null, (string) Str::uuid7()), ...$extra];

    CompanyContext::run($company->id, fn () => app(RecordPaymentCommand::class)->validate($input, new SubjectRef('job', (string) Str::uuid7())));
})->with([
    'cizí pole' => [['source' => 'bank']],
    'částka jako text' => [['amount' => '1000']],
])->throws(Rejection::class);

it('karta přeplatku nemá text: po změně dokladu už nejde zapsat', function () {
    [$company, , $document] = paymentCommandScene();

    expect(CompanyContext::run($company->id, fn () => app(RecordPaymentCommand::class)->text(paymentInput($document, 250000, (string) Str::uuid7()))))->toBeNull();
});
