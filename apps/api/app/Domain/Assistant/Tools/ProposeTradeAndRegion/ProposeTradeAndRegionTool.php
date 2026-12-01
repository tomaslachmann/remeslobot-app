<?php

namespace App\Domain\Assistant\Tools\ProposeTradeAndRegion;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetTradeAndRegion\SetTradeAndRegionCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Návrh oboru a regionu firmy `propose_trade_and_region` (#307, UC-5): řemeslník řekne, co dělá a kde pracuje, a Bára to
 * navrhne kartou. Obor i region jsou volný text, který určí model (kód mu nerozumí, ADR 0041); kód jen ověří tvar a délku
 * a nic z věty nevyčítá. Co Bára nepošle, zůstane; poslaný `null` údaj smaže. Karta nese celé výsledné znění údajů
 * a po souhlasu je zapíše {@see SetTradeAndRegion} za řemeslníka s verzí firmy, kterou Bára viděla.
 *
 * Základem změny jsou údaje firmy, a čeká-li už karta téhož příkazu nad stejnou verzí, její údaje: druhá věta
 * („a region je Praha a okolí“) tak starou kartu nahradí kartou, která nese obě změny. Třída nástroje je zápis bez dopadu
 * ven (`RaiseProposal`), zakládá jen kartu. Jen v režimu řemeslník; zákazník operaci nemá (`CustomerNever`).
 */
final readonly class ProposeTradeAndRegionTool implements TurnTool
{
    public const string NAME = 'propose_trade_and_region';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi obor a region jeho firmy, jak je řekl: co dělá a kde pracuje. Podle toho zákazníkům říkáš, co firma dělá a kde. '
        .'Obor a region jsou volný text, napiš je řemeslníkovými slovy a krátce. Pošli jen údaj, který řemeslník řekl nebo mění; co nepošleš, zůstane. '
        .'Údaj je vždy celé nové znění, ne dodatek: když k dosavadnímu oboru něco přibývá, pošli obor celý i s tím, co už firma má (je v kontextu). Údaj smažeš hodnotou null. '
        .'Nic si nedomýšlej: když region ani obor z jeho slov není jasný, nejdřív se zeptej a nic nenavrhuj. '
        .'Zapíše se až po jeho souhlasu na kartě, tak mu řekni, že ji má ke schválení.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string WITHDRAWN = 'Obor a region už jsou u firmy zapsané přesně takhle, není co měnit. Čekající kartu s jinou změnou jsem stáhla, ať ji řemeslník omylem neschválí; nic dalšího nenavrhuj.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string BLANK = 'Prázdný údaj nic nemaže: smazání je jen hodnota null. Když řemeslník údaj neřekl, nepošli ho.';

    public function __construct(private CommandCards $cards, private SetTradeAndRegionCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (string $description) => ['type' => ['string', 'null'], 'maxLength' => TradesmanProfile::MAX_LENGTH, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'trade' => $text('Obor firmy, celé nové znění; null smaže.'),
                'region' => $text('Region, kde firma pracuje, celé nové znění; null smaže.'),
            ],
            'required' => [],
            'additionalProperties' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

    /** Karta se změnou, nebo proč nevznikla (nic neposlal, údaj moc dlouhý, nic se nemění). Stejnou čekající kartu nová nezdvojí, jinou nahradí ({@see CommandCards}). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $withdraw = null;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, &$withdraw): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $waiting = null;
            try {
                $sent = array_filter(['trade', 'region'], fn (string $key) => array_key_exists($key, $call->input) && (is_string($call->input[$key]) || $call->input[$key] === null));
                if ($sent === []) {
                    throw new Rejection('no_fields', 'Chybí obor nebo region, který se mění.');
                }
                // Smazání je jen `null`; prázdný text by údaj smazal potichu.
                if (array_any($sent, fn (string $key) => is_string($call->input[$key]) && TradesmanProfile::clean($call->input[$key]) === null)) {
                    throw new Rejection('blank_value', self::BLANK);
                }
                $company = Company::current();
                // Čekající karta je základ, jen když vychází z dnešní verze firmy: zastaralá by nová přepsala novější stav.
                $waiting = CommandCards::pending($subject, $this->command->name(), [])->last();
                $base = $waiting !== null ? (array) data_get($waiting->payload, 'command.input') : [];
                $fresh = ($base['expected_version'] ?? null) === $company->version;
                $value = function (string $key, ?string $current) use ($call, $sent, $fresh, $base): ?string {
                    $chosen = in_array($key, $sent, true) ? $call->input[$key] : ($fresh && array_key_exists($key, $base) ? $base[$key] : $current);

                    return is_string($chosen) ? $chosen : null;
                };
                $input = SetTradeAndRegionCommand::input($company->version, $value('trade', $company->trade), $value('region', $company->region));
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                // Údaje se vrátily na stav firmy: čekající karta s jinou změnou by šla omylem schválit, stáhne se po složení karty.
                if ($rejection->reasonCode === 'unchanged' && $waiting !== null) {
                    $withdraw = $waiting->id;

                    return ToolOutcome::error(self::WITHDRAWN);
                }

                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetTradeAndRegionCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);

        return $this->cards->withdrawn($run, $withdraw, self::WITHDRAWN) ?? $outcome;
    }
}
