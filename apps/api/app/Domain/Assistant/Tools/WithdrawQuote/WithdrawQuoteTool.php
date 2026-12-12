<?php

namespace App\Domain\Assistant\Tools\WithdrawQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\Quote;

/**
 * Stažení odeslané nabídky z věty řemeslníka `withdraw_quote(quote_id)` (#1541, story #47 UC-8): „stáhni tu nabídku pro
 * Nováka“. Odeslanou nabídku najde Bára v `list_records` (kind quotes, state sent); když jich je víc a ze slov není jasné
 * kterou, zeptá se. Kód založí kartu „Stáhnout nabídku?“ ({@see WithdrawQuoteCommand}) nad dnešní verzí nabídky, stejnou
 * kostrou jako `send_quote` ({@see CommandCards}): na jednu nabídku čeká nejvýš jedna karta (`REPLACING quote_id`) a
 * výsledek nese text karty. Karta, kterou by stažení odmítlo (přijatá nabídka, koncept…), nevznikne a Bára dostane důvod.
 *
 * Třída nástroje je založení karty: stažení je bez oblasti (`WithoutArea`, #1839), takže ho žádná dohoda nepustí a vždy
 * ho schvaluje řemeslník. Zákazníkovi nástroj nic neposílá. Jen v režimu řemeslník; vlastníka od člena nerozlišuje.
 */
final readonly class WithdrawQuoteTool implements TurnTool
{
    public const string NAME = 'withdraw_quote';

    /** Nová karta nahradí čekající kartu téže nabídky. */
    public const array REPLACING = ['quote_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_PROPOSED = 'Karta ke stažení nabídky nevznikla: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_QUOTE = 'nabídku s tímhle quote_id ve firmě nenajdu. Odeslané nabídky ukáže list_records s kind quotes a state sent.';

    /**
     * Co Bára s důvodem udělá, podle kódu odmítnutí karty; kód bez věty nic nepřidá, důvod sám dostane vždy.
     * TODO(#746): změna textu pro model bez evalu.
     */
    public const array HINTS = [
        'quote_closed' => ' Řekni řemeslníkovi, že zákazník nabídku už přijal, a nic dalšího nestahuj.',
        'quote_not_withdrawable' => ' Nic se nestáhlo. Řekni řemeslníkovi, v jakém stavu nabídka je (ukáže ho list_records s kind quotes): koncept zákazník nikdy nedostal.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne stáhnout cenovou nabídku, kterou zákazník už dostal, když ti řemeslník řekl, ať ji stáhneš. '
        .'Zákazník ji pak nepřijme a v odkazu uvidí, že neplatí. '
        .'Pošli quote_id odeslané nabídky: odeslané nabídky ukáže list_records s kind quotes a state sent. Když jich je víc a z jeho slov není jasné, kterou myslí, zeptej se ho. '
        .'Nabídka se nestáhne hned, až po jeho souhlasu. '.CardAnswerHints::ON_CARD_OR_HERE.' Dokud neschválí, neříkej, že je stažená. '
        .'Zákazníkovi stažení samo nic nepošle; napiš mu o něm jen, když ti to řemeslník řekne.';

    private const string FAILED = 'Karta ke stažení nabídky nešla založit';

    public function __construct(private CommandCards $cards, private WithdrawQuoteCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'quote_id' => ['type' => 'string', 'description' => 'ID odeslané nabídky z výsledku list_records (nebo adresa quotes/…).'],
            ],
            'required' => ['quote_id'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj jen zakládá kartu; nabídku stáhne až příkaz po souhlasu řemeslníka.
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(QuoteJob::quoteIdOf($call), $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = QuoteJob::quoteIdOf($call);
        if ($id === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.self::NO_QUOTE);
        }

        return $this->cards->raise($call, $run, function () use ($run, $id): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $quote = Quote::query()->find($id);
            if ($quote === null) {
                return ToolOutcome::error(self::NOT_PROPOSED.self::NO_QUOTE);
            }
            $input = ['quote_id' => $quote->id, 'expected_version' => $quote->version];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(WithdrawQuoteCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
