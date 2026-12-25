<?php

namespace App\Domain\Drawer\Records\Agreements;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Drawer\Records\WritesOnOtherAggregate;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\Kinds\DecidesPermission;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `agreements` (#1618, story #194): dohody, které firma s Bárou teď má (CONTEXT: Dohoda), aby je přečetla
 * v rozhovoru i při hledání: „co smíš sama?“ je výpis dohod o samostatnosti, „jaké máme dohody u Nováka?“ dohody s rozsahem
 * Novák a firma (filtr `person_id`; s `job_id` i dohody zakázky). Hledá se ve větě dohody.
 *
 * Co platí, říká {@see RuleBook} a nikdo jiný: zdroj je jeho platné dohody (ukončená ani nahrazená verze v něm není) a řádek i
 * detail skládá z téhož {@see RuleBookEntry}, který čte přihrádka Dohody a nástroj `end_rule`, takže druhá definice dohody
 * nevzniká. Řádek: věta, pod ní rozsah, od kdy platí. Detail má navíc druh dohody a adresu toho, pro koho platí, a v `id`
 * verzi, kterou ukončí `end_rule`.
 *
 * Viditelnost je stejná jako u přihrádky Dohody (zakladatel 5. 12. 2026: „vše je dohoda“, uživatel dohody vidí).
 * Zákazník čtecí nástroje šuplíku nemá (režimy nástrojů).
 * TODO(#596): po zavedení rolí omezit dohody s rozsahem člověk a zakázka stejně jako přihrádku; popisek rozsahu nese
 * jméno zákazníka.
 *
 * @implements RecordKind<RuleVersion>
 */
final readonly class AgreementsRecordKind implements NothingToExclude, RecordKind, WritesOnOtherAggregate
{
    public const string NAME = 'agreements';

    /** Okamžik, od kdy verze platí: verze vzniká potvrzením a začíná platit v téže chvíli (`valid_during` od `confirmed_at`), podle něj se řadí. */
    private const string VALID_FROM = 'confirmed_at';

    /**
     * Dohoda přečtená společně s popiskem rozsahu pro člověka: načte ji zdroj, ať se popisek nedohledává po řádku.
     *
     * @var WeakMap<RuleVersion, RuleBookEntry>
     */
    private WeakMap $entries;

    public function __construct(private RuleBook $book, private ScopeTypes $scopes, private AutonomyRules $autonomy, private RuleKinds $kinds)
    {
        $this->entries = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'agreements';
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Člověk, pro kterého dohody platí: dohody s rozsahem on sám i dohody celé firmy a rolí a skupin, do kterých patří. Rozsah je u každé dohody v jejím řádku; platí nejkonkrétnější (zakázka, člověk, skupina, role, firma), konkrétnější dohoda o téže oblasti přebíjí obecnější. V oblasti, o které žádná dohoda o samostatnosti není, schvaluje úkony před provedením řemeslník.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, pro kterou dohody platí: dohody zakázky, jejího zákazníka (i rolí a skupin, do kterých patří) a celé firmy. Konkrétnější rozsah přebíjí obecnější.'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        $entries = [];
        foreach ($this->book->entries() as $entry) {
            $entries[$entry->rule->versionId ?? throw new LogicException('Kniha dohod dala větu bez verze.')] = $entry;
        }

        return RuleVersion::query()->whereIn('id', array_keys($entries))->afterQuery(function (Collection $result) use ($entries): void {
            foreach ($result as $version) {
                if ($version instanceof RuleVersion && isset($entries[$version->id])) {
                    $this->entries[$version] = $entries[$version->id];
                }
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($text->apply($records, ['canonical_sentence']), $query)
            ->orderByDesc(self::VALID_FROM)->orderByDesc('id');

        return $query->top($found, fn (RuleVersion $version) => $this->row($version));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (RuleVersion $version) => $this->row($version), self::VALID_FROM);
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $version = $records->find($address->id);

        if (! $version instanceof RuleVersion) {
            return null;
        }
        $entry = $this->entryOf($version);
        $scope = $this->scopes->get((string) $entry->rule->scopeType);
        $scopeKind = $scope->recordKind();

        return [
            'address' => $address->toString(),
            ...$entry->described(Company::current()->timezone),
            'kind' => $version->kind,
            'scope_type' => $version->scope_type,
            'scope' => $scopeKind === null ? null : (new RecordAddress($scopeKind, $version->scope_id))->toString(),
        ];
    }

    /**
     * Co je s Bárou domluvené u zákazníka `$person` (u zakázky `$jobId` i u ní): `autonomy` a `never_initiate` jsou
     * povolení a zákazy spočítané pro něj ({@see AutonomyRules::forModel()}, totéž co tah řemeslníka a složka myšlení), v
     * `agreements` další dohody jen pro něj (ne celé firmy) jiných druhů (tón, volné věty; jen když nějaké jsou). Čte to
     * člověk, zakázka i `get_person_contact`: živá zkouška 20. 12. 2026 ukázala, že výčet syrových vět Haiku
     * nespojil s firemním přehledem, hotovou úroveň ano. Bez zákazníka (skryté číslo) platí jen dohody firmy a zakázky.
     *
     * @return array{autonomy: list<array{area: string, level: string, only_for?: string}>, never_initiate?: list<string>, agreements?: list<array{address: string, sentence: string, applies_to: string}>}
     */
    public function aboutCustomer(?Person $person, ?string $jobId = null): array
    {
        $target = RuleTarget::forCustomer($person, $jobId);
        // Přehled je pro cíl celý (i dohody přebité konkrétnější a „mluvím jen já“ s prázdným přehledem), takže se v
        // `agreements` žádné povolení ani zákaz neopakuje: brána jiné nečte (review #2148 kolo 2, S1).
        $others = array_values(array_filter($this->book->covering($target, beyondCompany: true), fn (RuleBookEntry $entry): bool => ! $this->kinds->get($entry->rule->kind) instanceof DecidesPermission));

        return [
            ...$this->autonomy->forModel($target),
            ...($others === [] ? [] : ['agreements' => array_map(fn (RuleBookEntry $entry): array => [
                'address' => (new RecordAddress(self::NAME, (string) $entry->rule->versionId))->toString(),
                'sentence' => $entry->rule->sentence,
                'applies_to' => $entry->scopeLabel,
            ], $others)]),
        ];
    }

    /** Události `RuleAgreed` a `RuleEnded` patří dohodě (`rule_id`), ne její verzi: podle nich paměť nástrojů pozná, že dohoda skončila. */
    public function aggregateOf(RecordAddress $address): RecordAddress
    {
        $rule = RuleVersion::query()->whereKey($address->id)->value('rule_id');

        return is_string($rule) ? new RecordAddress(self::NAME, $rule) : $address;
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Hranici drží RuleBook: zdroj jsou jen dohody firmy, které teď platí (RLS firmy, ukončené a nahrazené verze v něm nejsou); viditelnost je stejná jako u přihrádky Dohody a každý uživatel firmy je vlastník (TODO(#596) role).';
    }

    /**
     * Dohody, které platí pro člověka nebo zakázku z filtrů: rozsah verze pokrývá cíl, tedy firma, role a skupiny člověka, on
     * sám, u zakázky i ona ({@see RuleBook}). Člověk nebo zakázka, které ve firmě nejsou, nedají nic.
     *
     * @param  Builder<RuleVersion>  $records
     * @return Builder<RuleVersion>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $person = $query->personId();
        $job = $query->filter(FilterSchema::JOB);
        if ($person === null && ! is_string($job)) {
            return $records;
        }
        $target = $this->target($person, is_string($job) ? $job : null);
        $covering = $target === null ? [] : $this->book->covering($target);

        return $records->whereIn('id', array_map(fn (RuleBookEntry $entry): string => (string) $entry->rule->versionId, $covering));
    }

    /**
     * Cíl dohod z filtrů: zákazník s rolemi a skupinami, u zakázky i ona (jediné místo, kde se cíl skládá,
     * {@see RuleTarget::forCustomer()}); `null`, když člověk ani zakázka ve firmě nejsou, nebo zakázka je jiného člověka.
     */
    private function target(?string $person, ?string $job): ?RuleTarget
    {
        if ($job !== null) {
            $found = Job::query()->find($job);
            if ($found === null || ($person !== null && $found->customer_person_id !== $person)) {
                return null;
            }

            return RuleTarget::forCustomer(Person::query()->with('roles')->find($found->customer_person_id), $found->id);
        }
        $customer = Person::query()->with('roles')->find($person);

        return $customer === null ? null : RuleTarget::forCustomer($customer);
    }

    /** Věta dohody, pod ní rozsah a od kdy platí. */
    private function row(RuleVersion $version): RecordRow
    {
        $entry = $this->entryOf($version);

        return new RecordRow(
            new RecordAddress(self::NAME, $version->id),
            $entry->rule->sentence,
            $entry->scopeLabel,
            $entry->rule->validFrom?->setTimezone(Company::current()->timezone->name),
        );
    }

    /**
     * Dohoda s popiskem rozsahu z čtení zdroje: {@see source()} ji přiloží ke každé načtené verzi, takže se kniha nečte po
     * řádku. Verze mimo zdroj druh číst nesmí (registr dává {@see rowOf()} jen záznamy ze zdroje).
     */
    private function entryOf(RuleVersion $version): RuleBookEntry
    {
        return $this->entries[$version] ?? throw new LogicException("Dohoda {$version->id} není ze zdroje druhu agreements: druh ji nesmí číst.");
    }
}
