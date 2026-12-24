<?php

namespace App\Domain\Assistant\Tools\PersonContact;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Contact\ContactFact;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\Agreements\AgreementsRecordKind;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj `get_person_contact(name, person_id)` (#704, „Jaký má telefon Nováková?“): telefon
 * a e-mail člověka ve firmě tahu, čas poslední zprávy s ním ({@see LastMessage}, #795), co o něm Bára ví a neví
 * ({@see ContactFact}, #1995), jeho otevřené zakázky s adresou místa realizace (#1995: adresu uloženou u zakázky
 * Bára jinak „neviděla“) a co je s Bárou u něj domluvené ({@see AgreementsRecordKind::aboutCustomer()}, #1618),
 * nic dalšího. Člověka najde podle jména ({@see PersonSearch}), jméno do 1. pádu převede model (ADR 0041); víc shod
 * vrátí modelu a ten se doptá řemeslníka. Celý seznam lidí nečte: model by dostal adresář firmy, na který se nikdo
 * konkrétně neptal. Jen v rozhovoru s řemeslníkem; třída rizika je čtení.
 * Co chybí, se Bára zákazníka doptá sama přes `write_customer` (#1997, věta v `Modes/Tradesman/instructions.md`).
 */
final readonly class PersonContactTool implements Free, TurnTool
{
    public const string NAME = 'get_person_contact';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `list_visits`). */
    public const int LIMIT = 5;

    private const string DESCRIPTION = 'Telefon a e-mail člověka podle jména, co o něm víš a co ne, a jeho otevřené zakázky s adresou místa realizace. Pošli jméno v 1. pádě a s háčky a čárkami (Nováková, ne Novákovou ani Novakova). '
        .'Když se jménem shoduje víc lidí, zeptej se řemeslníka, kterého myslí, a pak pošli jeho person_id; ID z výsledku dřívějšího tahu použij rovnou, bez nového hledání podle jména. '
        .'Řekni mu celé jméno a to, na co se ptal: číslo uvidí jen ve tvé odpovědi. '
        .'Je-li u něj last_message, je to poslední zpráva v rozhovoru s ním i s časem a last_message_age je její stáří ode dneška (dny, hodiny); řemeslníkovi ji nepřeříkávej, jen podle stáří posuď, jak dlouho se spolu neozvali. '
        .'Kontakt z unverified_contacts uvedl sám zákazník a nikdo ho neověřil, řekni mu to k němu. '
        .'V contact máš, kudy mu jde teď psát (reachable_channels), druhy zapsaných kontaktů (recorded) a těch, které uvedl sám (unverified), a které fakturační údaje u něj jsou (billing). '
        .'V open_jobs jsou jeho otevřené zakázky s adresou místa realizace (job_site_address); co tam je, se řemeslníka neptej. '
        .'Když chce všechny najednou, zeptej se, koho hledá.';

    /** Na co se řemeslníka zeptat, když jménu nikdo neodpovídá. */
    private const string ASK_NOBODY = 'Zeptej se řemeslníka, jak se jmenuje.';

    /** Pro model, když jménu odpovídá víc lidí, než dostal na výběr. */
    private const string MORE_PEOPLE = 'Takových lidí je víc, než je tady. Zeptej se řemeslníka na celé jméno.';

    public function __construct(private LastMessage $lastMessage, private ContactFact $facts, private CustomerJobs $jobs, private AgreementsRecordKind $agreements) {}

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
        return self::class;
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
        if (self::withoutPerson($call)) {
            return new ToolOutcome('Bez jména nikoho nedohledáš. Zeptej se řemeslníka, koho hledá.');
        }

        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ToolOutcome {
            // TODO(#596): člen vidí jen lidi ze svých zakázek.
            // O jednoho víc, než model dostane: jen tak se pozná, že na výběr nejsou všichni.
            $people = PersonTargets::of($call, self::LIMIT + 1);
            $shown = array_slice($people, 0, self::LIMIT);
            $person = count($people) > self::LIMIT
                ? PersonTargets::unresolved(self::NAME, $shown, self::MORE_PEOPLE)
                : PersonTargets::single(self::NAME, $people, self::ASK_NOBODY, $call, SearchRecordsTool::NAME);
            $contact = $person instanceof ToolOutcome ? [] : $this->contact($person, $run->turn->startedAt);
            // Kontakt nese i dohody člověka s adresou: jejich změna snímek v paměti nástrojů zastará (#1717). Otevřené zakázky nesou jen id, nehlídají se.
            $outcome = $person instanceof ToolOutcome ? $person : SourcedResult::of(self::NAME, $contact)->watching($contact);

            // Čeho se výsledek týká, i kandidátů na výběr; co o nich Bára ví, přiloží jádro tahu (#933).
            return $outcome->touching(...PersonTargets::addresses($shown));
        });
    }

    /**
     * Co o člověku model řekne řemeslníkovi; neověřené kontakty jsou v odpovědi, jen když nějaké jsou (#804).
     *
     * @return array<string, mixed>
     */
    private function contact(Person $person, CarbonImmutable $now): array
    {
        $unverified = $person->shownUnverifiedContacts();
        // Zakázky, jak je zná řemeslník, i ty čekající na jeho kontrolu (#1995, okraj 5).
        $jobs = $this->jobs->forTradesman()->openWithAddress($person->id);

        return [
            'name' => $person->display_name,
            'identifiers' => $person->shownIdentifiers(),
            ...($unverified === [] ? [] : ['unverified_contacts' => $unverified]),
            'contact' => $this->facts->of($person),
            ...($jobs === [] ? [] : ['open_jobs' => $jobs]),
            // Poslední zpráva se zákazníkem a její stáří (#795): podle nich Bára posoudí, jestli je ticho delší.
            ...$this->lastMessage->of($person, $now),
            // Co je s Bárou domluvené u něj, totéž co ve čtení člověka (#1618): pokyn režimu sem posílá pro všechno o zákazníkovi.
            ...$this->agreements->aboutCustomer($person),
        ];
    }

    /** Volání, které neříká, koho hledá (řemeslník chtěl všechny, ne jednoho). */
    private static function withoutPerson(ToolCall $call): bool
    {
        $name = $call->input['name'] ?? null;
        $id = $call->input['person_id'] ?? null;

        return (! is_string($name) || trim($name) === '') && (! is_string($id) || $id === '');
    }
}
