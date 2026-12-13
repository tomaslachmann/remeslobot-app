<?php

namespace App\Domain\Assistant\Tools\RecordPerson;

use App\Domain\Actions\InvocationKeys;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperations;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;

/**
 * Nástroj na člověka `record_person` (#1563, #1566): řemeslník větou zapíše člověka nebo firmu, přidá jim kontakt,
 * špatný kontakt odebere, nebo zapíše přání kanálu (#1996). Co se stane, určuje povinný argument `operation`: operace jsou moduly v registru
 * {@see PersonOperations}, nástroj jen najde tu pravou. Jen v rozhovoru s řemeslníkem, zákazník data lidí
 * nemění (`CustomerNever`). Akce lidí, které operace volají, mají stejnou třídu rizika, jen přání kanálu je volné
 * (přání člověka o něm samém, `SetPreferredChannel`); nástroj deklaruje {@see CreatePerson}.
 */
final readonly class RecordPersonTool implements TurnTool
{
    public const string NAME = 'record_person';

    /** Pole s kanálem přání (operace `prefer_channel`, #1996). */
    public const string CHANNEL_FIELD = 'preferred_channel';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Zapíše člověka nebo firmu, které řekl řemeslník, existujícímu přidá telefon či e-mail, špatný mu odebere, nebo zapíše, kudy chce zprávy dostávat. '
        .'operation: %s. Přejmenování je name_person, ne tento nástroj.';

    public function __construct(private PersonOperations $operations, private ChannelWish $wish) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $description = sprintf(self::DESCRIPTION, implode('; ', array_map(fn (PersonOperation $operation): string => $operation->description(), $this->operations->all())));

        return new Tool(self::NAME, $description, json_encode([
            'type' => 'object',
            'properties' => [
                'operation' => ['type' => 'string', 'enum' => $this->operations->names(), 'description' => 'Co s člověkem udělat.'],
                'person_id' => ['type' => 'string', 'description' => 'Jen u existujícího: ID nebo adresa people/… z hledání, ze záznamu nebo z kandidátů, i z dřívějšího tahu.'],
                'name' => ['type' => 'string', 'maxLength' => NameForms::MAX_LENGTH, 'description' => 'Jen u nového: celé jméno člověka nebo firmy v 1. pádě, jak ho řekl řemeslník. Když jméno neřekl, vynech ho.'],
                'kind' => ['type' => 'string', 'enum' => array_column(PersonKind::cases(), 'value'), 'description' => 'Jen u nového: individual (osoba), nebo organization (firma, prodejna, úřad).'],
                'role' => ['type' => 'string', 'enum' => array_column(PersonRole::cases(), 'value'), 'description' => 'Jen u nového a jen když plyne z věty: customer, shop (prodejna), colleague, accountant, helper.'],
                'phone' => ['type' => 'string', 'maxLength' => 32, 'description' => 'Telefon, jak ho řemeslník řekl; u odebrání ten, který se odebere.'],
                'email' => ['type' => 'string', 'maxLength' => 254, 'description' => 'E-mail, jak ho řemeslník řekl; u odebrání ten, který se odebere.'],
                self::CHANNEL_FIELD => $this->wish->schema('Jen u přání kanálu: kanál, kterým chce člověk zprávy od firmy dostávat (SMS je sms, e-mail email).'),
                'new_person' => ['type' => 'boolean', 'description' => 'True jen po výsledku s kandidáty, když jde podle řemeslníka jistě o jiného, nového člověka.'],
                ...NameForms::schemaProperties(),
            ],
            'required' => ['operation'],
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
        // Operaci z výčtu hlídá schéma nástroje ještě před během.
        $operation = $call->input['operation'] ?? null;

        return $this->operations->get(is_string($operation) ? $operation : '')->run($call, $run);
    }

    /**
     * Klíč zápisu ze zprávy řemeslníka, jako u zápisů kalendáře: tahu, který spadl, obnova téže věty dá stejný příkaz
     * a druhý člověk ani kontakt nevznikne. `$parts` (kdo a s čím) jsou otisk, ne čitelné osobní údaje.
     *
     * @param  list<mixed>  $parts
     */
    public static function key(ToolRun $run, array $parts): string
    {
        return InvocationKeys::fromMessage(self::NAME, $run->turn->lastInput(), hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR)));
    }

    /** Člověk jménem, kontakty a ID pro model; `null`, když ve firmě není. */
    public static function described(ToolRun $run, mixed $personId): ?string
    {
        $person = is_string($personId) ? CompanyContext::run($run->turn->companyId, fn (): ?Person => Person::query()->with('identifiers')->find($personId)) : null;
        if ($person === null) {
            return null;
        }
        $contacts = implode(', ', array_column($person->shownIdentifiers(), 'value'));

        return ($person->display_name ?? 'bez jména').($contacts === '' ? '' : " ({$contacts})")." (person_id {$person->id})";
    }
}
