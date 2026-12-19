<?php

namespace App\Domain\Assistant\Tools\ProposeBankAccount;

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
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\BankAccountOperation;
use App\Domain\Assistant\Tools\ProposeBankAccount\Operations\BankAccountOperations;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Company\BankAccounts\InvalidIban;
use App\Domain\Company\BankAccounts\ToldAccountNumber;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Nástroj na bankovní účet firmy `propose_bank_account(operation, account_number, make_default)` (#1557, #1558):
 * Bára pošle číslo účtu nebo český IBAN, jak ho řekl řemeslník, a co s účtem udělat. Co se stane, určuje argument
 * `operation`: operace jsou moduly v registru {@see BankAccountOperations} (přidat nebo nastavit výchozí, zrušit),
 * nástroj jen najde tu pravou. Číslo ověří a IBAN dopočítá kód ({@see ToldAccountNumber}, {@see CzechAccountNumber}),
 * ne model; IBAN jiné země odmítne. Všechny karty chtějí vždy podpis zařízení, povolení oblasti ho nenahradí (zakladatel
 * 22. 11. 2026 v #271 rozhodl podpis u přidání a změny výchozího účtu; u zrušení je podpis převzatý z akce #1842
 * a čeká na jeho rozhodnutí). Jen v režimu řemeslník; zákazník účet nemění.
 *
 * Na firmu čeká nejvýš jedna karta každého příkazu: nová čekající nahradí. Dva účty v jedné větě tak dají jednu kartu
 * (druhou) a Bára dostane, který účet se stáhl, ať se na něj zeptá ({@see self::REPLACED_ACCOUNT}).
 *
 * TODO(#1561): případ v eval sadě (účet z věty, neplatné číslo, druhý účet a výchozí).
 */
final readonly class ProposeBankAccountTool implements TurnTool
{
    public const string NAME = 'propose_bank_account';

    public const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID = ' Řekni řemeslníkovi, že číslo nesedí, a zeptej se na něj znovu: číslo účtu s kódem banky, nebo IBAN.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REPLACED_ACCOUNT = 'Na kartě je teď jen účet %s, karta účtu %s se stáhla: najednou jde navrhnout jen jeden účet. '
        .'Řekni to řemeslníkovi a zeptej se, jestli chce i ten druhý; navrhni ho, až tuhle kartu vyřídí.';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi změnu bankovního účtu firmy, na který mu platí zákazníci. operation: %s. '
        .'Pošli číslo účtu nebo IBAN přesně, jak ho řekl řemeslník, nic nedopočítávej, a pošli ho hned: číslo ověří kód a řekne ti, jestli nesedí nebo na co se zeptat. Výchozí účet je ten, na který zákazníci platí a který je na fakturách a v QR platbě. '
        .'Zapíše se až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED.' Číslo účtu si nepamatuj, účty má firma a přečteš je přes list_bank_accounts.';

    public function __construct(private CommandCards $cards, private BankAccountOperations $operations) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $description = sprintf(self::DESCRIPTION, implode('; ', array_map(fn (BankAccountOperation $operation): string => $operation->description(), $this->operations->all())));

        return new Tool(self::NAME, $description, json_encode([
            'type' => 'object',
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => $this->operations->names(), 'description' => 'Co s účtem udělat.'],
                'account_number' => ['type' => 'string', 'maxLength' => 40, 'description' => 'Číslo účtu, jak ho řekl řemeslník: předčíslí-číslo/kód banky (předčíslí jen, když ho řekl), nebo český IBAN.'],
                'make_default' => ['type' => ['boolean', 'null'], 'description' => 'Jen u add. true: řemeslník řekl, že mají zákazníci platit na tenhle účet; false: řekl, ať ho jen přidáš; null: neřekl to, nehádej.'],
            ],
            'required' => ['operation', 'account_number'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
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
        // Operaci z výčtu hlídá schéma nástroje ještě před během.
        $name = $call->input['operation'] ?? null;
        $operation = $this->operations->get(is_string($name) ? $name : '');
        // Karta se skládá ve firmě tahu ({@see CommandCards::raise()}).
        $replaced = [];
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, $operation, &$replaced): Deferral|ToolOutcome {
            $proposal = self::proposal($operation, $call, $run);
            $replaced = $proposal instanceof Deferral ? self::otherAccounts($operation, $proposal) : [];

            return $proposal;
        }, self::FAILED, self::REPLACING, cardInResult: true);

        return $outcome->isError || $replaced === [] ? $outcome
            : $outcome->saying($outcome->text.' '.sprintf(self::REPLACED_ACCOUNT, $replaced[0], implode(', ', array_slice($replaced, 1))));
    }

    /**
     * Karta s příkazem, který vstup ověří sám.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection příkaz vstup odmítl
     */
    public static function card(ComposesText $command, array $input, SubjectRef $subject): Deferral
    {
        $command->validate($input, $subject);

        return new Deferral($subject, (string) $command->text($input), new CommandCall($command->name(), $input));
    }

    /** Karta operace pro řečený účet, nebo proč nevznikla. */
    private static function proposal(BankAccountOperation $operation, ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        try {
            $account = ToldAccountNumber::parse(is_string($call->input['account_number'] ?? null) ? $call->input['account_number'] : '');

            return $operation->proposal($account, $call, $subject);
        } catch (InvalidAccountNumber|InvalidIban $invalid) {
            return ToolOutcome::error(self::NOT_PROPOSED.$invalid->getMessage().self::INVALID);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
        }
    }

    /**
     * Účty čekajících karet téhož příkazu, které karta `$card` nahradí: nová první, pak stažené. Prázdné, když karta
     * účet nenese ({@see BankAccountOperation::shown()}) nebo jinou nenahrazuje.
     *
     * @return list<string>
     */
    private static function otherAccounts(BankAccountOperation $operation, Deferral $card): array
    {
        $account = $operation->shown($card->command->input);
        if ($account === null) {
            return [];
        }
        $others = CommandCards::pending($card->subject, $card->command->name, [])
            ->map(fn ($old): ?string => $operation->shown((array) data_get($old->payload, 'command.input', [])))
            ->filter(fn (?string $number): bool => $number !== null && $number !== $account)->values()->all();

        return $others === [] ? [] : [$account, ...$others];
    }
}
