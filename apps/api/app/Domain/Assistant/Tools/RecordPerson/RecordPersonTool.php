<?php

namespace App\Domain\Assistant\Tools\RecordPerson;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;
use App\Domain\People\PersonKind;
use App\Domain\People\PersonSearch;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;

/**
 * Zápisový nástroj `record_person` (#1563): řemeslník větou zapíše nového člověka („zapiš si Jana Nováka, 777 123 456“,
 * „Hornbach Černý Most, prodejna, 225 …“), nebo existujícímu přidá telefon či e-mail, i ten neověřený, který uvedl sám
 * zákazník („jo, zapiš mu ten e-mail, co psal“). Nový člověk je {@see CreatePerson} se jménem, druhem, rolí, kontakty
 * a tvary jména, které model dodá ve volání stejně jako u {@see NamePersonTool}; existující {@see AddPersonIdentifier}
 * po jednom kontaktu na volání (jeden příkaz, jeden krok v deníku). Telefon a e-mail ověří kód (`IdentifierTypes`).
 *
 * Jméno nového, které už ve firmě někdo má (i částí, „Novák“ najde Marii Novákovou), nic nezaloží: vrátí jmenovce
 * a model buď pošle `person_id` existujícího, nebo potvrdí nového (`new_person`). Kontakt, který už má jiný člověk,
 * nic nezapíše (`identifier_taken`) a model dostane jeho jméno a ID na sloučení. Jen v rozhovoru s řemeslníkem, zákazník
 * data lidí nemění (`CustomerNever`). Obě akce mají stejnou třídu rizika; nástroj deklaruje {@see CreatePerson}.
 */
