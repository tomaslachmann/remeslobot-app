<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonUnverifiedContactRecorded;
use App\Domain\People\Identifiers\AcceptsUnverified;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Internal\PersonRecords;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Names\NameForms;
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
 */
final readonly class RecordUnverifiedContact implements Action, ConcernsCustomer, Free
{
    /**
     * @param  array<string, string>  $contacts  hodnota podle druhu identifikátoru (`phone`, `email`)
     */
    public function __construct(
        public string $personId,
        public ?string $name,
        public array $contacts,
    ) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /**
     * @throws Rejection
     * @throws InvalidIdentifier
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
        $identifiers = PersonRecords::lockIdentifiers($context, array_map(
            fn (string $type) => $types->identifyUnverified($type, $this->contacts[$type]),
            array_keys($this->contacts),
        ));
        $person = UnmergedPerson::lock($this->personId);
        $lookup = app(PersonLookup::class);
        $stored = $person->unverified_contacts ?? [];
        $matched = [];
        $changed = false;
        $named = false;

        foreach ($identifiers as $identifier) {
            $owner = $lookup->find($identifier);
            if ($owner?->id === $person->id || ($stored[$identifier->type] ?? null) === $identifier->value) {
                continue;
            }
            $stored[$identifier->type] = $identifier->value;
            $changed = true;
            $context->record(PersonUnverifiedContactRecorded::class, $person->id, ['type' => $identifier->type]);
            if ($owner !== null) {
                $matched[] = $owner->id;
            }
        }

        $person->unverified_contacts = $stored === [] ? null : $stored;
        // Nepoužitelné jméno (moc dlouhé, nečitelné) kontakt neshodí: jen se vynechá.
        if ($person->display_name === null && NameForms::storable($name)) {
            $person->display_name = $name;
            $changed = $named = true;
            $context->record(PersonNamed::class, $person->id);
        }
        if ($changed) {
            $person->save();
            AggregateVersion::advance($person, $person->version);
        }

        // TODO(#296): vstup příkazu nese jméno a kontakt zákazníka; výmaz člověka je musí smazat i tady.
        return ['changed' => $changed, 'named' => $named, 'matched_person_ids' => array_values(array_unique($matched))];
    }
}
