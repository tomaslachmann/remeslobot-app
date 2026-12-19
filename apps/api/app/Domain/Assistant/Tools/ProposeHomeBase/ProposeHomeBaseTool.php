<?php

namespace App\Domain\Assistant\Tools\ProposeHomeBase;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SaveJobAddress\GeocodedJobSite;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\HomeBaseCheck;
use App\Domain\Company\HomeBase\MemberHomeBases;
use App\Domain\Company\Membership;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetHomeBase\SetHomeBaseCommand;
use App\Domain\Proposals\Types\CommandCall;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Návrh výchozího místa `propose_home_base` (#870, UC-6): řemeslník řekne, odkud vyjíždí („vyjíždím z Řevnic“), a Bára
 * to navrhne kartou. Adresu předá model slovy řemeslníka, kód jí nerozumí (ADR 0041); jestli je to místo na mapě, ověří
 * geocoding přes port ({@see Geocoding}) před kartou, protože zápis po souhlasu běží v transakci a síť nevolá. Postup:
 * - adresa bez `place_id`: mapa buď nabídne návrhy (karta nevznikne, Bára je porovná s tím, co řemeslník řekl a vybere
 *   nebo se zeptá), nebo nenajde nic (`not_found`) či neodpoví (`unavailable`) a vznikne karta s adresou bez polohy;
 * - adresa s `place_id` z nabídky: místo se ověří ({@see MemberHomeBases::check()}) a karta ho ponese s odkazem na něj.
 * Bára pak řemeslníkovi řekne, jestli místo na mapě našla; u `not_found` se doptá, u `unavailable` se neptá.
 *
 * Místo patří členovi, který rozhovor vede (nástroj nemá, čí místo), takže cizí místo nezmění, a zákazník ho nevidí:
 * nástroj je jen v režimu řemeslník. Zapíše se až po souhlasu ({@see SetHomeBaseCommand}). Třída nástroje je zápis bez
 * dopadu ven (`RaiseProposal`), zakládá jen kartu.
 */
final readonly class ProposeHomeBaseTool implements TurnTool
{
    public const string NAME = 'propose_home_base';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi výchozí místo, odkud vyjíždí za zákazníky (bydliště, dílna: „vyjíždím z Řevnic“, „dílnu mám v Dobříši“). '
        .'Pošli adresu jeho slovy, jak ji řekl, a nic k ní nedomýšlej; když nevíš, odkud vyjíždí, zeptej se. '
        .'Nejdřív pošli jen adresu: nástroj ji zkusí najít na mapě a vrátí buď návrhy míst k porovnání, nebo rovnou návrh k jeho souhlasu (místo se na mapě nenašlo, nebo ověřit nejde). '
        .'Když sedí jedno z nabídnutých míst, zavolej nástroj znovu se stejnou adresou a jeho place_id. Řemeslníkovi řekni, jestli jsi místo na mapě našla. '
        .'Adresa je jeho osobní údaj: zákazníkům ji neříkej. Zapíše se až po jeho souhlasu na kartě, tak mu řekni, že ji má ke schválení.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string COMPARE = 'Porovnej je s tím, co řemeslník řekl. Když jedno sedí, navrhni ho hned dalším voláním se stejnou adresou a jeho place_id a řemeslníka se neptej. '
        .'Když se liší nebo není jasné, které myslí, jednou se ho zeptej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string FOUND = 'Místo se na mapě našlo.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string NOT_FOUND = 'Místo se na mapě nenašlo. Řekni mu to a jednou se zeptej na upřesnění (obec, ulice, číslo); když upřesní, navrhni znovu s celou adresou. Když už upřesnil a pořád se nenašlo, neptej se znovu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string UNAVAILABLE = 'Mapa teď neodpovídá, místo ověřit nejde. Adresa se zapíše bez polohy a ověří se později; kvůli tomu se ho nedoptávej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string WITHDRAWN = 'Výchozí místo je už takhle zapsané, není co měnit. Čekající kartu s jiným místem jsem stáhla, ať ji řemeslník omylem neschválí; nic dalšího nenavrhuj.';

    public function __construct(private CommandCards $cards, private SetHomeBaseCommand $command, private MemberHomeBases $homeBases, private Geocoding $geocoding) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (string $description, int $max) => ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'address' => $text('Adresa, odkud řemeslník vyjíždí, jeho slovy.', HomeBase::MAX_ADDRESS_LENGTH),
                'place_id' => $text('Místo z nabídky, kterou ti tenhle nástroj vrátil k téže adrese, a které sedí s tím, co řemeslník řekl; jinak null.', HomeBase::MAX_PLACE_ID_LENGTH),
            ],
            'required' => ['address', 'place_id'],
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

    /** Karta s výchozím místem, nabídka míst z mapy k porovnání, nebo proč nic nevzniklo. Stejnou čekající kartu nová nezdvojí, jinou nahradí ({@see CommandCards}). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah kartu už založil: geocoding se neptá znovu, mohl by odpovědět jinak.
        $raised = $this->cards->raised($run, self::FAILED);
        if ($raised !== null) {
            return CardInResult::raised($raised, $run->turn->companyId);
        }
        $address = self::text($call->input['address'] ?? null);
        if ($address === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'chybí adresa, odkud vyjíždí.');
        }
        // Síť: mimo transakci a před kartou, zápis po souhlasu geocoding nevolá.
        $check = $this->check($run, $address, self::text($call->input['place_id'] ?? null));
        if (is_string($check)) {
            return new ToolOutcome($check);
        }
        $worker = TradesmanCalendar::worker($run);
        $withdraw = null;
        $outcome = $this->cards->raise($call, $run, function () use ($check, $worker, $run, &$withdraw): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $waiting = null;
            try {
                $membership = Membership::activeFor($worker) ?? throw new ModelNotFoundException;
                $waiting = CommandCards::pending($subject, $this->command->name(), [])->last();
                $input = SetHomeBaseCommand::input($membership->version, $check);
                if ($membership->homeBase()?->equals($check->homeBase) === true) {
                    throw new Rejection('unchanged', 'Výchozí místo je už takhle zapsané, není co měnit.');
                }
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                // Místo se vrátilo na stav člena: čekající karta s jiným by šla omylem schválit, stáhne se po složení karty.
                if ($rejection->reasonCode === 'unchanged' && $waiting !== null) {
                    $withdraw = $waiting->id;

                    return ToolOutcome::error(self::WITHDRAWN);
                }

                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            } catch (ModelNotFoundException) {
                return ToolOutcome::error(self::NOT_PROPOSED.'řemeslník nemá aktivní členství ve firmě.');
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetHomeBaseCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
        $outcome = $this->cards->withdrawn($run, $withdraw, self::WITHDRAWN) ?? $outcome;

        return $outcome->isError ? $outcome : $outcome->saying($outcome->text.' '.self::onMap($check));
    }

    /** Ověřené místo k návrhu, nebo věta s nabídkou míst z mapy, když mezi nimi musí vybrat Bára s řemeslníkem. */
    private function check(ToolRun $run, string $address, ?string $placeId): HomeBaseCheck|string
    {
        if ($placeId !== null) {
            return $this->homeBases->check($run->turn->companyId, $address, $placeId);
        }
        $found = $this->geocoding->search($address);
        if ($found->candidates !== []) {
            return "Mapa k adrese nabízí:\n".GeocodedJobSite::offerLines($found->candidates)."\n".self::COMPARE;
        }

        return new HomeBaseCheck(new HomeBase($address), $found->status);
    }

    /** Co o místu na mapě říct řemeslníkovi a jestli se doptat. */
    private static function onMap(HomeBaseCheck $check): string
    {
        return match (true) {
            $check->located() => self::FOUND,
            $check->status === GeocodingStatus::Unavailable => self::UNAVAILABLE,
            default => self::NOT_FOUND,
        };
    }

    /** Neprázdný text z argumentu modelu, jinak `null`. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
