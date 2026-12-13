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
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Místnost člověka `open_person_room(name, person_id)` (#1992, zakladatel 13. 12. 2026: „Tlačítko i přes Báru“):
 * řemeslník řekne „otevři mi místnost s Lucií“ a dostane odkaz do místnosti, ve které jí napíše sám („Píšu sám“).
 * Má-li člověk místnost, použije ji; jinak ji založí, když mu jde napsat na zapsaný kontakt ({@see ReachableRoom::open()},
 * tatáž definice jako u karet se zprávou za řemeslníka a u „Napsat“ v profilu). Zprávu nikam neposílá. Odkaz je
 * oznámení nad místností ({@see TurnNotice}), které aplikace ukáže s „Otevřít místnost“, existujícím prvkem místnosti
 * u návrhu. Jen v rozhovoru s řemeslníkem; třída rizika je založení prázdné místnosti bez dopadu ven.
 */
final readonly class OpenPersonRoomTool implements TurnTool
{
    public const string NAME = 'open_person_room';

    /** Kolik lidí se stejným jménem model dostane na výběr. */
    public const int LIMIT = 5;

    private const string DESCRIPTION = 'Otevře místnost člověka, ve které mu řemeslník napíše sám („otevři mi místnost s Lucií“, „chci napsat Novákovi sám“). '
        .'Pošli jméno v 1. pádě a s háčky a čárkami, nebo person_id z dřívějšího výsledku. Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí. '
        .'Řemeslník dostane odkaz do místnosti, nic se nikomu neposílá. Chce-li zprávu napsat ty za něj, použij draft_customer_message.';

    /** Pro model, když jménu nikdo neodpovídá. */
    private const string ASK_NOBODY = 'Zeptej se řemeslníka, jak se jmenuje.';

    /** Pro model, když člověku není kudy napsat a místnost nevznikla. */
    public const string UNREACHABLE = 'Tomuhle člověku není kudy napsat, nemá zapsaný telefon ani e-mail, a místnost proto nevznikla. '
        .'Řekni to řemeslníkovi a nabídni, že kontakt zapíšeš, jakmile ti ho řekne.';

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

    /** Místnost člověka a odkaz do ní; člověk bez kontaktu a bez místnosti ji nedostane. */
    private function open(Person $person, ToolCall $call, ToolRun $run): ToolOutcome
    {
        $room = RoomCustomer::roomIdOfPerson($person->id) ?? $this->rooms->open($run->actor(), $person->id, $run->idempotencyKey);
        if ($room === null) {
            return new ToolOutcome(self::UNREACHABLE);
        }
        $name = $person->shownName() ?? '';
        $this->notice->tell($call, $run, sprintf(self::NOTICE, $name), 'Odkaz do místnosti nešel založit', new SubjectRef(RoomSubject::NAME, $room));

        return new ToolOutcome(sprintf(self::OPENED, $name));
    }
}
