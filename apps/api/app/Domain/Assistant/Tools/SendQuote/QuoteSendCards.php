<?php

namespace App\Domain\Assistant\Tools\SendQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;

/**
 * Karty „Poslat nabídku?“ (`send_quote`, #1531) na subjektu tahu: založení nad poslední verzí nabídky s kanálem, kterým
 * po souhlasu odejde odkaz zákazníkovi ({@see QuoteSentMessage::input()}, #1530), a stažení karty,
 * kterou nová verze konceptu předběhla. Na jednu nabídku čeká nejvýš jedna karta: nová nahradí čekající
 * (`REPLACING quote_id`, {@see CommandCards}), stejná nevznikne podruhé. Karta, kterou by odeslání odmítlo, nevznikne
 * a Bára dostane důvod a co s ním ({@see self::HINTS}).
 */
final readonly class QuoteSendCards
{
    /** Nová karta nahradí čekající kartu téže nabídky. */
    public const array REPLACING = ['quote_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_PROPOSED = 'Karta k odeslání nabídky nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_QUOTE = 'nabídku s tímhle quote_id ve firmě nenajdu. Pošli quote_id z výsledku draft_quote.';

    /**
     * Co Bára s důvodem udělá, podle kódu odmítnutí karty; kód bez věty nic nepřidá, důvod sám dostane vždy.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const array HINTS = [
        'quote_incomplete' => ' Zeptej se řemeslníka na sazbu DPH u položek s odhadem a pošli draft_quote znovu s quote_id, všemi položkami a u těchto s vat_code; pak zavolej send_quote znovu.',
        'quote_validity_lapsed' => ' Zeptej se řemeslníka, na jak dlouho má nabídka platit, a pošli draft_quote znovu s quote_id, všemi položkami a valid_days; pak zavolej send_quote znovu.',
        'quote_closed' => ' Řekni to řemeslníkovi a nabídni mu novou nabídku téže zakázky (draft_quote s job_id, bez quote_id).',
    ];

    /** Stažená karta předběhnutá novou verzí. TODO(#746): změna textu pro model bez evalu. */
    public const string STALE_WITHDRAWN = ' Kartu k odeslání předchozí verze téhle nabídky jsem stáhla; když ji má řemeslník poslat, zavolej send_quote znovu.';

    private const string FAILED = 'Karta k odeslání nabídky nešla založit';

    public function __construct(private CommandCards $cards, private SendQuoteCommand $command, private QuoteSentMessage $message) {}

    /** Karta odeslání nabídky `$quoteId` v její dnešní verzi s textem karty pro model, nebo proč nevznikla. */
    public function raise(ToolCall $call, ToolRun $run, string $quoteId): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($run, $quoteId): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $quote = Quote::query()->find($quoteId);
            if ($quote === null) {
                return ToolOutcome::error(self::NOT_PROPOSED.self::NO_QUOTE);
            }
            $input = ['quote_id' => $quote->id, 'expected_version' => $quote->version, ...$this->message->input($quote)];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SendQuoteCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }

    /**
     * Stáhne čekající karty odeslání nabídky `$quoteId` na subjektu tahu ke starší verzi, než je `$version` (úprava
     * konceptu je předběhla: souhlas by skončil konfliktem verze). Vrátí větu pro model, nebo prázdnou, když nebylo co
     * stáhnout; kartu, kterou řemeslník mezitím vyřídil, nechá být.
     */
    public function withdrawStale(ToolRun $run, string $quoteId, int $version): string
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $stale = CompanyContext::run($run->turn->companyId, fn () => CommandCards::pending($subject, SendQuoteCommand::NAME, ['quote_id' => [$quoteId]]))
            ->filter(fn (Proposal $card): bool => data_get($card->payload, 'command.input.expected_version') !== $version);
        $withdrawn = $stale->filter(fn (Proposal $card): bool => $this->cards->withdrawn($run, $card->id, '')?->isError === false);

        return $withdrawn->isEmpty() ? '' : self::STALE_WITHDRAWN;
    }
}
