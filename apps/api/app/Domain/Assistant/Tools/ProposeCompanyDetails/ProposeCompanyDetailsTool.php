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
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\DetailsSource;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetCompanyDetails\SetCompanyDetailsCommand;
use App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\SetCompanyDetailsFromRegisterCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Text\Blank;
use Illuminate\Support\Facades\Config;

/**
 * Návrh údajů firmy pro doklady `propose_company_details` (#1474, zakladatel 25. 11. 2026: doptání „máme přesně
 * u vytváření poptávky“): jméno, sídlo, DIČ a údaj o zápisu v rejstříku, jak je řekl řemeslník. Kód je jen ověří
 * a nic nedohledává. Co Bára nepošle, zůstane, jak to firma má; poslaný `null` údaj smaže. Sídlo je jeden údaj
 * a přijde celé, nebo vůbec. Údaje firmy Bára v rozhovoru nevidí, tak je nemá jak poslat celé. Karta ukáže u každého
 * měněného údaje staré → nové. Z volání vznikne karta s odloženým příkazem {@see SetCompanyDetailsCommand}, po souhlasu
 * zapíše {@see ConfirmCompanyDetails} za řemeslníka s verzí firmy, kterou Bára viděla. Jen v režimu řemeslník.
 * Plátcovství DPH změní taky, karta pak chce podpis zařízení (#1498, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO
 * (Doporučeno)“).
 *
 * Nová živnost (#209, zakladatel 23. 12. 2026: „Ano, kartou s podpisem (Doporučeno)“): `ico` je IČO, které řekl
 * řemeslník a registr ho ještě nevede. Zapíše ho táž ruční karta, s podpisem; podle něj pak firmu denně dohledává
 * `RegisterRecheck`. Když registr IČO vede, subjekt zanikl, nebo registr neodpovídá, karta nevznikne.
 *
 * Cesta z registru (#1497): `register_ico` je IČO firmy, kterou Bára našla přes `search_business_register`. Údaje kód
 * načte z registru sám ({@see RegisterSearch::registered()}), z modelu nic nepřebírá, a karta
 * {@see SetCompanyDetailsFromRegisterCommand} je převezme celé se zdrojem `register`. Ruční údaje se s ní neposílají.
 * Registr se ptá dřív, než {@see CommandCards::raise()} otevře kontext firmy: na vnější službu se nečeká v transakci.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_billing_details`): zakládá jen kartu.
 * Nová karta nahradí čekající kartu téhož příkazu: ruční ruční, z registru z registru. Ruční karta a karta z registru
 * můžou čekat zároveň; souhlas s jednou posune verzi firmy a druhá pak skončí konfliktem verze.
 */
