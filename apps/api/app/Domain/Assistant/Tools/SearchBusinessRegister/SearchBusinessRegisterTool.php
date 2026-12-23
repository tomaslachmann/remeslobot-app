<?php

namespace App\Domain\Assistant\Tools\SearchBusinessRegister;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\BusinessRegister;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\Lookup;
use App\Domain\BusinessRegister\LookupStatus;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Details\CompanyDetails;

/**
 * Čtecí nástroj `search_business_register(ico | name)` (#48 krok 4b, zakladatel 23. 11. 2026: „Bára se doptá, firmy
 * z ARES“): firmu, které chce zákazník fakturovat, dohledá v registru firem ({@see BusinessRegister}) podle IČO, nebo
 * podle obchodního jména, a vrátí název, sídlo, DIČ, plátcovství a údaj o zápisu v rejstříku. Zapsat je navrhne
 * `propose_billing_details` kartou. Firmu řemeslníka samotného převezme karta `propose_company_details` s `register_ico`
 * (#1497); údaj o zápisu je táž věta, kterou by karta zapsala ({@see CompanyDetails::fromRegister()}).
 *
 * Co je IČO a co jméno, rozhodne model (ADR 0041): kód IČO jen ověří kontrolní číslicí ({@see Ico}, strukturovaný
 * identifikátor) a jméno pošle registru beze změny. Výpadek registru je výsledek, ne chyba: Bára se pak řemeslníka
 * zeptá na údaje sama. Jen v režimu řemeslník (zákazník údaje lidí nemění); třída rizika je čtení.
 */
final readonly class SearchBusinessRegisterTool implements Free, TurnTool
{
    public const string NAME = 'search_business_register';

    /** Kolik shod podle jména model dostane; víc ho jen plete, užší dotaz nebo IČO je lepší cesta. */
    private const int NAME_MATCHES = 5;

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Najde firmu nebo živnostníka v registru firem (ARES): název, sídlo, IČO, DIČ, jestli je plátce DPH a zápis v rejstříku. '
        .'Hledej firmu zákazníka i firmu řemeslníka samotného. Pošli ico, když ho řemeslník řekl, jinak name s obchodním jménem. Co najdeš, řemeslníkovi krátce řekni (název a město), ať pozná, že je to ta firma.';

    private const string ONE_OF = 'Pošli buď ico, nebo name, ne obojí ani nic.';

    private const string INVALID_ICO = 'Tohle IČO nemá platný tvar (osm číslic, poslední kontrolní). Ověř si ho u řemeslníka, nehledej jiné.';

    /** Co dál, podle toho, jak hledání dopadlo; shoda vede rovnou k zápisu. */
    private const array HINTS = [
        LookupStatus::Found->value => 'Zákazníkovi je navrhneš zapsat přes propose_billing_details, jen údaje firmy, kterou řemeslník myslí. '
            .'Je-li to firma řemeslníka samotného, navrhni ji přes propose_company_details s register_ico. Firmu s ceased_on nenavrhuj: zanikla, řekni to řemeslníkovi.',
        LookupStatus::NotFound->value => 'Registr takovou firmu nezná. Zeptej se řemeslníka na IČO, nebo na název a adresu. '
            .'Je-li to nová živnost řemeslníka samotného a IČO ti řekl, navrhni ji přes propose_company_details s ico.',
        LookupStatus::TooMany->value => 'Takových firem je moc. Zeptej se řemeslníka na IČO nebo přesnější název a město.',
        LookupStatus::Unavailable->value => 'Registr teď neodpovídá. Zeptej se řemeslníka na název, adresu, IČO a DIČ sám.',
    ];

    public function __construct(private BusinessRegister $register) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'ico' => ['type' => 'string', 'maxLength' => 16, 'description' => 'IČO, jak ho řemeslník řekl (osm číslic).'],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Obchodní jméno firmy, jak ho řemeslník řekl, když IČO nezná.'],
            ],
        ], StrictSchema::JSON_FLAGS));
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

    /** Čte aktuální stav registru, obnovený tah se zeptá znovu. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $ico = self::text($call->input['ico'] ?? null);
        $name = self::text($call->input['name'] ?? null);
        if (($ico === '') === ($name === '')) {
            return ToolOutcome::error(self::ONE_OF);
        }
        try {
            $lookup = $ico !== ''
                ? $this->register->findByIco(Ico::parse($ico))
                : $this->register->searchByName($name, self::NAME_MATCHES);
        } catch (InvalidIco) {
            return ToolOutcome::error(self::INVALID_ICO);
        }

        return SourcedResult::of(self::NAME, self::body($lookup));
    }

    /** @return array<string, mixed> */
    private static function body(Lookup $lookup): array
    {
        return [
            'status' => $lookup->status->value,
            'businesses' => array_map(self::business(...), $lookup->matches),
            ...($lookup->total !== null && $lookup->total > count($lookup->matches) ? ['total' => $lookup->total] : []),
            'hint' => self::HINTS[$lookup->status->value],
        ];
    }

    /** @return array<string, mixed> */
    private static function business(RegisteredBusiness $business): array
    {
        return [
            'ico' => $business->ico->value,
            'name' => $business->name,
            'dic' => $business->dic,
            'vat_payer' => $business->vatPayer,
            'address' => $business->address === null ? null : self::address($business->address),
            'legal_form' => $business->legalFormName,
            'registry_entry' => CompanyDetails::fromRegister($business)->registryEntry,
            ...($business->ceasedOn === null ? [] : ['ceased_on' => $business->ceasedOn]),
        ];
    }

    /** @return array<string, string|null> */
    private static function address(BusinessAddress $address): array
    {
        return [
            'street' => $address->street,
            'building_number' => $address->buildingNumber,
            'city' => $address->city,
            'postal_code' => $address->postalCode,
            'country' => $address->country,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
