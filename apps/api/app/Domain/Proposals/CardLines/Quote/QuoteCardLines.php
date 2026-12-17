<?php

namespace App\Domain\Proposals\CardLines\Quote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\CardLines\Invoice\EditedInvoiceLines;
use App\Domain\Proposals\CardLines\Replacement\CardReplacement;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\Quotes\QuoteCardTarget;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;

/**
 * Úprava položek nabídky z karty „Poslat nabídku?“ (`send_quote`, #1536, story #47). Položky z karty převede
 * {@see EditedInvoiceLines} (tatáž pravidla jako u faktury: jen upravit, ne přidat ani odebrat; přepsaná cena položky
 * z ceníku je řečená cena), ocení je {@see DraftLines} stejně jako úprava větou (nástroj `draft_quote`) a zapíše tatáž
 * akce {@see EditQuote}: zastaralá verze je konflikt, přijatá nabídka `quote_closed`, neplatná položka nebo sazba
 * odmítnutí. Součty spočítá jen zápis verze (`QuoteContent`, `DocumentTotals`). Den plnění je dnešek firmy jako
 * u úpravy větou; platnost a způsob platby zůstanou z upravované verze. Stejné položky nic nezapíšou a karta zůstane.
 *
 * Po zápisu se karta nahradí ({@see CardReplacement}) kartou „Poslat nabídku?“ nad novou verzí s výchozím kanálem
 * zákazníka ({@see QuoteSentMessage::input()}), stejně jako ji zakládá Bára; původní souhlas propadne. Kartu, kterou by
 * odeslání odmítlo (třeba uplynulá platnost), založení odmítne a zápis položek se s ní vrátí (jedna transakce): úprava
 * bez karty k odeslání by nechala nabídku tiše v konceptu. Kartu slevy z odeslané verze stáhne až odeslání nové verze
 * (`WithdrawStaleDiscountCards`), dokud koncept nad ní je, slevu do ní zapsat nejde (`DiscountQuoteCommand`).
 */
final readonly class QuoteCardLines implements CardLineEditor
{
    public function __construct(private Actions $actions, private CardReplacement $cards, private SendQuoteCommand $command, private QuoteSentMessage $message) {}

    public function name(): string
    {
        return SendQuoteCommand::NAME;
    }

    public function revise(Actor $tradesman, Proposal $card, int $expectedVersion, array $lines, string $idempotencyKey): RevisedCard
    {
        $quote = QuoteCardTarget::quote(data_get($card->payload, 'command.input.quote_id')) ?? throw new Rejection('invalid_payload', QuoteCardTarget::GONE);
        $revision = $quote->latestRevision();
        $stored = DraftLines::ofRevision($revision);
        // Konečný stav má přednost před konfliktem verze (jako u karty, `QuoteCardTarget::assertTarget()`): přijatá
        // nabídka jde do akce s aktuální verzí a beze změny položek, ať ji odmítne `quote_closed` sama akce. Zastaralá
        // verze s jiným počtem položek (Bára mezitím položku přidala) pošle uložené položky a akce vrátí konflikt.
        $closed = $quote->state === Quote::ACCEPTED;
        $version = $closed ? $quote->version : $expectedVersion;
        $edited = $closed || ($version !== $quote->version && count($lines) !== count($stored)) ? $stored : EditedInvoiceLines::of($stored, $lines);
        $action = new EditQuote($quote->id, $version, self::content($edited, $revision));
        // Vyřízená karta jde dál: odmítne ji až stažení a zápis se vrátí.
        if ($version === $quote->version && ! $closed && $card->status === ProposalStatus::Pending && ! EditedInvoiceLines::changes($stored, $edited)) {
            return RevisedCard::revised($action, $quote->version, $card->id);
        }

        // Zápis i nahrazení karty v jedné transakci: odmítnutí po zápisu (karta mezitím vyřízená, karta k odeslání
        // nejde založit) vrátí i zápis položek.
        return CompanyContext::run((string) $tradesman->companyId, fn (): RevisedCard => $this->replace($tradesman, $card, $action, $idempotencyKey));
    }

    /**
     * Obsah nové verze z položek `$lines`, oceněných jako úprava větou, s platností a způsobem platby verze `$revision`.
     *
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection odmítnutí položky nebo sazby ({@see DraftLines::priced()})
     */
    private static function content(array $lines, QuoteRevision $revision): QuoteContent
    {
        $prices = CompanyPrices::current([]);

        return DraftLines::priced($lines, $prices, $prices->taxableDate, PaymentMethod::from($revision->payment_method))->quoteContent($revision->valid_until);
    }

    /** @throws Rejection */
    private function replace(Actor $tradesman, Proposal $card, EditQuote $action, string $idempotencyKey): RevisedCard
    {
        $written = $this->actions->run($tradesman, $action, $idempotencyKey);
        if (! $written->ok()) {
            return RevisedCard::failed($action, $written);
        }
        $version = CardReplacement::version($written);
        $input = ['quote_id' => $action->quoteId, 'expected_version' => $version, ...$this->message->input(Quote::query()->findOrFail($action->quoteId))];
        $proposalId = $this->cards->replace($tradesman, $card, (string) $this->command->text($input), new CommandCall(SendQuoteCommand::NAME, $input), $idempotencyKey);

        return RevisedCard::revised($action, $version, $proposalId);
    }
}
