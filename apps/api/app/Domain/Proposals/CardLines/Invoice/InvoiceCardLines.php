<?php

namespace App\Domain\Proposals\CardLines\Invoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\CardLines\Replacement\CardReplacement;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Úprava položek konceptu faktury z karty „Vystavit a poslat“ (`issue_invoice`, #1490). Položky z karty převede
 * {@see EditedInvoiceLines} a zapíše je tatáž akce jako faktura z věty a úprava větou ({@see ReviseInvoiceDraft}, #1487):
 * zastaralá verze je konflikt, vystavený doklad a neplatná položka nebo sazba odmítnutí akce. Stejné položky nic
 * nezapíšou a karta zůstane.
 *
 * Po zápisu se karta nahradí ({@see CardReplacement}, {@see ReplaceEditedCard}): nad novou verzí konceptu vznikne
 * nástupce se stejnými platebními podmínkami, výchozím kanálem zákazníka ({@see InvoiceCardInput}) a na stejném
 * subjektu; původní souhlas propadne. Když koncept teď vystavit nejde (`preview.blockers`), nová karta nevznikne a výsledek nese
 * důvody. Karta, kterou řemeslník mezitím vyřídil, vrátí odmítnutí a zápis položek se vrátí s ní (jedna transakce).
 */
final readonly class InvoiceCardLines implements CardLineEditor
{
    public function __construct(private Actions $actions, private CardReplacement $cards, private IssueInvoiceCommand $command) {}

    public function name(): string
    {
        return IssueInvoiceCommand::NAME;
    }

    public function revise(Actor $tradesman, Proposal $card, int $expectedVersion, array $lines, string $idempotencyKey): RevisedCard
    {
        $input = data_get($card->payload, 'command.input');
        $draft = InvoiceCardInput::draft(data_get($input, 'document_id'));
        $stored = DraftLines::of($draft);
        // Zastaralá verze je konflikt dřív než ostatní pravidla: jiný počet položek nad změněným konceptem (Bára mezitím
        // položku přidala) pošle akci uložené položky a ta vrátí konflikt, ať aplikace načte aktuální kartu (review #1986 S2).
        $stale = $expectedVersion !== $draft->version && count($lines) !== count($stored);
        $edited = $stale ? $stored : EditedInvoiceLines::of($stored, $lines);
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
        $version = CardReplacement::version($revised);
        [$method, $dueDays, $account] = InvoiceCardInput::termsOf(data_get($card->payload, 'command.input')) ?? throw new LogicException('Uložená karta faktury nemá platební podmínky.');
        $next = InvoiceCardInput::of($draft->refresh(), $method, $dueDays, $account, InvoiceCardInput::defaultChannel($draft));
        /** @var list<array{code: string, reason: string}> $blockers */
        $blockers = $next['preview']['blockers'] ?? [];
        // Stažení nese důvod: Bára dostane záznam o úpravě v rozhovoru řemeslníka (#2055), nová karta odkaz na starou.
        if ($blockers !== []) {
            $this->cards->withdraw($tradesman, $card, $blockers, $idempotencyKey);

            return RevisedCard::revised($action, $version, null, $blockers);
        }
        $proposalId = $this->cards->replace($tradesman, $card, (string) $this->command->text($next), new CommandCall(IssueInvoiceCommand::NAME, $next), $idempotencyKey);

        return RevisedCard::revised($action, $version, $proposalId);
    }
}
