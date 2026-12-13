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
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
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
 * (`$senderIdentifierId` je identifikátor tohoto člověka, ze kterého přišla zpráva tahu). Jeho kontakt platí hned: jde
 * mezi identifikátory, nahradí jeho dosavadní kontakty téhož druhu (i ten, ze kterého píše) a neověřený téhož druhu
 * zmizí; jméno opraví i existující (tvary jména se doplní znovu). Kontakt, který má jiný člověk, i jemu zůstane
 * neověřený a nepřipojí se. Odebrat kontakt bez náhrady smí jen řemeslník ({@see RemovePersonIdentifier}). Identifikátor,
 * který tomuto člověku nepatří (návštěvník výlohy píše bez identifikátoru), z něj známého neudělá: platí #804 výše.
 */
final readonly class RecordUnverifiedContact implements Action, ConcernsCustomer, Free
{
    /**
     * @param  array<string, string>  $contacts  hodnota podle druhu identifikátoru (`phone`, `email`)
     * @param  string|null  $senderIdentifierId  identifikátor, ze kterého přišla zpráva tahu; jen ten tohoto člověka dělá zákazníka známým
     */
    public function __construct(
        public string $personId,
        public ?string $name,
        public array $contacts,
        public ?string $senderIdentifierId = null,
    ) {}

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
        PersonRecords::lockIdentifiers($context, [...$given, ...$this->replaceable($types)]);
        $person = UnmergedPerson::lock($this->personId);
        $known = $this->senderIdentifierId !== null && $person->identifiers()->whereKey($this->senderIdentifierId)->exists();
        $lookup = app(PersonLookup::class);
        $stored = $person->unverified_contacts ?? [];
        $matched = $verified = [];
        $changed = false;

        foreach ($given as $identifier) {
            $owner = $lookup->find($identifier);
            if ($owner?->id === $person->id || (! $known && ($stored[$identifier->type] ?? null) === $identifier->value)) {
                continue;
            }
            $changed = true;
            if ($known && $owner === null) {
                $this->replace($context, $person, $identifier);
                unset($stored[$identifier->type]);
                $verified[] = $identifier->type;

                continue;
            }
            $stored[$identifier->type] = $identifier->value;
            $context->record(PersonUnverifiedContactRecorded::class, $person->id, ['type' => $identifier->type]);
            if ($owner !== null) {
                $matched[] = $owner->id;
            }
        }

        $person->unverified_contacts = $stored === [] ? null : $stored;
        // Nepoužitelné jméno (moc dlouhé, nečitelné) kontakt neshodí: jen se vynechá. Známý zákazník jméno i opraví.
        $named = NameForms::storable($name) && ($person->display_name === null || ($known && $person->display_name !== $name));
        $renamed = $named && $person->display_name !== null;
        if ($named) {
            $person->display_name = $name;
            $person->short_name = $person->initial = $person->name_forms = null;
            $changed = true;
            $context->record(PersonNamed::class, $person->id);
        }
        if ($changed) {
            $person->save();
            AggregateVersion::advance($person, $person->version);
        }

        // TODO(#296): vstup příkazu nese jméno a kontakt zákazníka; výmaz člověka je musí smazat i tady.
        return ['changed' => $changed, 'named' => $named, 'renamed' => $renamed, 'known' => $known, 'verified' => $verified, 'matched_person_ids' => array_values(array_unique($matched))];
    }

    /**
     * Dosavadní identifikátory člověka těch druhů, které kontakt nese: známému zákazníkovi je nový kontakt nahradí, proto
     * se zamykají spolu s ním (pořadí zámků {@see PersonRecords}). Bez identifikátoru odesílatele nic.
     *
     * @return list<Identifier>
     *
     * @throws InvalidIdentifier
     */
    private function replaceable(IdentifierTypes $types): array
    {
        $old = [];
        $stored = $this->senderIdentifierId === null ? [] : PersonIdentifier::query()->where('person_id', $this->personId)->whereIn('type', array_keys($this->contacts))->get();
        foreach ($stored as $identifier) {
            $old[] = $types->identify($identifier->type, $identifier->value_normalized);
        }

        return $old;
    }

    /**
     * Kontakt známého zákazníka platí hned: přibude mezi identifikátory a dosavadní téhož druhu odeberou.
     *
     * @throws IdentifierTaken
     */
    private function replace(ActionContext $context, Person $person, Identifier $identifier): void
    {
        PersonRecords::addIdentifier($context, $person, $identifier);
        $person->identifiers()->where('type', $identifier->type)->where('value_normalized', '<>', $identifier->value)->get()
            ->each(fn (PersonIdentifier $old) => PersonRecords::removeIdentifier($context, $person, $old));
    }
}
