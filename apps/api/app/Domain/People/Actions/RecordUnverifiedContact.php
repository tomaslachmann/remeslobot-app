<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonUnverifiedContactRecorded;
use App\Domain\People\Identifiers\AcceptsUnverified;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Identifiers\PreferredIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\People\PersonLookup;

/**
 * Zákazník o sobě řekl telefon nebo e-mail, případně i jméno (#804, zakladatel: „Kontakt se uloží jako neověřený,
 * nikam se automaticky neposílá a nepropojí se s existujícím člověkem. Ozvat se může řemeslník sám.“).
 * Kontakt jde k člověku (`persons.unverified_contacts`, na druh jedna hodnota, nová nahradí starou), ne
 * mezi identifikátory: nepáruje zprávy a nechodí se na něj. Kontakt, který už firma má u jiného člověka,
 * se k tomu člověku nepřipojí; výsledek jen jmenuje jeho ID, aby se to řemeslník dozvěděl. Hodnota i
 * jméno jsou data od zákazníka: jméno doplní jen člověku bez jména, existující nikdy nepřepíše (`named` ve výsledku říká, jestli se jméno uložilo).
 *
 * Stačí cokoli z toho: samotné jméno, telefon, nebo e-mail (zakladatel 4. 12. 2026 ze živého zkoušení, jméno bez
 * kontaktu se neukládalo: „Trochu logiky do toho prosím“). Kontakt, který druh identifikátoru jako neověřený nepřijme
 * (placená linka, {@see AcceptsUnverified}), je neplatný. Odmítnutí: `nothing_to_save` (bez kontaktu i jména),
 * `name_not_storable` (bez kontaktu, jméno nejde uložit), `invalid_identifier` (nic se neuloží ani částečně, ani jméno).
 * Třída rizika je volná: zápis bez dopadu ven, zákazník ho nemůže obrátit proti nikomu jinému.
 * Člověka dává tah, nikdy argument modelu; pod stropem brány ho `Actions::run` ověří proti rozsahu.
 *
 * Známý zákazník (#1996, zakladatel 13. 12. 2026: „Ano, u známého (Doporučeno)“): píše ze svého zapsaného identifikátoru
 * kanálem s ověřeným odesílatelem (`$senderIdentifierId` je identifikátor tohoto člověka, ze kterého přišla zpráva tahu;
 * jestli kanál odesílatele ověřuje, rozhodne volající). Jeho kontakt platí hned: přidá se mezi identifikátory a označí
 * jako uvedený jím samým (`stated_at`), takže zprávy, které zahajujeme, jdou přednostně na něj ({@see PreferredIdentifier}).
 * Nic se nemaže (rozhodnutí orchestrátora k review #2021 B1): dosavadní kontakty i identifikátor, ze kterého píše,
 * zůstanou a odpovědi v rozhovoru jdou dál tam, odkud píše; staré odebírá jen řemeslník ({@see RemovePersonIdentifier}).
 * Výsledek nese dosavadní hodnoty téhož druhu (`added`) a dosavadní jméno, ať jde změna vrátit. Existující jméno
 * přepíše jen výslovná oprava (`$correctsName`, rozhodne model, kód jména neporovnává, ADR 0041); tvary jména se pak
 * doplní znovu. Kontakt, který má jiný člověk, i jemu zůstane neověřený a nepřipojí se. Identifikátor, který tomuto
 * člověku nepatří (návštěvník výlohy, kontaktní osoba), z něj známého neudělá: platí #804 výše.
 */
