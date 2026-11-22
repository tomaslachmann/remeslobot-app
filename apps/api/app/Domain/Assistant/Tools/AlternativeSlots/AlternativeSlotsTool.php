<?php

namespace App\Domain\Assistant\Tools\AlternativeSlots;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\SubjectAppointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordAddress;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Čtecí nástroj Hlídače `alternative_slots(appointment)` (#231 část 4): dva jiné volné časy místo termínu, který
 * nevyšel ({@see AlternativeSlots::instead()}), stejné, jaké by zákazníkovi nabídla omluva `apology_two_slots`. Myšlení
 * je dá řemeslníkovi do otázky, když zákazníkovi samo psát nesmí („mluvím jen já“, #231: „zákazníkovi nic, otázka
 * řemeslníkovi se 2 sloty“), nebo když se ho ptá, co zákazníkovi nabídnout.
 *
 * Termín musí být budoucí termín zákazníka subjektu tahu ({@see SubjectAppointment}); cizí termín nenajde. Výsledek
 * jsou jen časy v pásmu firmy, 0–2: když kalendář dva nemá (nebo ho nezná), je jich míň a model to ví. Čte pod RLS
 * firmy tahu. Třída rizika je čtení. Kalendář se bere z kontejneru až při volání: nástroj žije celý běh workeru a
 * kalendář drží scoped svátky (`TurnToolsGraphTest`).
 *
 * TODO(#746): eval, že myšlení u „mluvím jen já“ dá řemeslníkovi do otázky oba časy z tohoto nástroje.
 */
final readonly class AlternativeSlotsTool implements Free, TurnTool
{
    public const string NAME = 'alternative_slots';

    public const string NOT_FOUND = 'Termín %s není budoucí termín zákazníka, nad kterým přemýšlíš.';

    public const string MALFORMED = '„%s“ není ID termínu: pošli UUID termínu, nebo adresu appointments/uuid tak, jak je v ref; nic se nenačetlo.';

    public const string FEWER = 'Dva jiné volné časy v kalendáři řemeslníka nejsou; víc, než je tady, mu nenabízej.';

    private const string DESCRIPTION = 'Dva jiné volné časy z kalendáře řemeslníka místo termínu zákazníka, který nevyšel (uvolnil se, prohrál srážku). '
        .'Stejné časy nabídne zákazníkovi omluva apology_two_slots; když zákazníkovi psát nesmíš, dej je řemeslníkovi do otázky.';

    public function __construct(private TemplateDraft $drafts, private SubjectAppointment $appointments) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"appointment":{"type":"string","description":"ID termínu zákazníka ze složky: UUID, nebo adresa appointments/uuid tak, jak je v ref."}},"required":["appointment"]}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Zákazník ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId)['person_id'] ?? null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;
        $given = is_string($call->input['appointment'] ?? null) ? $call->input['appointment'] : '';
        $id = RecordAddress::idOf($given, AppointmentChanges::REF_KIND);
        if ($id === null) {
            return ToolOutcome::error(sprintf(self::MALFORMED, $given));
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $id): ToolOutcome {
            $focus = $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
            $appointment = $focus === null ? null : $this->appointments->find($id, $focus);
            if ($appointment === null) {
                return ToolOutcome::error(sprintf(self::NOT_FOUND, $id));
            }
            $timezone = Company::current()->timezone;
            $slots = app(AlternativeSlots::class)->instead($appointment);
            $body = ['appointment' => $appointment->id, 'slots' => array_map(fn (TimeRange $slot): array => IsoTimeRange::toFieldsIn($slot, $timezone), $slots)];

            return SourcedResult::of(self::NAME, count($slots) < 2 ? [...$body, 'hint' => self::FEWER] : $body);
        });
    }
}
