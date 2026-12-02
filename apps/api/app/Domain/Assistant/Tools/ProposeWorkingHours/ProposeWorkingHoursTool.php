<?php

namespace App\Domain\Assistant\Tools\ProposeWorkingHours;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\WorkingHoursNow;
use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetCompanyWorkingHours\SetCompanyWorkingHoursCommand;
use App\Domain\Proposals\Commands\SetMemberWorkingHours\SetMemberWorkingHoursCommand;
use App\Domain\Proposals\Types\CommandCall;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Návrh pracovní doby `propose_working_hours` (#1644, UC-4): řemeslník řekne, kdy pracuje („po–pá 7–16“, „v pátek jen
 * do dvanácti“), a Bára to navrhne kartou. Dny a časy určí model jako data, kód jen ověří týden ({@see WorkingWeek})
 * a nic z věty nevyčítá. Poslané dny nahradí stejné dny dosavadního týdne, ostatní zůstanou. Karta nese celý výsledný
 * týden a po souhlasu zapíše pracovní dobu firmy ({@see SetCompanyWorkingHoursCommand}), nebo vlastní dobu řemeslníka
 * ({@see SetMemberWorkingHoursCommand}); od té chvíle Bára zákazníkům nabízí volné časy.
 *
 * Základem změny je týden z kalendáře, a čeká-li už karta téhož příkazu nad stejnou verzí, její týden: druhá věta („v sobotu jen
 * dopoledne“) tak starou kartu nahradí kartou, která nese obě změny, i když model pošle jen opravený den; to platí, jen dokud karta čeká.
 * Po jejím stažení kód týden z ní nespojí a výsledek to oznámí ({@see self::DROPPED}). Je to pojistka kódu: model smí poslat celý týden ze svého dřívějšího volání (paměť nástrojů, #1492) a výsledek je týž. Třída nástroje je zápis bez dopadu ven
 * (`RaiseProposal`), zakládá jen kartu. Jen v režimu řemeslník; zákazník operaci nemá.
 */
final readonly class ProposeWorkingHoursTool implements TurnTool
{
    public const string NAME = 'propose_working_hours';

    /** Komu doba patří: celé firmě, nebo jen řemeslníkovi, který mluví. */
    private const string COMPANY = 'company';

    private const string OWN = 'me';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi stálou týdenní pracovní dobu, kterou řekl: dny v týdnu a od–do. Podle ní pak nabízíš zákazníkům volné časy. '
        .'Jednorázové obsazení nebo dovolená to není (record_busy_time, record_absence). Pošli dny, které se mění, den po dni (ISO 1 pondělí až 7 neděle); '
        .'dny, které nepošleš, se vezmou z dnešní pracovní doby a na kartě je celý výsledný týden. Opravuje-li řemeslník návrh, který čeká na kartě, pošli celý týden z něj i s opravou. '
        .'Den, o kterém řekl, že nepracuje, pošli s prázdným seznamem ranges. '
        .'Den s polední pauzou má dva úseky. Nic si nedomýšlej: když řemeslník neřekl dny, začátek nebo konec, nejdřív se zeptej a nic nenavrhuj ani nezapisuj. '
        .'scope je company, pokud řemeslník nic jiného neřekl: „pracuju“ znamená pracovní dobu firmy. Jen me, když výslovně řekne, že doba platí jen pro něj a firma má jinou; firma musí mít pracovní dobu už nastavenou. '
        .'Zapíše se až po jeho souhlasu na kartě, tak mu řekni, že ji má ke schválení.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string WITHDRAWN = 'Pracovní doba už je zapsaná přesně takhle, není co měnit. Čekající kartu s jinou dobou jsem stáhla, ať ji řemeslník omylem neschválí; nic dalšího nenavrhuj.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string STALE = ' Doba se mezitím změnila jinde: nová karta vychází z aktuálního stavu a změny ze staré karty nenese. Řekni to řemeslníkovi a ověř, že na kartě je, co chce.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DROPPED = ' Karta vychází z dnešní pracovní doby, ne ze staženého návrhu a jeho změny nenese. Řekni to řemeslníkovi; má-li platit i ten návrh, pošli celý týden znovu.';

    public function __construct(private CommandCards $cards, private SetCompanyWorkingHoursCommand $company, private SetMemberWorkingHoursCommand $member) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'scope' => ['type' => 'string', 'enum' => [self::COMPANY, self::OWN], 'description' => 'company: pracovní doba firmy; me: vlastní doba jen pro řemeslníka, který mluví.'],
            'days' => ['type' => 'array', 'description' => 'Dny, které se mění, každý nejvýš jednou.', 'items' => StrictSchema::object([
                'day' => ['type' => 'integer', 'description' => 'Den v týdnu: 1 pondělí až 7 neděle.'],
                'ranges' => ['type' => 'array', 'description' => 'Úseky práce toho dne; prázdný seznam = nepracuje.', 'items' => StrictSchema::object([
                    'from' => ['type' => 'string', 'description' => 'Začátek, HH:MM (07:00).'],
                    'to' => ['type' => 'string', 'description' => 'Konec, HH:MM (16:00; 24:00 je konec dne).'],
                ])],
            ])],
        ]), StrictSchema::JSON_FLAGS));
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

    /**
     * Karta s týdnem, nebo proč nevznikla (neplatný týden, nic se nemění, vlastní doba bez firemní). Čeká-li už karta
     * se stejným týdnem, druhá nevznikne; s jiným ji nová nahradí ({@see CommandCards}).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $own = ($call->input['scope'] ?? null) === self::OWN;
        $command = $own ? $this->member : $this->company;
        $worker = TradesmanCalendar::worker($run);

        $withdraw = null;
        $stale = false;
        $dropped = false;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, $own, $command, $worker, &$withdraw, &$stale, &$dropped): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $now = WorkingHoursNow::read($worker);
                $timezone = Company::current()->timezone;
                $current = $own ? $now->effective() : $now->company;
                if ($own && $now->company === null) {
                    throw new Rejection('calendar_not_configured', 'Firma zatím nemá pracovní dobu, nastav nejdřív firemní (scope company).');
                }
                $version = $own ? $now->ownVersion : $now->companyVersion;
                // Čekající karta téhož příkazu je základ, jen když vychází z dnešní verze: nová ji nahradí a nesla by jen
                // poslední změnu. Karta zastaralá (mezitím se doba změnila jinde) základem není, jinak by nová přepsala novější stav.
                $waiting = CommandCards::pending($subject, $command->name(), [])->last();
                $waitingInput = $waiting === null ? null : (array) data_get($waiting->payload, 'command.input');
                $stale = $waiting !== null && ($waitingInput['expected_version'] ?? null) !== $version;
                $base = $waitingInput !== null && ! $stale
                    ? WorkingWeek::ofCard($timezone, $waitingInput)
                    : ($current ?? WorkingWeek::of($timezone, []));
                // Základem je kalendář, ale poslední karta téhož příkazu byla stažená nad stejnou verzí: její změny karta nenese.
                $lastWithdrawn = $waitingInput === null ? CommandCards::lastWithdrawn($subject, $command->name(), self::memorySince($run->turn)) : null;
                $withdrawnInput = $lastWithdrawn === null ? null : (array) data_get($lastWithdrawn->payload, 'command.input');
                $changes = self::changes($call);
                $week = $base->with($timezone, $changes);
                // Oznámí se jen den, který stažená karta měnila a toto volání ho neposlalo: poslaný den model rozhodl sám.
                $dropped = $withdrawnInput !== null && ($withdrawnInput['expected_version'] ?? null) === $version
                    && self::dropsChange(WorkingWeek::ofCard($timezone, $withdrawnInput), $current, $week, $changes);
                if ($week->toArray() === ($current?->toArray() ?? [])) {
                    // Čekající karta s jinou dobou by šla omylem schválit: stáhne se po skončení skládání karty.
                    $withdraw = $waiting?->id;
                    $stale = false;
                    $dropped = false;
                    if ($waiting !== null) {
                        return ToolOutcome::error(self::WITHDRAWN);
                    }
                    throw new Rejection('unchanged', 'Pracovní doba už je zapsaná přesně takhle, není co měnit.');
                }
                $input = $own
                    ? SetMemberWorkingHoursCommand::input($version, $week->toArray())
                    : SetCompanyWorkingHoursCommand::input($version, $now->surveyMinutes, $week->toArray());
                $command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            } catch (ModelNotFoundException) {
                return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
            }

            return new Deferral($subject, (string) $command->text($input), new CommandCall($command->name(), $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
        $withdrawn = $this->cards->withdrawn($run, $withdraw, self::WITHDRAWN);
        if ($withdrawn !== null) {
            return $withdrawn;
        }

        if ($outcome->isError) {
            return $outcome;
        }

        $notes = ($stale ? self::STALE : '').($dropped ? self::DROPPED : '');

        return $notes === '' ? $outcome : $outcome->saying($outcome->text.$notes);
    }

    /** Začátek okna paměti nástrojů tahu ({@see RemembersToolResults}): starší stažený návrh Bára z paměti nevyčte. */
    private static function memorySince(AssistantTurn $turn): CarbonImmutable
    {
        $mode = app(TurnModes::class)->of($turn->mode);
        if (! $mode instanceof RemembersToolResults) {
            return $turn->startedAt;
        }
        $window = $turn->startedAt->subHours($mode->toolMemory()->maxAgeHours);

        return max($window, $mode->toolMemorySince($turn) ?? $window);
    }

    /**
     * Změnila stažená karta (`$withdrawn` proti dosavadní dobou `$current`) den, který nová karta (`$week`) nese bez
     * změny a toto volání ho neposlalo (`$sent`)?
     *
     * @param  array<int, array<mixed>>  $sent
     */
    private static function dropsChange(WorkingWeek $withdrawn, ?WorkingWeek $current, WorkingWeek $week, array $sent): bool
    {
        foreach ($withdrawn->toArray() as $day => $ranges) {
            if (! isset($sent[$day]) && $ranges !== ($current?->toArray()[$day] ?? []) && ($week->toArray()[$day] ?? []) !== $ranges) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dny z volání jako ISO den → úseky; stejný den dvakrát nebo vadný tvar je odmítnutí. Platnost časů ověří týden.
     *
     * @return array<int, array<mixed>>
     *
     * @throws Rejection
     */
    private static function changes(ToolCall $call): array
    {
        $days = $call->input['days'] ?? null;
        $changes = [];
        foreach (is_array($days) ? $days : [] as $entry) {
            $day = is_array($entry) ? ($entry['day'] ?? null) : null;
            $ranges = is_array($entry) ? ($entry['ranges'] ?? null) : null;
            if (! is_int($day) || ! is_array($ranges) || isset($changes[$day])) {
                throw new Rejection('invalid_days', 'Každý den pošli jednou, jako číslo 1 až 7 a seznam úseků.');
            }
            $changes[$day] = array_map(fn (mixed $range) => [is_array($range) ? ($range['from'] ?? null) : null, is_array($range) ? ($range['to'] ?? null) : null], array_values($ranges));
        }
        if ($changes === []) {
            throw new Rejection('no_days', 'Chybí dny, které se mění.');
        }

        return $changes;
    }
}
