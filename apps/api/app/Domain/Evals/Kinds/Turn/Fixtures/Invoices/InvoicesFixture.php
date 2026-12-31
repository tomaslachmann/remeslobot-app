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
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Background\OutboundDelivery;
use App\Domain\Evals\Kinds\Turn\Background\Rounds;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\PricedLines;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Signing\SeedSigner;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Units\Unit;
use App\Support\Time\DatabaseClock;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.invoices`: faktury, které řemeslník z `fixtures.member` k zakázce z `fixtures.jobs` (`job` je její pořadí)
 * s podpisem vystavil ({@see IssueDocument}): převodem s výchozí lhůtou, nezaplacené. `at` je chvíle vystavení
 * ({@see SeedTime}), řádky popisuje {@see PricedLines}. Údaje firmy, bez kterých faktura vystavit nejde, doplní
 * {@see SeedCompanyBilling}. ID faktur zapíše do seedu světa. S `sent: true` ji zákazník v tu chvíli i dostal: SMS
 * s odkazem odešla jako po souhlasu s kartou „Vystavit a poslat“, takže jeho faktura už pro něj není nový údaj.
 *
 * ```yaml
 * invoices:
 *   - {job: 0, at: '-5 days 10:00', sent: true, lines: [{name: Oprava odpadu, price: 240000}]}
 * ```
 */
final readonly class InvoicesFixture implements Fixture
{
    /** Nejvýš tolik kol odeslání: tiché hodiny a pak odeslání. */
    private const int MAX_ROUNDS = 5;

    public function __construct(
        private Actions $actions,
        private SeedSigner $signer,
        private SeedCompanyBilling $billing,
        private IssuedDocumentMessage $messages,
        private OutboundDelivery $delivery,
    ) {}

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
            $invoice = Shape::map($value, 'fixtures.invoices', ['job', 'at', 'sent', 'lines']);

            $sent = Shape::bool($invoice['sent'] ?? null, 'fixtures.invoices.sent', false);
            if ($sent && ($invoice['at'] ?? null) === null) {
                throw new InvalidArgumentException('`fixtures.invoices.sent` potřebuje `at`: kdy faktura zákazníkovi odešla.');
            }

            return [
                'job' => Shape::int($invoice['job'] ?? null, 'fixtures.invoices.job', 0, 0) ?? 0,
                'at' => SeedTime::parse($invoice['at'] ?? null, 'fixtures.invoices.at'),
                'sent' => $sent,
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
     * @param  list<array{job: int, at: CarbonImmutable|null, sent: bool, lines: non-empty-list<array{name: string, quantity: string, unit: Unit, price: int}>}>  $invoices
     *
     * @throws Rejection
     */
    private function seed(TurnWorld $world, array $invoices): void
    {
        $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.invoices` potřebují řemeslníka z `fixtures.member`.');
        $this->billing->complete($world, $member);
        foreach ($invoices as $invoice) {
            $jobId = $world->seeds->id('jobs', $invoice['job']) ?? throw new RuntimeException("`fixtures.invoices` odkazují na zakázku {$invoice['job']}, kterou `fixtures.jobs` nezaložily.");
            $id = SeedTime::during($invoice['at'], fn (): string => $this->issue($world, $member, $jobId, $invoice['lines']));
            if ($invoice['sent']) {
                SeedTime::during($invoice['at'], fn () => DatabaseClock::during($invoice['at'], fn () => $this->send($world, $member, $id)));
            }
            $world->seeds->add($this->name(), $id);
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

    private function send(TurnWorld $world, string $member, string $id): void
    {
        $document = $this->draft($world, $id);
        $this->messages->resend(Actor::tradesman($world->companyId, $member), $document, 'sms', IssuedMessageKey::of($document), SendWhen::ByRules);
        Rounds::untilIdle(self::MAX_ROUNDS, fn (): int => $this->delivery->deliver($world), 'Faktura z `fixtures.invoices` po %d kolech pořád čeká na odeslání.');
        if ($world->read(fn () => RoomMessage::query()->where('idempotency_key', IssuedMessageKey::of($document))->first()?->status) !== OutboundStatus::Sent) {
            throw new RuntimeException('Faktura z `fixtures.invoices` zákazníkovi neodešla.');
        }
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
