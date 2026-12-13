<?php

namespace App\Domain\Proposals\CardLines\Invoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Úprava položek konceptu faktury z karty „Vystavit a poslat“ (`issue_invoice`, #1490). Položky z karty převede
 * {@see EditedInvoiceLines} a zapíše je tatáž akce jako faktura z věty a úprava větou ({@see ReviseInvoiceDraft}, #1487):
 * zastaralá verze je konflikt, vystavený doklad a neplatná položka nebo sazba odmítnutí akce. Stejné položky nic
 * nezapíšou a karta zůstane.
 *
 * Po zápisu se karta nahradí jako u faktury z věty (`InvoiceCards`, #1160): čekající karta se stáhne a nad novou verzí
 * konceptu vznikne nová se stejnými platebními podmínkami, výchozím kanálem zákazníka ({@see InvoiceCardInput}) a na
 * stejném subjektu; původní souhlas propadne. Kartu stahuje a zakládá parťák za řemeslníka jako v rozhovoru (stáhnout
 * návrh smí jen parťák). Když koncept teď vystavit nejde (`preview.blockers`), nová karta nevznikne a výsledek nese
 * důvody. Karta, kterou řemeslník mezitím vyřídil, vrátí odmítnutí a zápis položek se vrátí s ní (jedna transakce).
 */
final readonly class InvoiceCardLines implements CardLineEditor
{
    public function __construct(private Actions $actions, private Proposals $proposals, private IssueInvoiceCommand $command) {}

    public function name(): string
    {
        return IssueInvoiceCommand::NAME;
    }

    public function revise(Actor $tradesman, Proposal $card, int $expectedVersion, array $lines, string $idempotencyKey): RevisedCard
    {
        $input = data_get($card->payload, 'command.input');
        $draft = InvoiceCardInput::draft(data_get($input, 'document_id'));
        $stored = DraftLines::of($draft);
        $edited = EditedInvoiceLines::of($stored, $lines);
        $action = new ReviseInvoiceDraft($draft->id, $expectedVersion, $edited);
        // Vyřízená karta jde dál: odmítne ji až stažení a zápis se vrátí.
        if ($expectedVersion === $draft->version && $card->status === ProposalStatus::Pending && ! EditedInvoiceLines::changes($stored, $edited)) {
            return RevisedCard::revised($action, $draft->version, $card->id);
        }

        // Zápis i nahrazení karty v jedné transakci: odmítnutí po zápisu (karta mezitím vyřízená) vrátí i zápis položek.
        // Transakce požadavku to nezaručí, výjimku vykreslí na odpověď už router uvnitř ní.
        return CompanyContext::run((string) $tradesman->companyId, fn (): RevisedCard => $this->replace($tradesman, $card, $draft, $action, $idempotencyKey));
    }

    /** @throws Rejection */
    private function replace(Actor $tradesman, Proposal $card, Document $draft, ReviseInvoiceDraft $action, string $idempotencyKey): RevisedCard
    {
        $revised = $this->actions->run($tradesman, $action, $idempotencyKey);
        if (! $revised->ok()) {
            return RevisedCard::failed($action, $revised);
        }
        $assistant = Actor::assistantFor((string) $tradesman->companyId, (string) $tradesman->id);
        self::assertOk($this->proposals->withdraw($assistant, $card->id, "{$idempotencyKey}:withdraws:{$card->id}"));
        $draft->refresh();
        [$method, $dueDays, $account] = self::terms(data_get($card->payload, 'command.input'));
        $next = InvoiceCardInput::of($draft, $method, $dueDays, $account, InvoiceCardInput::defaultChannel($draft));
        /** @var list<array{code: string, reason: string}> $blockers */
        $blockers = $next['preview']['blockers'] ?? [];
        if ($blockers !== []) {
            return RevisedCard::revised($action, $draft->version, null, $blockers);
        }
        $payload = ['text' => $this->command->text($next), 'command' => ['type' => IssueInvoiceCommand::NAME, 'input' => $next]];
        $raised = $this->proposals->raise($assistant, new RaiseProposal(ApprovalType::NAME, $card->subject_type, $card->subject_id, $payload, "{$idempotencyKey}:card"));
        self::assertOk($raised);
        $proposalId = $raised->data['proposal_id'] ?? null;

        return RevisedCard::revised($action, $draft->version, is_string($proposalId) ? $proposalId : throw new LogicException('Založení karty nevrátilo její ID.'));
    }

    /**
     * Platební podmínky uložené karty (způsob platby, lhůta, účet), jak je ověřilo její založení. Totéž čte
     * `InvoiceTerms::ofCard()` v rozhovoru; tady bez objektu podmínek nástrojů, ať návrhy nezávisí na parťákovi.
     *
     * @return array{0: PaymentMethod, 1: int, 2: string|null}
     */
    private static function terms(mixed $input): array
    {
        $method = data_get($input, 'payment_method');
        $method = is_string($method) ? PaymentMethod::tryFrom($method) : null;
        $days = data_get($input, 'due_days');
        $account = data_get($input, 'bank_account_id');
        if ($method === null || ! is_int($days) || ($account !== null && ! is_string($account))) {
            throw new LogicException('Uložená karta faktury nemá platební podmínky.');
        }

        return [$method, $days, $account];
    }

    /** @throws Rejection neúspěch kroku po zápisu položek, ať se zápis vrátí */
    private static function assertOk(Result $result): void
    {
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode($result->outcome->value), (string) $result->reason);
        }
    }
}
