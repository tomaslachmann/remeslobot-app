<?php

namespace App\Domain\Assistant\Tools\QuoteCards;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Karty nabídky na subjektu tahu (odeslání `send_quote` #1531, stažení `withdraw_quote` #1541): založení nad dnešní
 * verzí nabídky (`quote_id`, `expected_version` a vstup navíc podle příkazu) a úklid karet, které nová verze konceptu
 * předběhla. Na jednu nabídku čeká od jednoho příkazu nejvýš jedna karta: nová nahradí čekající (`REPLACING quote_id`,
 * {@see CommandCards}), stejná nevznikne podruhé. Karta, kterou by příkaz odmítl, nevznikne a Bára dostane důvod
 * a co s ním (věta podle kódu odmítnutí).
 */
final readonly class QuoteCards
{
    /** Nová karta nahradí čekající kartu téže nabídky. */
    public const array REPLACING = ['quote_id'];

    public function __construct(private CommandCards $cards) {}

    /**
     * Karta příkazu `$command` nad nabídkou `$quoteId` v její dnešní verzi s textem karty pro model, nebo proč nevznikla:
     * `$notProposed` a důvod (`$noQuote` bez nabídky, jinak důvod odmítnutí a věta z `$hints` podle jeho kódu).
     * `$extra` doplní vstup karty podle nabídky (kanál odkazu u odeslání).
     *
     * @param  array<string, string>  $hints
     * @param  (Closure(Quote): array<string, mixed>)|null  $extra
     */
    public function raise(ToolCall $call, ToolRun $run, string $quoteId, ComposesText $command, string $notProposed, string $noQuote, array $hints, string $failed, ?Closure $extra = null): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($run, $quoteId, $command, $notProposed, $noQuote, $hints, $extra): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $quote = Quote::query()->find($quoteId);
            if ($quote === null) {
                return ToolOutcome::error($notProposed.$noQuote);
            }
            $input = ['quote_id' => $quote->id, 'expected_version' => $quote->version, ...($extra === null ? [] : $extra($quote))];
            try {
                $command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error($notProposed.$rejection->getMessage().($hints[$rejection->reasonCode] ?? ''));
            }

            return new Deferral($subject, (string) $command->text($input), new CommandCall($command->name(), $input));
        }, $failed, self::REPLACING, cardInResult: true);
    }

    /**
     * Stáhne čekající karty nabídky `$quoteId` na subjektu tahu ke starší verzi, než je `$version` (úprava konceptu je
     * předběhla: souhlas by skončil konfliktem verze), pro každý příkaz z `$said` (jméno příkazu → věta pro model).
     * Vrátí věty příkazů, u kterých bylo co stáhnout; kartu, kterou řemeslník mezitím vyřídil, nechá být.
     *
     * @param  array<string, string>  $said
     */
    public function withdrawStale(ToolRun $run, string $quoteId, int $version, array $said): string
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $sentences = '';
        foreach ($said as $command => $sentence) {
            $stale = CompanyContext::run($run->turn->companyId, fn () => CommandCards::pending($subject, $command, ['quote_id' => [$quoteId]]))
                ->filter(fn (Proposal $card): bool => data_get($card->payload, 'command.input.expected_version') !== $version);
            $withdrawn = $stale->filter(fn (Proposal $card): bool => $this->cards->withdrawn($run, $card->id, '')?->isError === false);
            $sentences .= $withdrawn->isEmpty() ? '' : $sentence;
        }

        return $sentences;
    }
}
