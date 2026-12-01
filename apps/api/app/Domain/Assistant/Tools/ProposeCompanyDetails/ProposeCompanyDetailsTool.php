<?php

namespace App\Domain\Assistant\Tools\ProposeCompanyDetails;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Text\Blank;

/**
 * Návrh údajů firmy pro doklady `propose_company_details` (#1474, zakladatel 25. 11. 2026: doptání „máme přesně
 * u vytváření poptávky“): jméno, sídlo, DIČ a údaj o zápisu v rejstříku, jak je řekl řemeslník. Kód je jen ověří
 * a nic nedohledává. Co Bára nepošle, zůstane, jak to firma má; poslaný `null` údaj smaže. Sídlo je jeden údaj
 * a přijde celé, nebo vůbec. Údaje firmy Bára v rozhovoru nevidí, tak je nemá jak poslat celé. Karta ukáže u každého
 * měněného údaje staré → nové. Z volání vznikne karta s odloženým příkazem {@see SetCompanyDetailsCommand}, po souhlasu
 * zapíše {@see ConfirmCompanyDetails} za řemeslníka s verzí firmy, kterou Bára viděla. Jen v režimu řemeslník.
 * IČO a plátcovství DPH karta zatím nemění (TODO(#1497) firma z registru, TODO(#1498) podpis podle obsahu).
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_billing_details`): zakládá jen kartu.
 * Na firmu čeká nejvýš jedna karta: nová čekající nahradí.
 */
final readonly class ProposeCompanyDetailsTool implements TurnTool
{
    public const string NAME = 'propose_company_details';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu údajů firmy. */
    private const array REPLACING = [];

    /** Části sídla; sídlo je jeden údaj, přijde celé, nebo vůbec (review #1496 B1). */
    private const array ADDRESS = ['street', 'building_number', 'city', 'postal_code', 'country'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi změnu údajů jeho firmy na dokladech: jméno, sídlo, DIČ a údaj o zápisu v rejstříku, jak je řekl řemeslník; nic si nedomýšlej. '
        .'Pošli jen údaje, které se mění; co nepošleš, zůstane, jak je. Sídlo je jeden údaj: pošli ho celé se všemi částmi. '
        .'Údaj smažeš hodnotou null (třeba firma bez DIČ). IČO a plátcovství DPH se tudy zatím nemění, řemeslník je změní v aplikaci. Zapíšou se až po jeho souhlasu na kartě, tak mu řekni, že je má ke schválení.';

    public function __construct(private CommandCards $cards, private SetCompanyDetailsCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $text = fn (int $max, string $description) => ['type' => 'string', 'maxLength' => $max, 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'name' => $text(255, 'Jméno firmy, jak má být na dokladech (u OSVČ jméno a příjmení, u firmy obchodní firma).'),
                'address' => ['type' => 'object', 'description' => 'Celé sídlo, všechny části.', 'required' => self::ADDRESS, 'properties' => [
                    'street' => $text(255, 'Ulice sídla (u obce bez ulic část obce).'),
                    'building_number' => $text(32, 'Číslo domu, třeba 1522/53a.'),
                    'city' => $text(255, 'Obec.'),
                    'postal_code' => $text(16, 'PSČ.'),
                    'country' => $text(2, 'Stát jako dvoupísmenný kód, CZ.'),
                ], 'additionalProperties' => false],
                'dic' => [...$text(16, 'DIČ (CZ…), null smaže.'), 'type' => ['string', 'null']],
                'registry_entry' => [...$text(200, 'Údaj o zápisu v rejstříku, jak má být na dokladu, třeba „Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6.“; null smaže.'), 'type' => ['string', 'null']],
            ],
            'required' => [],
        ], StrictSchema::JSON_FLAGS));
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
     * Karta se změnami, nebo proč nevznikla (neúplné sídlo, neplatné DIČ či stát, změna IČO nebo plátcovství, nic se nemění). Čeká-li už
     * karta se stejnými údaji, druhá nevznikne; s jinými ji nová nahradí ({@see CommandCards}).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // TODO(#1685): výsledek ponese i text karty (údaje firmy z registru skládá kód), `cardInResult: true`.
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                // Karta se skládá ve firmě tahu ({@see CommandCards::raise()}).
                $input = self::input($call, Company::current());
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetCompanyDetailsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING);
    }

    /**
     * Vstup příkazu: údaje firmy z kontextu, přepsané tím, co Bára poslala, a verze firmy, kterou viděla.
     *
     * @return array<string, mixed>
     *
     * @throws Rejection údaje nemají platný tvar
     */
    private static function input(ToolCall $call, Company $company): array
    {
        // Poslaný `null` údaj smaže, neposlaný zůstane.
        $sent = fn (string $key, ?string $current): ?string => array_key_exists($key, $call->input) && (is_string($call->input[$key]) || $call->input[$key] === null) ? $call->input[$key] : $current;
        $address = $call->input['address'] ?? null;
        $part = fn (string $key): ?string => is_array($address) && is_string($address[$key] ?? null) ? Blank::trimToNull($address[$key]) : null;
        $missing = is_array($address) ? array_filter(self::ADDRESS, fn (string $key) => $part($key) === null) : [];
        if ($missing !== []) {
            throw new Rejection('address_incomplete', 'Sídlo pošli celé, chybí: '.implode(', ', $missing).'.');
        }

        return SetCompanyDetailsCommand::input(
            $company->version,
            (string) $sent('name', $company->name),
            is_array($address)
                ? new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country'))
                : new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country),
            // TODO(#1497), TODO(#1498): IČO a plátcovství DPH schéma nenabízí, zůstanou, jak je firma má.
            $company->ico,
            $sent('dic', $company->dic),
            $company->vat_payer,
            $sent('registry_entry', $company->registry_entry),
        );
    }
}
