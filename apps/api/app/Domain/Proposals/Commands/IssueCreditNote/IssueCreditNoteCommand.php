<?php

namespace App\Domain\Proposals\Commands\IssueCreditNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Text\Blank;
use Illuminate\Support\Str;

/**
 * Karta „Vystav dobropis“ (#54, část B1): dobropis k vystavené faktuře řemeslník schválí podpisem zařízení
 * a vystaví ho {@see IssueCreditNote} za něj. Vstup je koncept dobropisu a jeho verze, opravy, částka k úhradě,
 * důvod opravy a lhůta, tedy totéž, co podepisuje přímé vystavení. Návrh, který by nešel vystavit (koncept se
 * mezitím změnil, oprava přes fakturu, jiná částka), nevznikne; všechno ověří tatáž kontrola jako vystavení
 * ({@see IssueCreditNote::prepared()}). Text karty skládá ze vstupu ({@see ComposesText}), takže nemůže říkat jinou
 * částku nebo důvod, než jaký se vystaví.
 *
 * Podpis vždy (`requiresSignature`): dobropis vrací zákazníkovi peníze a povolení oblasti ho nenahradí (#275).
 * TODO(#272): PDF dobropisu ke kartě a ke zprávě zákazníkovi; TODO(#277): odeslání dobropisu e-mailem. Do té doby
 * karta jen vystaví (#54, část B3).
 */
final readonly class IssueCreditNoteCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'issue_credit_note';

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'vystavení dobropisu';
    }

    /**
     * „Vystavit dobropis na -650 Kč k faktuře 2026000015? Důvod opravy: „Účtováno o hodinu víc.“ K úhradě pak zbude
     * 14 480 Kč.“ Částka a důvod ze vstupu, číslo faktury a zbytek k úhradě z dokladů.
     *
     * @throws Rejection
     */
    public function text(array $input): ?string
    {
        $id = $input['document_id'] ?? null;
        $document = is_string($id) && Str::isUuid($id) ? Document::query()->find($id) : null;
        $invoice = $document?->original_document_id === null ? null : Document::query()->find($document->original_document_id);
        $payable = $input['payable'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? Blank::trimToNull($input['reason']) : null;
        if ($invoice === null || $invoice->state !== Document::ISSUED || ! is_int($payable) || $reason === null) {
            return null;
        }

        return sprintf(
            'Vystavit dobropis na %s k faktuře %s? Důvod opravy: „%s“ K úhradě pak zbude %s.',
            SpokenAmount::of($payable),
            IssuedPayment::of($invoice)->documentNumber,
            $reason,
            SpokenAmount::of(ExactAmount::sum([DocumentBilling::outstanding($invoice), $payable])),
        );
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['document_id', 'expected_version', 'corrections', 'payable', 'reason', 'due_days'], [], self::CODE);
        $id = (string) PayloadFields::id($input, 'document_id', self::CODE);
        $version = PayloadFields::count($input, 'expected_version', self::CODE);
        $payable = is_int($input['payable']) ? $input['payable'] : throw new Rejection(self::CODE, 'Pole payable musí být celé číslo v haléřích.');
        $reason = is_string($input['reason']) ? $input['reason'] : throw new Rejection(self::CODE, 'Pole reason musí být text.');

        $document = Document::query()->find($id) ?? throw new Rejection(self::CODE, 'Koncept dobropisu neexistuje.');
        if ($document->version !== $version) {
            throw new Rejection('stale_version', 'Koncept dobropisu se mezitím změnil.');
        }
        IssueCreditNote::prepared($document, Corrections::from($input['corrections'], self::CODE), $payable, $reason, PayloadFields::count($input, 'due_days', self::CODE), Company::current()->today());
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, IssueCreditNote::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
