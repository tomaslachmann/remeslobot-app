<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva zákazníkovi na pokyn řemeslníka `draft_customer_message(name, person_id, text)` (#631):
 * řemeslník řekne „Napiš Novákové, že přijdu později“, Bára připraví znění, on ho na kartě schválí
 * a ona ho odešle. Nástroj vždy jen založí návrh, zákazníkovi z něj nic neodejde; třída rizika je
 * založení návrhu (invariant §1.3, `TradesmanModeTest`). Po schválení zprávu předá odložený příkaz
 * `customer_reply` stejnou hranicí jako každou jinou schválenou odpověď.
 *
 * Příjemce je vždy z databáze: člověk z firmy tahu ({@see PersonTargets}) a jeho místnost; model
 * žádnou adresu ani kanál nedodává a cizí člověk dopadne jako neexistující. Znění bez tvrzení
 * nejde přes kontrolní volání: řemeslník ho vidí celé a sám rozhodne; kontrolu proti diktátu
 * (`tradesman_said`) přinese #181.
 *
 * Řemeslník a zákazník nesdílejí nástroje (zakladatel, #707; hlídá `ToolModeSidesTest`), proto
 * samostatný modul vedle `reply_customer`. Tah po založení karty pokračuje a řemeslníkovo
 * rozhodnutí ho navazujícím tahem vrátí Báře (#761).
 */
final readonly class DraftCustomerMessageTool implements TurnTool
{
    public const string NAME = 'draft_customer_message';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `visits`). */
    private const int CANDIDATES = 5;

    private const string DESCRIPTION = 'Když ti řemeslník řekne, ať někomu napíšeš („napiš Novákové, že přijdu později“), připrav tu zprávu tímhle. '
        .'Napiš ji za něj vlastními slovy, slušně a krátce, jen to, co chce vzkázat; nic k tomu nepřidávej, žádnou cenu ani termín, které neřekl. '
        .'Sama o sobě neodejde: řemeslník ji uvidí na kartě a pošle se, až ji schválí. '
        .'Komu to jde, řekni jménem v 1. pádě s háčky a čárkami (Nováková, ne Novákové ani Novakova). Když se jménem shoduje víc lidí, zeptej se ho, kterého myslí, a pošli to znovu s person_id.';

    private const string NAME_DESCRIPTION = 'Jméno člověka v 1. pádě, jak ho řemeslník řekl.';

    private const string PERSON_DESCRIPTION = 'ID člověka z předchozího výsledku, když se jménem shodovalo víc lidí.';

    private const string TEXT_DESCRIPTION = 'Zpráva pro zákazníka, přesně jak ji dostane.';

    public const string READY = 'Karta je u něj. Bez jeho souhlasu zákazníkovi nic neodejde, tak neříkej, že už to odešlo. Řekni mu jednou větou, že to má ke schválení.';

    private const string FAILED = 'Kartu se nepodařilo založit';

    public const string NOBODY = 'Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, koho myslí.';

    public const string NO_TEXT = 'Bez znění není co poslat. Napiš, co má zákazník dostat.';

    public const string AFTER_CANDIDATES = 'Karta nevznikla. Zeptej se řemeslníka, kterého myslí, a pak to pošli znovu s jeho person_id.';

    public const string UNREACHABLE = 'Tomuhle člověku teď nemáš kam napsat. Karta nevznikla. Řekni to řemeslníkovi a nabídni mu, co jde, třeba číslo přes person_contact.';

    /** Věta karty: komu to půjde (3. pád jména) a jestli to takhle může odejít; ženský, mužský tvar. */
    private const array CARD = ['%s bych napsala takhle. Můžu to poslat?', '%s bych napsal takhle. Můžu to poslat?'];

    /** Člověk bez tvarů jména: jméno stojí samostatně, Bára ho neskloňuje; ženský, mužský tvar. */
    private const array CARD_UNDECLINED = ['Komu: %s. Napsala bych takhle. Můžu to poslat?', 'Komu: %s. Napsal bych takhle. Můžu to poslat?'];

    /** Člověk bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private Proposals $proposals) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => self::NAME_DESCRIPTION],
                'person_id' => ['type' => 'string', 'description' => self::PERSON_DESCRIPTION],
                'text' => ['type' => 'string', 'minLength' => 1, 'description' => self::TEXT_DESCRIPTION],
            ],
            'required' => ['name', 'text'],
        ], StrictSchema::JSON_FLAGS));
    }

    /** Třída rizika je typ akce (ADR 0041): nástroj jen založí návrh, odešle až schválení. */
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
        // Obnovený tah: karta pod tímto klíčem už je, druhá nevznikne a příjemce se znovu nehledá.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return ToolOutcome::ofProposal($raised, self::READY, self::FAILED);
        }
        $input = $call->input['text'] ?? null;
        $text = is_string($input) ? trim($input) : '';
        if ($text === '') {
            return ToolOutcome::error(self::NO_TEXT);
        }
        $target = CompanyContext::run($run->turn->companyId, fn (): Deferral|ToolOutcome => $this->card($call, $run, $text));

        return $target instanceof ToolOutcome
            ? $target
            : ToolOutcome::ofProposal($this->proposals->raise($run->actor(), $run->approval($call, $target)), self::READY, self::FAILED);
    }

    /** Karta se zněním pro jediného člověka, kterého volání určuje, nebo co s voláním dál. */
    private function card(ToolCall $call, ToolRun $run, string $text): Deferral|ToolOutcome
    {
        $people = PersonTargets::of($call, self::CANDIDATES);

        if ($people === []) {
            return new ToolOutcome(self::NOBODY);
        }
        if (count($people) > 1) {
            return new ToolOutcome(PersonTargets::candidates(self::NAME, $people)->text."\n\n".self::AFTER_CANDIDATES);
        }
        $room = $this->reachableRoom($people[0]);

        return $room === null ? new ToolOutcome(self::UNREACHABLE) : new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($run, $people[0]),
            CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => $text], null),
        );
    }

    /** Místnost člověka, když do ní jde teď napsat kanálem, kterým by zpráva odešla; jinak `null`. */
    private function reachableRoom(Person $person): ?string
    {
        $room = Room::query()->where('person_id', $person->id)->whereNull('assigned_room_id')->value('id');

        return is_string($room) && app(CustomerOutbox::class)->offer($room)->replyChannel !== null ? $room : null;
    }

    /** Věta karty s příjemcem z databáze, ať případnou záměnu pozná dřív, než ťukne. */
    private function sentence(ToolRun $run, Person $person): string
    {
        $gender = app(AssistantPersonas::class)->of($run->turn->companyId)->gender;
        $dative = $person->name_forms['dative'] ?? null;

        return is_string($dative)
            ? sprintf($gender->pick(...self::CARD), $dative)
            : sprintf($gender->pick(...self::CARD_UNDECLINED), $person->display_name ?? $person->shownIdentifier() ?? self::UNNAMED);
    }
}
