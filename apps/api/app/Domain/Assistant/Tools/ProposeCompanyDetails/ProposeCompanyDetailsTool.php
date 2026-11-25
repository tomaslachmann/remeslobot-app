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

/**
 * Návrh údajů firmy pro doklady `propose_company_details` (#1474, zakladatel 25. 11. 2026: doptání „máme přesně
 * u vytváření poptávky“): jméno, sídlo, IČO, DIČ, plátcovství DPH a údaj o zápisu v rejstříku. Co firmě chybí, vidí
 * Bára ve složce firmy (`known_so_far`) a doptá se sama; údaje bere z `search_business_register`, nebo od řemeslníka.
 * Kód je jen ověří a nic nedohledává. Co Bára nepošle, zůstane, jak to firma má (sídlo se mění celé): údaje firmy
 * v rozhovoru nevidí, tak je nemá jak poslat celé. Karta ukáže celé údaje po změně. Z volání vznikne karta s odloženým příkazem {@see SetCompanyDetailsCommand},
 * po souhlasu zapíše {@see ConfirmCompanyDetails} za řemeslníka s verzí firmy, kterou Bára viděla. Jen v režimu
 * řemeslník; seznámení (#303) ho znovupoužije.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_billing_details`): zakládá jen kartu, i se
 * změnou plátcovství DPH. Na firmu čeká nejvýš jedna karta: nová čekající nahradí.
 */
final readonly class ProposeCompanyDetailsTool implements TurnTool
{
    public const string NAME = 'propose_company_details';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu údajů firmy. */
    private const array REPLACING = [];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi zápis údajů jeho firmy na doklady: jméno, sídlo, IČO, DIČ, plátcovství DPH a údaj o zápisu v rejstříku. '
        .'Firmu dohledej přes search_business_register, jinak jen to, co řekl řemeslník; nic si nedomýšlej. '
        .'Pošli jen to, co se má změnit; co nepošleš, zůstane, jak je. Sídlo pošli celé. Zapíšou se až po jeho souhlasu na kartě, tak mu řekni, že je má ke schválení.';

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
                'address' => ['type' => 'object', 'properties' => [
                    'street' => $text(255, 'Ulice sídla (u obce bez ulic část obce).'),
                    'building_number' => $text(32, 'Číslo domu, třeba 1522/53a.'),
                    'city' => $text(255, 'Obec.'),
                    'postal_code' => $text(16, 'PSČ.'),
                    'country' => $text(2, 'Stát jako dvoupísmenný kód, CZ.'),
                ], 'additionalProperties' => false],
                'ico' => $text(16, 'IČO.'),
                'dic' => $text(16, 'DIČ, jak ho má registr (CZ…).'),
                'vat_payer' => ['type' => 'boolean', 'description' => 'Je firma plátce DPH? Z registru, nebo jak řekl řemeslník.'],
                'registry_entry' => $text(200, 'Údaj o zápisu v rejstříku, jak má být na dokladu, třeba „Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6.“'),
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
     * Karta s údaji, nebo proč nevznikla (neplatné IČO, DIČ či stát, plátce bez DIČ, nic se nemění). Čeká-li už
     * karta se stejnými údaji, druhá nevznikne; s jinými ji nová nahradí ({@see CommandCards}).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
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
        $sent = fn (string $key, ?string $current): ?string => is_string($call->input[$key] ?? null) ? $call->input[$key] : $current;
        $address = $call->input['address'] ?? null;
        $part = fn (string $key): ?string => is_array($address) && is_string($address[$key] ?? null) ? $address[$key] : null;
        $vatPayer = $call->input['vat_payer'] ?? null;

        return SetCompanyDetailsCommand::input(
            $company->version,
            (string) $sent('name', $company->name),
            is_array($address)
                ? new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country'))
                : new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country),
            $sent('ico', $company->ico),
            $sent('dic', $company->dic),
            is_bool($vatPayer) ? $vatPayer : $company->vat_payer,
            $sent('registry_entry', $company->registry_entry),
        );
    }
}