final readonly class RecordPersonTool implements TurnTool
{
    public const string NAME = 'record_person';

    /** Kolik jmenovců nového člověka model dostane na výběr. */
    private const int CANDIDATES = 5;

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapíše člověka nebo firmu, které řekl řemeslník, nebo existujícímu přidá telefon či e-mail. '
        .'Nový: name (celé jméno v 1. pádě, jak ho řekl), telefon a/nebo e-mail, kind a role, jen když plynou z věty; krátké jméno, iniciálu a pády vyplň sám a řemeslníkovi je neukazuj. '
        .'Existující: jen person_id (z hledání, ze záznamu nebo z kandidátů) a jeden kontakt na volání; name, kind, role ani tvary neposílej. '
        .'Neověřený kontakt, který uvedl zákazník (unverified_contacts), potvrdíš tak, že mu ho pošleš jako kontakt. '
        .'Přejmenování je name_person, ne tento nástroj. Po zápisu řemeslníkovi jednou větou řekni, koho a s čím jsi zapsala.';

    /** Volání bez jména i kontaktu. TODO(#746): změna textu pro model bez evalu. */
    public const string NOTHING = 'Nic se nezapsalo: chybí jméno i kontakt. Zeptej se řemeslníka, koho a s jakým číslem nebo e-mailem zapsat.';

    /** Existující člověk dostane jeden kontakt na volání. TODO(#746): změna textu pro model bez evalu. */
    public const string ONE_CONTACT = 'Nic se nezapsalo: existujícímu člověku pošli s person_id právě jeden kontakt, phone nebo email. Druhý zapiš dalším voláním.';

    /** Za kandidáty se jménem nového člověka. TODO(#746): změna textu pro model bez evalu. */
    public const string NAMESAKES = 'Nic se nezaložilo: takové jméno už ve firmě má někdo z kandidátů. Myslí-li řemeslník jednoho z nich, pošli record_person s jeho person_id a kontaktem. '
        .'Je-li to podle řemeslníkovy věty jistě někdo jiný, pošli volání znovu s new_person true. Když to z věty nepoznáš, zeptej se řemeslníka, koho myslí.';

    /** Nový člověk s kontaktem, který má jiný; `%s` je kdo. TODO(#746): změna textu pro model bez evalu. */
    public const string TAKEN_BY_NEW = 'Nic se nezaložilo: ten kontakt už má %s. Řekni řemeslníkovi, komu patří, a zeptej se, jestli jde o téhož člověka; když ano, je už zapsaný a nový nezakládej. '
        .'Když jde o dva záznamy téhož člověka, nabídni sloučení ('.ProposePersonMergeTool::NAME.').';

    /** Existujícímu člověku kontakt, který má jiný; `%s` je kdo. TODO(#746): změna textu pro model bez evalu. */
    public const string TAKEN_BY_OTHER = 'Nic se nezapsalo: ten kontakt už má %s. Řekni řemeslníkovi, komu patří, a nabídni sloučení obou záznamů ('.ProposePersonMergeTool::NAME.'); sám nic neslučuj.';

    private const string REJECTED = 'Nic se nezapsalo: %s Zeptej se řemeslníka, jak to má být správně.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'person_id' => ['type' => 'string', 'description' => 'Jen u existujícího: ID nebo adresa people/… z hledání, ze záznamu nebo z kandidátů, i z dřívějšího tahu.'],
                'name' => ['type' => 'string', 'maxLength' => NameForms::MAX_LENGTH, 'description' => 'Jen u nového: celé jméno člověka nebo firmy v 1. pádě, jak ho řekl řemeslník. Když jméno neřekl, vynech ho.'],
                'kind' => ['type' => 'string', 'enum' => array_column(PersonKind::cases(), 'value'), 'description' => 'Jen u nového: individual (osoba), nebo organization (firma, prodejna, úřad).'],
                'role' => ['type' => 'string', 'enum' => array_column(PersonRole::cases(), 'value'), 'description' => 'Jen u nového a jen když plyne z věty: customer, shop (prodejna), colleague, accountant, helper.'],
                'phone' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Telefon, jak ho řemeslník řekl.'],
                'email' => ['type' => 'string', 'maxLength' => 254, 'description' => 'E-mail, jak ho řemeslník řekl.'],
                'new_person' => ['type' => 'boolean', 'description' => 'True jen po výsledku s kandidáty, když jde podle řemeslníka jistě o jiného, nového člověka.'],
                ...NameForms::schemaProperties(),
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function riskType(): string
    {
        return CreatePerson::class;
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
        $contacts = SaveCustomerContactTool::contacts($call);

        return is_string($call->input['person_id'] ?? null) && trim($call->input['person_id']) !== ''
            ? $this->addContact($call, $run, $contacts)
            : $this->create($call, $run, $contacts);
    }

    /** @param  array<string, string>  $contacts */
    private function addContact(ToolCall $call, ToolRun $run, array $contacts): ToolOutcome
    {
        if (count($contacts) !== 1) {
            return ToolOutcome::error(self::ONE_CONTACT);
        }
        $person = CompanyContext::run($run->turn->companyId, fn (): ?Person => PersonTargets::byId($call));
        if ($person === null) {
            return PersonTargets::unresolved(self::NAME, [], '', $call, SearchRecordsTool::NAME);
        }
        $type = array_key_first($contacts);
        $result = $this->actions->run($run->actor(), new AddPersonIdentifier($person->id, $type, $contacts[$type]), self::key($run, $person->id, $contacts));

        return $this->outcome($result, $run, $person->id, self::TAKEN_BY_OTHER);
    }

    /** @param  array<string, string>  $contacts */
    private function create(ToolCall $call, ToolRun $run, array $contacts): ToolOutcome
    {
        $name = is_string($call->input['name'] ?? null) ? trim($call->input['name']) : '';
        $key = self::key($run, $name, $contacts);
        $earlier = $this->actions->completed($run->actor(), CreatePerson::class, $key);
        if ($earlier !== null) {
            // Obnovené volání (i v dalším tahu téže věty): nový člověk už je zapsaný a jmenovce by našel sám sebe.
            return $this->outcome($earlier, $run, null, self::TAKEN_BY_NEW);
        }
        if ($name === '' && $contacts === []) {
            return ToolOutcome::error(self::NOTHING);
        }
        $namesakes = $name === '' || ($call->input['new_person'] ?? false) === true ? [] : CompanyContext::run($run->turn->companyId, fn (): array => app(PersonSearch::class)->byName($name, self::CANDIDATES));
        if ($namesakes !== []) {
            return PersonTargets::unresolved(self::NAME, $namesakes, self::NAMESAKES);
        }
        $role = PersonRole::tryFrom(is_string($call->input['role'] ?? null) ? $call->input['role'] : '');
        $action = new CreatePerson(
            $name === '' ? null : $name,
            PersonKind::tryFrom(is_string($call->input['kind'] ?? null) ? $call->input['kind'] : '') ?? PersonKind::Individual,
            $role === null ? [] : [$role],
            array_map(fn (string $type): array => ['type' => $type, 'value' => $contacts[$type]], array_keys($contacts)),
            $name === '' ? [] : array_intersect_key($call->input, NameForms::schemaProperties()),
        );

        return $this->outcome($this->actions->run($run->actor(), $action, $key), $run, null, self::TAKEN_BY_NEW);
    }

    /**
     * Klíč zápisu ze zprávy řemeslníka, jako u zápisů kalendáře: tahu, který spadl, obnova téže věty dá stejný příkaz
     * a druhý člověk ani kontakt nevznikne. Kdo a s čím je otisk, ne čitelné osobní údaje.
     *
     * @param  array<string, string>  $contacts
     */
    private static function key(ToolRun $run, string $who, array $contacts): string
    {
        return InvocationKeys::fromMessage(self::NAME, $run->turn->lastInput(), hash('sha256', json_encode([$who, $contacts], JSON_THROW_ON_ERROR)));
    }

    /** Text je z dat výsledku a z databáze, takže je po obnově stejný. `$personId` u přidání kontaktu, u založení je ve výsledku. */
    private function outcome(Result $result, ToolRun $run, ?string $personId, string $taken): ToolOutcome
    {
        if (! $result->ok()) {
            $owner = $result->rejectionCode('') === IdentifierTaken::CODE ? self::described($run, $result->data['owner_person_id'] ?? null) : null;

            return ToolOutcome::fromAction($result, $owner === null ? sprintf(self::REJECTED, (string) $result->reason) : sprintf($taken, $owner));
        }
        $person = self::described($run, $personId ?? $result->data['person_id'] ?? null);
        $said = $personId === null
            ? "Zapsáno: nový člověk {$person}."
            : (($result->data['added'] ?? false) === true || ($result->data['confirmed'] ?? false) === true ? "Zapsáno: {$person} má nový kontakt." : "{$person} ten kontakt už má, nic nového se nezapsalo.");

        return ToolOutcome::fromAction($result, $said.' Řekni řemeslníkovi jednou větou, koho a s čím jsi zapsala.');
    }

    /** Člověk jménem, kontakty a ID pro model; `null`, když ve firmě není. */
    private static function described(ToolRun $run, mixed $personId): ?string
    {
        $person = is_string($personId) ? CompanyContext::run($run->turn->companyId, fn (): ?Person => Person::query()->with('identifiers')->find($personId)) : null;
        if ($person === null) {
            return null;
        }
        $contacts = implode(', ', array_column($person->shownIdentifiers(), 'value'));

        return ($person->display_name ?? 'bez jména').($contacts === '' ? '' : " ({$contacts})")." (person_id {$person->id})";
    }
}
