<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Invoices;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\PricedLines;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Fixtures\Signing\SeedSigner;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Units\Unit;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;

/**
 * `fixtures.invoices`: faktury, které řemeslník z `fixtures.member` k zakázce z `fixtures.jobs` (`job` je její pořadí)
 * s podpisem vystavil ({@see IssueDocument}): převodem s výchozí lhůtou, nezaplacené. `at` je chvíle vystavení
 * ({@see SeedTime}), řádky popisuje {@see PricedLines}. Údaje firmy, bez kterých faktura vystavit nejde, doplní
 * {@see SeedCompanyBilling}. ID faktur zapíše do seedu světa.
 *
 * ```yaml
 * invoices:
 *   - {job: 0, at: '-5 days 10:00', lines: [{name: Oprava odpadu, price: 240000}]}
 * ```
 */
final readonly class InvoicesFixture implements Fixture
{
    public function __construct(private Actions $actions, private SeedSigner $signer, private SeedCompanyBilling $billing) {}

    public function name(): string
    {
        return 'invoices';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $invoices = array_map(function (mixed $value): array {
            $invoice = Shape::map($value, 'fixtures.invoices', ['job', 'at', 'lines']);

            return [
                'job' => Shape::int($invoice['job'] ?? null, 'fixtures.invoices.job', 0, 0) ?? 0,
                'at' => SeedTime::parse($invoice['at'] ?? null, 'fixtures.invoices.at'),
                'lines' => PricedLines::parse($invoice['lines'] ?? null, 'fixtures.invoices.lines'),
            ];
        }, Shape::list($config, 'fixtures.invoices', allowEmpty: false));

        return function (TurnWorld $world) use ($invoices): void {
            try {
                $this->seed($world, $invoices);
            } catch (Rejection $rejection) {
                throw new RuntimeException("Fakturu z `fixtures.invoices` nešlo vystavit: {$rejection->getMessage()}", previous: $rejection);
            }
        };
    }

    /**
     * @param  list<array{job: int, at: CarbonImmutable|null, lines: non-empty-list<array{name: string, quantity: string, unit: Unit, price: int}>}>  $invoices
     *
     * @throws Rejection
     */
    private function seed(TurnWorld $world, array $invoices): void
    {
        $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.invoices` potřebují řemeslníka z `fixtures.member`.');
        $this->billing->complete($world, $member);
        foreach ($invoices as $invoice) {
            $jobId = $world->seeds->id('jobs', $invoice['job']) ?? throw new RuntimeException("`fixtures.invoices` odkazují na zakázku {$invoice['job']}, kterou `fixtures.jobs` nezaložily.");
            $world->seeds->add($this->name(), SeedTime::during($invoice['at'], fn (): string => $this->issue($world, $member, $jobId, $invoice['lines'])));
        }
    }

    /**
     * @param  non-empty-list<array{name: string, quantity: string, unit: Unit, price: int}>  $lines
     *
     * @throws Rejection
     */
    private function issue(TurnWorld $world, string $member, string $jobId, array $lines): string
    {
        $actor = Actor::tradesman($world->companyId, $member);
        $id = self::ok($this->actions->run($actor, new CreateDocumentDraft($jobId, 'invoice')))->data['document_id'] ?? null;
        if (! is_string($id)) {
            throw new RuntimeException('CreateDocumentDraft nevrátil ID konceptu.');
        }
        self::ok($this->actions->run($actor, new ReviseInvoiceDraft($id, $this->draft($world, $id)->version, array_map(
            fn (array $line): DraftLine => new DraftLine($line['name'], $line['quantity'], $line['unit'], $line['price'], null, 'said'),
            $lines,
        ))));
        $issue = $world->read(function () use ($id): IssueDocument {
            $draft = Document::query()->findOrFail($id);
            $content = DocumentContent::fromDraft($draft, Company::current()->today(), PaymentTerms::resolve(PaymentTerms::DEFAULT_METHOD, PaymentTerms::DEFAULT_DUE_DAYS, null));

            return IssueDocument::direct($id, $draft->version, $content->totals->payable, $content->digest());
        });
        $this->signer->during($member, fn (Closure $sign): Result => self::ok($this->actions->run($actor, $issue, signature: $sign($issue->signedMessage($actor)))));

        return $id;
    }

    private function draft(TurnWorld $world, string $id): Document
    {
        return $world->read(fn (): Document => Document::query()->findOrFail($id));
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException("Fakturu z `fixtures.invoices` nešlo vystavit: {$result->reason}");
    }
}