final readonly class RecordUnverifiedContact implements Action, ConcernsCustomer, Free, PersonalInput
{
    /**
     * @param  array<string, string>  $contacts  hodnota podle druhu identifikátoru (`phone`, `email`)
     * @param  string|null  $senderIdentifierId  ověřený identifikátor, ze kterého přišla zpráva tahu; jen ten tohoto člověka dělá zákazníka známým
     * @param  bool  $correctsName  zákazník výslovně opravuje jméno, které už v záznamu má (platí jen u známého)
     */
    public function __construct(
        public string $personId,
        public ?string $name,
        public array $contacts,
        public ?string $senderIdentifierId = null,
        public bool $correctsName = false,
    ) {}

    public static function personalInput(): array
    {
        return ['name', 'contacts'];
    }

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /**
     * @throws Rejection
     * @throws InvalidIdentifier
     * @throws IdentifierTaken
     */
    public function handle(ActionContext $context): array
    {
        $name = trim((string) $this->name);
        if ($this->contacts === [] && ! NameForms::storable($name)) {
            throw $name === ''
                ? new Rejection('nothing_to_save', 'Chybí jméno, telefon i e-mail.')
                : new Rejection('name_not_storable', 'Jméno v téhle podobě uložit nejde (moc dlouhé nebo s nečitelnými znaky) a telefon ani e-mail nepřišel.');
        }
        $types = app(IdentifierTypes::class);
        $given = array_map(fn (string $type) => $types->identifyUnverified($type, $this->contacts[$type]), array_keys($this->contacts));
        PersonRecords::lockIdentifiers($context, $given);
        $person = UnmergedPerson::lock($this->personId);
        $known = $this->senderIdentifierId !== null && $person->identifiers()->whereKey($this->senderIdentifierId)->exists();
        $lookup = app(PersonLookup::class);
        $stored = $person->unverified_contacts ?? [];
        $matched = $added = [];
        $changed = false;

        foreach ($given as $identifier) {
            $owner = $lookup->find($identifier);
            if ($owner?->id === $person->id || (! $known && ($stored[$identifier->type] ?? null) === $identifier->value)) {
                continue;
            }
            $changed = true;
            if ($known && $owner === null) {
                $added[] = $this->add($context, $person, $identifier);
                if (($stored[$identifier->type] ?? null) === $identifier->value) {
                    unset($stored[$identifier->type]);
                }

                continue;
            }
            $stored[$identifier->type] = $identifier->value;
            $context->record(PersonUnverifiedContactRecorded::class, $person->id, ['type' => $identifier->type]);
            if ($owner !== null) {
                $matched[] = $owner->id;
            }
        }

        $person->unverified_contacts = $stored === [] ? null : $stored;
        // Nepoužitelné jméno (moc dlouhé, nečitelné) kontakt neshodí: jen se vynechá. Známý zákazník jméno i výslovně opraví.
        $previousName = $person->display_name;
        $named = NameForms::storable($name) && ($previousName === null || ($known && $this->correctsName && $previousName !== $name));
        if ($named) {
            // Nové jméno ruší i potvrzené oslovení (#56), stejně jako tvary.
            $person->rename($name);
            $person->short_name = $person->initial = $person->name_forms = null;
            $changed = true;
            $context->record(PersonNamed::class, $person->id);
        }
        if ($changed) {
            $person->save();
            AggregateVersion::advance($person, $person->version);
        }

        // Výmaz člověka vyprázdní i `previous_name` a `added` (`PeopleErasureStep`).
        return [
            'changed' => $changed, 'named' => $named, 'previous_name' => $named ? $previousName : null, 'known' => $known,
            'added' => $added, 'matched_person_ids' => array_values(array_unique($matched)),
        ];
    }

    /**
     * Kontakt známého zákazníka platí hned: přibude mezi identifikátory jako uvedený jím samým. Vrátí jeho druh, hodnotu
     * a dosavadní hodnoty téhož druhu, které zůstávají (normalizované).
     *
     * @return array{type: string, value: string, previous: list<string>}
     *
     * @throws IdentifierTaken
     */
    private function add(ActionContext $context, Person $person, Identifier $identifier): array
    {
        $previous = $person->identifiers()->where('type', $identifier->type)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (PersonIdentifier $old): string => $old->value_normalized)->values()->all();
        PersonRecords::addIdentifier($context, $person, $identifier);
        $person->identifiers()->where('type', $identifier->type)->where('value_normalized', $identifier->value)->update(['stated_at' => now()]);

        return ['type' => $identifier->type, 'value' => $identifier->value, 'previous' => array_values($previous)];
    }
}
