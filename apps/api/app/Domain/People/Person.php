<?php

namespace App\Domain\People;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Člověk (CONTEXT: Člověk): kdokoli, s kým řemeslník pracovně jedná, osoba i firma.
 * Kořen agregátu: role a identifikátory k němu patří a mění se jen akcemi modulu.
 *
 * @property string $id
 * @property string $company_id
 * @property PersonKind $kind
 * @property string|null $display_name
 * @property string|null $short_name krátké jméno od modelu („Horáková“); chybí, dokud ho nikdo nedodal
 * @property string|null $initial iniciála od modelu („H“)
 * @property array{genitive: string, dative: string, accusative: string, instrumental: string}|null $name_forms pády krátkého jména od modelu
 * @property AccountGender|null $gender rod od modelu, ve kterém se o něm mluví (#2537); `null`, dokud není jistý, a vždy u firmy
 * @property string|null $vocative potvrzené oslovení v 5. pádě („pane Nováku“, #56): řekl nebo potvrdil ho řemeslník, kód ho neodvozuje
 * @property array<string, string>|null $unverified_contacts kontakt, který o sobě uvedl sám zákazník (#804): hodnota podle druhu identifikátoru, nikdo ji neověřil a nic na ni nechodí
 * @property ReplyMode $reply_mode
 * @property string|null $preferred_channel přání kanálu (#1996): jméno kanálu z registru, kterým chce dostávat, co mu zahajujeme; `null` = bez přání
 * @property bool $contact_refused zákaz kontaktu (#1038): zákazník řekl „nepište mi“ a Bára mu sama nepíše žádným kanálem
 * @property string|null $billing_name fakturační údaje (#48) čte a zapisuje jen {@see BillingDetails}
 * @property string|null $billing_street
 * @property string|null $billing_building_number
 * @property string|null $billing_city
 * @property string|null $billing_postal_code
 * @property string|null $billing_country
 * @property string|null $ico
 * @property string|null $dic
 * @property CarbonImmutable|null $erased_at kdy se vymazaly osobní údaje (#296); zbyla jen kostra, na kterou odkazují zakázky a doklady
 * @property int $version
 * @property-read Collection<int, RoleAssignment> $roles
 * @property-read Collection<int, PersonIdentifier> $identifiers
 */
final class Person extends Model
{
    /** Jméno typu entity „člověk“ v odkazech na entity ({@see EntityRef}). */
    public const string ENTITY = 'person';

    public static function ref(string $id): EntityRef
    {
        return new EntityRef(self::ENTITY, $id);
    }

    use BelongsToCompany, HasUuids;

    protected $table = 'persons';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => PersonKind::class,
            'name_forms' => 'array',
            'gender' => AccountGender::class,
            'unverified_contacts' => 'array',
            'reply_mode' => ReplyMode::class,
            'contact_refused' => 'boolean',
            'erased_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * @return HasMany<PersonIdentifier, $this>
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(PersonIdentifier::class);
    }

    /**
     * Dosadí krátké jméno, iniciálu, tvary a rod od modelu (#458, #2537). Ukládá je akce modulu.
     */
    public function applyNameForms(NameForms $forms): void
    {
        $this->short_name = $forms->shortName;
        $this->initial = $forms->initial;
        $this->name_forms = $forms->cases;
        $this->knowGender($forms->gender);
    }

    /** Dosadí jistý rod osoby. Nejistý nic netvrdí, takže známý rod nemaže; to dělá jen nové jméno ({@see self::rename()}). */
    public function knowGender(?AccountGender $gender): void
    {
        $this->gender = $this->kind === PersonKind::Organization ? null : $gender ?? $this->gender;
    }

    /** Je to pojmenovaná osoba, jejíž rod zatím neznáme (starší záznam, nejasné jméno)? */
    public function lacksGender(): bool
    {
        return $this->gender === null && $this->display_name !== null && $this->kind !== PersonKind::Organization;
    }

    /**
     * Vyprázdní osobní údaje a uloží kostru (#296, ADR 0040): jméno s tvary, rodem a oslovením, neověřené kontakty, fakturační údaje
     * a přání kanálu. Že nic z osobních údajů nezůstane, drží i CHECK `persons_erased_empty_check`; nový sloupec s osobním
     * údajem patří sem i do něj. Identifikátory maže akce výmazu.
     */
    public function erase(CarbonImmutable $at): void
    {
        // Údaje prázdného člověka vyprázdní všechna fakturační pole.
        BillingDetails::of(new self)->applyTo($this);
        $this->update(['display_name' => null, 'short_name' => null, 'initial' => null, 'name_forms' => null, 'gender' => null, 'vocative' => null, 'unverified_contacts' => null, 'preferred_channel' => null, 'erased_at' => $at]);
    }

    /**
     * Neověřené kontakty v zápisu pro čtení. Jen k vidění a k tomu, aby se řemeslník mohl ozvat sám:
     * nic se podle nich nepáruje a nic na ně nechodí (#804).
     *
     * @return list<array{type: string, value: string}>
     */
    public function shownUnverifiedContacts(): array
    {
        $types = app(IdentifierTypes::class);

        return array_map(
            fn (string $type, string $value) => ['type' => $type, 'value' => $types->get($type)->shown($value)],
            array_keys($this->unverified_contacts ?? []),
            array_values($this->unverified_contacts ?? []),
        );
    }

    /**
     * Dá se člověku ozvat: má identifikátor, na který jde psát ({@see self::reachableIdentifiers()}), nebo sám uvedl
     * kontakt. Hromadně načti `identifiers` předem.
     */
    public function hasContact(): bool
    {
        return $this->reachableIdentifiers()->isNotEmpty() || $this->unverified_contacts !== null;
    }

    /**
     * Identifikátory, na které jde člověku psát: bez adres, na které si ve firmě někdo stěžoval u poskytovatele jako na
     * spam (#1594, `complained_at`), i když je mezitím někdo odebral a přidal znovu (#244). Jediné místo pro „kam člověku psát“. Hromadně načti `identifiers` předem.
     *
     * @return Collection<int, PersonIdentifier>
     */
    public function reachableIdentifiers(): Collection
    {
        return $this->identifiers->filter(fn (PersonIdentifier $identifier) => $identifier->complained_at === null)->values();
    }

    /**
     * Identifikátory se stížností u poskytovatele jako na spam (#1594), od nejstarší stížnosti.
     * Hromadně načti `identifiers` předem.
     *
     * @return Collection<int, PersonIdentifier>
     */
    public function complainedIdentifiers(): Collection
    {
        return $this->identifiers->diff($this->reachableIdentifiers())->sortBy(fn (PersonIdentifier $identifier) => $identifier->complained_at?->getTimestamp())->values();
    }

    /**
     * Jak člověka pojmenovat, když jméno nemá: jméno, jinak identifikátor, kterým se ukáže
     * v aplikaci; `null`, když nemá ani jedno. Jediné místo pro „komu“ ve faktech o kartě (#805,
     * #824). Hromadně načti `identifiers` předem.
     */
    public function shownName(): ?string
    {
        return $this->display_name ?? $this->shownIdentifier();
    }

    /**
     * Jak člověka ukázat řemeslníkovi ve větě karty: celé jméno i kontakt, ať stejná jména rozezná dřív, než
     * ťukne (návrh přiřazení #478, sloučení #1113). Hromadně načti `identifiers` předem.
     */
    public function cardLabel(): string
    {
        $parts = array_filter([$this->display_name, $this->shownIdentifier()], fn (?string $part) => $part !== null);

        return $parts === [] ? 'člověk bez jména a kontaktu' : implode(', ', $parts);
    }

    /**
     * Nové jméno člověka. Potvrzené oslovení patřilo starému jménu („paní Horáková“ po svatbě neplatí) a kód nové
     * neodvodí (ADR 0041), proto se zruší; stejně rod, který model poznal ze starého jména (#2537). Kdo jméno mění
     * a oslovení nebo rod zná, zapíše je potom. Jediné místo toho pravidla (#56).
     */
    public function rename(string $displayName): void
    {
        $this->display_name = $displayName;
        $this->vocative = null;
        $this->gender = null;
    }

    /**
     * Potvrzené oslovení jako fakt pro Báru (složka, kontext tahu, záznam člověka): klíč `vocative`, dokud ho řemeslník
     * nepotvrdil, chybí. Bára jím zákazníka osloví i ve vlastním textu, sama ho ze jména neskládá.
     *
     * @return array{vocative?: string}
     */
    public function confirmedVocative(): array
    {
        return $this->vocative === null ? [] : ['vocative' => $this->vocative];
    }

    /**
     * Potvrzené oslovení člověka `$personId` pro pozdrav zprávy (#56), nebo `null`: nemá ho, nebo zpráva nemá příjemce.
     * Z kontextu firmy.
     */
    public static function vocativeOf(?string $personId): ?string
    {
        $vocative = $personId === null ? null : self::query()->whereKey($personId)->value('vocative');

        return is_string($vocative) ? $vocative : null;
    }

    /**
     * Krátké jméno, iniciála a pády krátkého jména, jak je dodal model (#458); `null`, dokud je nikdo
     * nedodal. Jediné místo, odkud je čtou místnost, Šuplík i zakázka; nikdo je neodvozuje ze jména (ADR 0041).
     *
     * @return array{short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}
     */
    public function nameShapes(): array
    {
        return ['short_name' => $this->short_name, 'initial' => $this->initial, 'name_forms' => $this->name_forms];
    }

    /**
     * Identifikátor, kterým se člověk bez jména ukáže v aplikaci (první, který dostal), v zápisu
     * pro čtení; `null`, když žádný nemá. Hromadně načti `identifiers` předem.
     */
    public function shownIdentifier(): ?string
    {
        return $this->shownIdentifiers()[0]['value'] ?? null;
    }

    /**
     * Všechny identifikátory člověka v zápisu pro čtení, od prvního, který dostal. Hromadně načti
     * `identifiers` předem.
     *
     * @return list<array{type: string, value: string}>
     */
    public function shownIdentifiers(): array
    {
        $types = app(IdentifierTypes::class);

        return array_values($this->identifiers->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->map(fn (PersonIdentifier $identifier) => ['type' => $identifier->type, 'value' => $types->get($identifier->type)->shown($identifier->value_normalized)])
            ->all());
    }
}
