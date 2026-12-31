<?php

namespace App\Domain\Assistant\Tools\OpenPersonRoom;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Person;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Outbound\PersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;

/**
 * Místnost člověka `open_person_room(name, person_id)` (#1992, zakladatel 13. 12. 2026: „Tlačítko i přes Báru“):
 * řemeslník řekne „otevři mi místnost s Lucií“ a dostane odkaz do místnosti, ve které jí napíše sám („Píšu sám“).
 * Má-li člověk místnost, použije ji; jinak ji založí, když mu jde napsat na zapsaný kontakt ({@see ReachableRoom::forPerson()},
 * tatáž definice jako u zprávy přes `write_customer` a u „Napsat“ v profilu). Zprávu nikam neposílá. Odkaz je
 * oznámení nad místností ({@see TurnNotice}), které aplikace ukáže s „Otevřít místnost“, existujícím prvkem místnosti
 * u návrhu. Jen v rozhovoru s řemeslníkem; třída rizika je založení prázdné místnosti bez dopadu ven.
 */
final readonly class OpenPersonRoomTool implements TurnTool
{
    public const string NAME = 'open_person_room';

    /** Kolik lidí se stejným jménem model dostane na výběr. */
    public const int LIMIT = 5;

    private const string DESCRIPTION = 'Otevře místnost člověka, kde mu řemeslník napíše sám („otevři mi místnost s Lucií“). '
        .'Pošli jméno v 1. pádě s háčky a čárkami, nebo person_id. Při více shodách se zeptej, kterého myslí. '
        .'Nic se neposílá; když chce, ať zákazníkovi napíšeš ty, napiš mu přes write_customer.';

    /** Pro model, když jménu nikdo neodpovídá. */
    private const string ASK_NOBODY = 'Zeptej se řemeslníka, jak se jmenuje.';

    /** Pro model, když člověk nemá žádný kontakt a místnost nevznikla. */
    public const string NO_CONTACT = 'Tomuhle člověku není kudy napsat, nemá zapsaný telefon ani e-mail, a místnost proto nevznikla. '
        .'Řekni to řemeslníkovi a nabídni, že kontakt zapíšeš, jakmile ti ho řekne.';

    /** Pro model, když člověk kontakt má, ale teď na něj nejde psát. */
    public const string UNREACHABLE = 'Tomuhle člověku teď není kudy napsat, i když nějaký kontakt zapsaný má, a místnost proto nevznikla. '
        .'Řekni to řemeslníkovi a zápis kontaktu mu nenabízej.';

    /** Pro model, když odkaz do místnosti je u řemeslníka. */
    public const string OPENED = 'Odkaz do místnosti s %s je u řemeslníka. Řekni mu jednou větou, že místnost je otevřená a může v ní psát; nic dalšího k tomu nepřidávej.';

    /** Věta odkazu u řemeslníka: bez skloňování jména, ať sedí k jakémukoli. */
    public const string NOTICE = 'Místnost, kde můžeš psát sám: %s.';

    public function __construct(private TurnNotice $notice, private ReachableRoom $rooms) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, PersonTargets::INPUT_SCHEMA);
    }

    public function riskType(): string
    {
        return OpenPersonRoom::class;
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
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            $people = PersonTargets::of($call, self::LIMIT + 1);
            $person = count($people) > self::LIMIT
                ? PersonTargets::unresolved(self::NAME, array_slice($people, 0, self::LIMIT), 'Takových lidí je víc, než je tady. Zeptej se řemeslníka na celé jméno.')
                : PersonTargets::single(self::NAME, $people, self::ASK_NOBODY, $call, SearchRecordsTool::NAME);

            return $person instanceof ToolOutcome ? $person : $this->open($person, $call, $run)->touching(...PersonTargets::addresses([$person]));
        });
    }

    /** Místnost člověka a odkaz do ní ({@see ReachableRoom::forPerson()}); člověk bez místnosti, kterému nejde psát, ji nedostane. */
    private function open(Person $person, ToolCall $call, ToolRun $run): ToolOutcome
    {
        $result = $this->rooms->forPerson($run->actor(), $person, $run->idempotencyKey);
        if ($result->roomId === null) {
            return new ToolOutcome($result->refusal === PersonRoom::NO_CONTACT ? self::NO_CONTACT : self::UNREACHABLE);
        }
        $name = $person->shownName() ?? 'člověk bez jména';
        $this->notice->tell($call, $run, sprintf(self::NOTICE, $name), 'Odkaz do místnosti nešel založit', About::always(AlwaysAlert::AskedFor), new SubjectRef(RoomSubject::NAME, $result->roomId));

        return new ToolOutcome(sprintf(self::OPENED, $name));
    }
}
