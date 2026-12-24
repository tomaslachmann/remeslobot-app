<?php

namespace App\Domain\Assistant\Tools\RecordAbsence;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\Actions\RecordAbsence;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Nepřítomnost z věty řemeslníka (#314, „Do pátku jsem pryč“): celé dny, během kterých parťák zákazníkům
 * nabízí termíny až od návratu. Samostatný nástroj vedle `record_busy_time` (#313): obsazeno je čas v jednom
 * dni, nepřítomnost celé dny s dnem návratu, a model u každého vyplňuje jiná pole, takže jedno schéma by
 * mělo vzájemně se vylučující nullable pole. Dny určil model, nástroj ověří tvar a pořadí. Důvod se nezná
 * a nezapisuje. Zapisuje se rovnou bez karty (rozhodnutí orchestrátora, ne zakladatele). Domluvené termíny
 * v těch dnech se samy nepřesouvají ani neruší: nástroj je vrátí modelu a jejich přesun navrhne kartou ({@see CollidingMoves}, #1611).
 */
final readonly class RecordAbsenceTool implements TurnTool
{
    public const string NAME = 'record_absence';

    private const string DESCRIPTION = 'Zapíše, že je řemeslník pryč celé dny (dovolená, nemoc, služební cesta…), aby mu Bára do návratu nenabízela žádné termíny. '
        .'first_day je první den pryč, return_date je první den, kdy je zase k dispozici (RRRR-MM-DD): „do pátku včetně“ znamená návrat v sobotu. '
        .'Důvod nikam nepatří a nikdo ho neuvidí, ptát se na něj nemusíš. Když věta neřekne, odkdy nebo dokdy, nejdřív se zeptej jen na to. '
        .'Několik hodin v jednom dni není nepřítomnost, to je record_busy_time. '.CollidingMoves::GUIDE.' '
        .'Po zápisu řekni, od kdy do kdy je pryč a kdy je zpátky.';

    public const string INVALID_DAYS = 'Nepřítomnost se nezapsala. Pošli first_day a return_date jako RRRR-MM-DD, return_date je den po posledním dni pryč.';

    public function __construct(private Actions $actions, private CollidingMoves $moves) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'first_day' => ['type' => 'string', 'description' => 'První den nepřítomnosti, RRRR-MM-DD.'],
            'return_date' => ['type' => 'string', 'description' => 'První den, kdy je řemeslník zpátky (den po posledním dni pryč), RRRR-MM-DD.'],
            CollidingMoves::DECIDED => ['type' => 'boolean', 'description' => CollidingMoves::DECIDED_DESCRIPTION],
            CollidingMoves::NAMED => ['type' => 'boolean', 'description' => CollidingMoves::NAMED_DESCRIPTION],
        ]), StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return RecordAbsence::class;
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
        $first = InputDays::date($call, 'first_day');
        $return = InputDays::date($call, 'return_date');
        if ($first === null || $return === null) {
            return ToolOutcome::error(self::INVALID_DAYS);
        }
        $worker = TradesmanCalendar::worker($run);
        $key = InvocationKeys::fromMessage('absence', $run->turn->lastInput(), (string) $first, (string) $return);
        try {
            $result = $this->actions->run($run->actor(), new RecordAbsence($worker, $first, $return), $key);
        } catch (Rejection $rejection) {
            return ToolOutcome::error('Nepřítomnost se nezapsala. '.$rejection->getMessage());
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(TradesmanCalendar::NO_MEMBER);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, 'Nepřítomnost se nezapsala. '.(string) $result->reason);
        }
        $timezone = TradesmanCalendar::timezone($run);

        return $this->moves->outcome($call, $run, $result, ($result->replayed ? 'Nepřítomnost už je zapsaná, nic nového se nezapsalo. ' : 'Nepřítomnost je zapsaná. ')
            .'Do návratu '.$return.' se zákazníkům nenabízí žádný termín a nikdo neuvidí důvod. Řekni řemeslníkovi, co přesně jsi zapsala.'
            .TradesmanCalendar::entryIdSentence($result->data['absence_id'] ?? null), $result->data['absence_id'] ?? null, $timezone->days($first, $return->previous()), $timezone);
    }
}