final readonly class ProposeCompanyDetailsTool implements TurnTool
{
    public const string NAME = 'propose_company_details';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téhož příkazu (ruční, nebo z registru); karty obou příkazů se nenahrazují. */
    private const array REPLACING = [];

    /** Části sídla; sídlo je jeden údaj, přijde celé, nebo vůbec (review #1496 B1). */
    private const array ADDRESS = ['street', 'building_number', 'city', 'postal_code', 'country'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne řemeslníkovi změnu údajů jeho firmy na dokladech: jméno, sídlo, DIČ a údaj o zápisu v rejstříku, jak je řekl řemeslník; nic si nedomýšlej. '
        .'Pošli jen údaje, které se mění; co nepošleš, zůstane, jak je. Sídlo je jeden údaj: pošli ho celé se všemi částmi. '
        .'Údaj smažeš hodnotou null (třeba firma bez DIČ). Plátcovství DPH pošli, jen když ti řemeslník řekl, že je nebo není plátce; plátce potřebuje DIČ. Změnu plátcovství potvrdí v telefonu (Face ID nebo kód telefonu). '
        .'Firmu z registru navrhneš jen přes register_ico: když ti řemeslník řekne IČO nebo jméno své firmy, najdi ji přes search_business_register a pošli její IČO v register_ico a nic jiného; '
        .'název, sídlo, DIČ, plátcovství i zápis v rejstříku převezme karta z registru sama. '
        .'Jen u nové živnosti, kterou registr ještě nevede, pošli IČO, které řemeslník řekl, v ico spolu s ostatními údaji, které řekl. Změnu IČO a plátcovství potvrdí v telefonu (Face ID nebo kód telefonu). Zapíšou se až po jeho souhlasu. Jak ho dá, ti řekne výsledek.';

    private const string REGISTER_ONLY = 'S register_ico neposílej nic jiného, údaje firmy vezme karta z registru celé.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string IN_REGISTER = 'Firmu s tímhle IČO registr vede. Navrhni ji přes register_ico a nic jiného s ním neposílej.';

    /**
     * Co dál, když firmu z registru převzít nejde (kód z {@see RegisterRejected}); `%d` je `business_register.recheck_days`. TODO(#746): změna textu pro model bez evalu.
     */
    private const array REGISTER_HINTS = [
        RegisterRejected::NOT_FOUND => 'Registr firmu s tímhle IČO nevede. Ověř IČO u řemeslníka; je-li to nová živnost, navrhni IČO v ico a jméno, sídlo a DIČ, jak je řekne, bez register_ico. Řekni mu na rovinu, že zápis IČO potvrdí v telefonu (Face ID nebo kód telefonu) a bez něj faktura neprojde. Zapsané IČO se pak %d dní jednou denně hledá v registru, a až ho registr povede, dostane nabídku údaje převzít.',
        RegisterRejected::CEASED => 'Firma s tímhle IČO v registru zanikla, převzít ji nejde. Řekni to řemeslníkovi a zeptej se, jestli nemá jiné IČO.',
        RegisterRejected::UNAVAILABLE => 'Registr teď neodpovídá. Řekni to řemeslníkovi; jméno, sídlo a DIČ můžeš navrhnout, jak je řekne, bez register_ico a bez ico. Samo se IČO nedoplní: navrhneš ho, až ti o něm řemeslník řekne znovu a registr odpoví.',
    ];

    public function __construct(
        private CommandCards $cards,
        private SetCompanyDetailsCommand $command,
        private SetCompanyDetailsFromRegisterCommand $fromRegister,
        private RegisterSearch $register,
    ) {}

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
                'ico' => $text(16, 'IČO nové živnosti řemeslníka, kterou registr ještě nevede, jak ho řekl. Firmu, kterou registr vede, pošli v register_ico.'),
                'dic' => [...$text(16, 'DIČ (CZ…), null smaže.'), 'type' => ['string', 'null']],
                'vat_payer' => ['type' => 'boolean', 'description' => 'Je firma plátce DPH? Pošli jen při změně.'],
                'register_ico' => ['type' => 'string', 'maxLength' => 16, 'description' => 'IČO firmy řemeslníka, kterou jsi našla přes search_business_register; karta převezme údaje z registru celé. Pak nic dalšího neposílej.'],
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
     * Karta se změnami, nebo proč nevznikla (neúplné sídlo, neplatné DIČ či stát, plátce bez DIČ, nic se nemění; firma
     * z registru: neplatné IČO, registr ji nevede, zanikla, neodpovídá; nová živnost: registr její IČO už vede).
     * Čeká-li už karta se stejnými údaji, druhá nevznikne; s jinými ji nová nahradí ({@see CommandCards}).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $registerIco = $call->input['register_ico'] ?? null;
        $ico = $registerIco ?? $call->input['ico'] ?? null;
        if (! is_string($ico)) {
            return $this->raise($call, $run, null);
        }
        if ($registerIco !== null && count($call->input) > 1) {
            return ToolOutcome::error(self::NOT_PROPOSED.self::REGISTER_ONLY);
        }
        try {
            $business = $this->register->registered($ico);
        } catch (RegisterRejected $rejected) {
            // IČO nové živnosti, které registr ještě nevede, zapíše ruční karta.
            return $registerIco === null && $rejected->reasonCode === RegisterRejected::NOT_FOUND
                ? $this->raise($call, $run, null)
                : ToolOutcome::error(self::NOT_PROPOSED.sprintf(self::REGISTER_HINTS[$rejected->reasonCode], Config::integer('business_register.recheck_days')));
        } catch (InvalidIco $invalid) {
            return ToolOutcome::error(self::NOT_PROPOSED.$invalid->getMessage());
        }

        return $registerIco === null ? ToolOutcome::error(self::NOT_PROPOSED.self::IN_REGISTER) : $this->raise($call, $run, $business);
    }

    /**
     * Karta s údaji, které řekl řemeslník, nebo se subjektem `$business` z registru; vstup se skládá ve firmě tahu
     * ({@see CommandCards::raise()}). Jestli karta chce podpis (IČO a plátcovství ano, ostatní údaje ne), řekne k výsledku
     * jádro tahu z dat karty (`WaitingStepNote`).
     */
    private function raise(ToolCall $call, ToolRun $run, ?RegisteredBusiness $business): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run, $business): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $company = Company::current();
            $command = $business === null ? $this->command : $this->fromRegister;
            try {
                $commandInput = $business === null ? self::input($call, $company) : SetCompanyDetailsFromRegisterCommand::input($company->version, $business);
                $command->validate($commandInput, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $command->text($commandInput), new CommandCall($command->name(), $commandInput));
        }, self::FAILED, self::REPLACING, cardInResult: true);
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
        $ico = is_string($call->input['ico'] ?? null) ? Ico::parse($call->input['ico'])->value : $company->ico;
        // Údaje z registru patří původnímu subjektu, k jinému IČO nepřejdou: co Bára nepošle, karta ukáže jako smazané
        // (review #2267 S1). Ruční oprava jednoho údaje popis subjektu z registru nechává, proto nestačí zdroj údajů.
        $newSubject = $ico !== $company->ico;
        $leavesRegistered = $newSubject && ($company->details_source === DetailsSource::Register || $company->legal_form !== null || $company->legal_form_name !== null);
        $registryEntry = $newSubject && $company->registry_entry_source === DetailsSource::Register ? null : $company->registry_entry;

        return SetCompanyDetailsCommand::input(
            $company->version,
            (string) $sent('name', $company->name),
            is_array($address)
                ? new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country'))
                : new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country),
            $ico,
            $sent('dic', $leavesRegistered ? null : $company->dic),
            is_bool($call->input['vat_payer'] ?? null) ? $call->input['vat_payer'] : ! $leavesRegistered && $company->vat_payer,
            $sent('registry_entry', $registryEntry),
        );
    }
}
