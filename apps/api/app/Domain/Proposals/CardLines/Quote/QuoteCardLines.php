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
use App\Domain\Proposals\CardLines\Lines\EditedCardLines;
use App\Domain\Proposals\CardLines\Replacement\CardReplacement;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\Quotes\QuoteCardTarget;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;

/**
 * Úprava položek nabídky z karty „Poslat nabídku?“ (`send_quote`, #1536, story #47). Položky z karty převede
 * {@see EditedCardLines} (tatáž pravidla jako u faktury: jen upravit, ne přidat ani odebrat; přepsaná cena položky
 * z ceníku je řečená cena), ocení je {@see DraftLines} stejně jako úprava větou (nástroj `draft_quote`) a zapíše tatáž
 * akce {@see EditQuote}: zastaralá verze je konflikt, přijatá nabídka `quote_closed`, neplatná položka nebo sazba
 * odmítnutí. Součty spočítá jen zápis verze (`QuoteContent`, `DocumentTotals`). Den plnění je dnešek firmy jako
 * u úpravy větou; platnost a způsob platby zůstanou z upravované verze. Stejné položky nic nezapíšou a karta zůstane.
 *
 * Po zápisu se karta nahradí ({@see CardReplacement}) kartou „Poslat nabídku?“ nad novou verzí s výchozím kanálem
 * zákazníka ({@see QuoteSentMessage::input()}), stejně jako ji zakládá Bára; původní souhlas propadne. Kartu, kterou by
 * odeslání teď odmítlo (třeba uplynulá platnost), nahradí stejné pravidlo jako u faktury: položky zůstanou zapsané,
 * karta se jen stáhne a výsledek nese důvody ověření příkazu `send_quote` (`blockers`); Bára se o úpravě dozví záznamem
 * ve stažení (#2055). Kartu slevy z odeslané verze stáhne až odeslání nové verze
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
        // Konečný stav a zastaralá verze mají přednost před vším ostatním (jako u karty, `QuoteCardTarget::assertTarget()`):
        // přijatá nabídka jde do akce s aktuální verzí, zastaralá se svou, a obě odmítne `Quote::forChange` dřív, než sáhne
        // na obsah (`quote_closed`, konflikt). Zastaralá verze s jiným počtem položek (Bára mezitím položku přidala) pošle
        // uložené položky. Odmítnutí položky nebo sazby (třeba změna sazby DPH) proto 409 ani `quote_closed` nepředběhne
        // (review #2104 L4); zastaralá verze se přesto oceňuje, ať opakování se stejným klíčem složí tutéž akci.
        $closed = $quote->state === Quote::ACCEPTED;
        $version = $closed ? $quote->version : $expectedVersion;
        $stale = $version !== $quote->version;
        $edited = $closed || ($stale && count($lines) !== count($stored)) ? $stored : EditedCardLines::of($stored, $lines);
        $action = new EditQuote($quote->id, $version, $closed ? self::unwritten($revision) : self::content($edited, $revision, $stale));
        // Vyřízená karta jde dál: odmítne ji až stažení a zápis se vrátí.
        if (! $closed && ! $stale && $card->status === ProposalStatus::Pending && ! EditedCardLines::changes($stored, $edited)) {
            return RevisedCard::revised($action, $quote->version, $card->id);
        }

        // Zápis i nahrazení karty v jedné transakci: odmítnutí po zápisu (karta mezitím vyřízená) vrátí i zápis položek.
        return CompanyContext::run((string) $tradesman->companyId, fn (): RevisedCard => $this->replace($tradesman, $card, $action, $idempotencyKey));
    }

    /**
     * Obsah nové verze z položek `$lines`, oceněných jako úprava větou, s platností a způsobem platby verze `$revision`.
     * U zastaralé verze (`$stale`) odmítnutí položky nebo sazby vrátí obsah, který akce nezapíše: konflikt má přednost.
     *
     * @param  list<DraftLine>  $lines
     *
     * @throws Rejection odmítnutí položky nebo sazby ({@see DraftLines::priced()})
     */
    private static function content(array $lines, QuoteRevision $revision, bool $stale): QuoteContent
    {
        $prices = CompanyPrices::current([]);
        try {
            return DraftLines::priced($lines, $prices, $prices->taxableDate, PaymentMethod::from($revision->payment_method))->quoteContent($revision->valid_until);
        } catch (Rejection $rejection) {
            return $stale ? self::unwritten($revision) : throw $rejection;
        }
    }

    /**
     * Obsah akce, kterou `Quote::forChange` odmítne dřív, než ho zapíše (přijatá nabídka, zastaralá verze). Bez položek:
     * kdyby ho přece jen zapisovala, odmítne ho zápis verze (`quote_lines_required`), nikdy nezapíše nic.
     */
    private static function unwritten(QuoteRevision $revision): QuoteContent
    {
        return new QuoteContent([], $revision->price_basis, $revision->taxable_date, $revision->valid_until, PaymentMethod::from($revision->payment_method));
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

        return $this->cards->settle($tradesman, $card, $action, $version, $this->blockers($input, $card), (string) $this->command->text($input), new CommandCall(SendQuoteCommand::NAME, $input), $idempotencyKey);
    }

    /**
     * Proč kartu `$input` teď nejde založit: totéž ověření příkazu `send_quote` jako při jejím založení v rozhovoru
     * (třeba uplynulá platnost `quote_validity_lapsed`), ve tvaru důvodů faktury (`blockers`).
     *
     * @param  array<string, mixed>  $input
     * @return list<array{code: string, reason: string}>
     */
    private function blockers(array $input, Proposal $card): array
    {
        try {
            $this->command->validate($input, new SubjectRef($card->subject_type, $card->subject_id));
        } catch (Rejection $rejection) {
            return [['code' => $rejection->reasonCode, 'reason' => $rejection->getMessage()]];
        }

        return [];
    }
}
