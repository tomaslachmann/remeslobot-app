<?php

namespace Tests\Support\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Domain\Drawer\DrawerServiceProvider;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Documents\GoldenTotals;

/**
 * Testovací druh záznamu (#842) s mírou (#922): do #850 žádný skutečný druh míru nemá. Záznamy jsou lidé
 * a každý „dluží“ doklad z golden fixtures podle svého jména ({@see $documents}); částku dává
 * `DocumentTotals`, druh ji sám nepočítá. Registruje se jen tagem ({@see register()}), jádro o něm
 * neví. Hranici `excluded()` („Utajený“) sám nikde nevolá: že platí i pro součet, je práce registru.
 *
 * @implements RecordKind<Person>
 */
final class SummedRecordKind implements RecordKind
{
    public const string NAME = 'summed';

    public const string OWED = 'owed';

    /**
     * Jméno člověka => golden fixture dokladu, který dluží. Kdo tu není, do součtu nepatří.
     *
     * @var array<string, string>
     */
    public static array $documents = [];

    /** Kolikrát si registr vzal záznamy druhu: odmítnutý součet nesmí načíst nic. */
    public static int $sourced = 0;

    /** Kolikrát se četl celý záznam: odmítnutá adresa nesmí načíst nic. */
    public static int $reads = 0;

    /** Řadit výpis podle výrazu místo sloupce `created_at`: jméno, u Cyrila a Davida chybí. */
    public static bool $byName = false;

    /**
     * Registr s testovacím druhem navíc, jak ho dostane kdokoli z kontejneru.
     *
     * @param  array<string, string>  $documents  jméno člověka => jméno golden fixture
     */
    public static function register(array $documents = []): RecordKinds
    {
        app()->tag([self::class], DrawerServiceProvider::RECORD_KINDS);
        app()->forgetInstance(RecordKinds::class);
        // Režimy drží registr druhů, se kterým vznikly (`MeasuredReads`).
        app()->forgetInstance(TurnModes::class);
        self::$documents = $documents;
        self::$sourced = 0;
        self::$reads = 0;
        self::$byName = false;

        return app(RecordKinds::class);
    }

    /** Částka dokladu z golden fixture `$case` k úhradě, v haléřích. */
    public static function payable(string $case): int
    {
        return GoldenTotals::compute(GoldenTotals::all()[$case]['input'])->payable;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'money';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            'person_kind' => FilterSchema::oneOf(['individual', 'organization'], 'Osoba, nebo firma.'),
            'person_id' => FilterSchema::reference('Člověk.'),
            ...FilterSchema::period('Vznik záznamu'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        self::$sourced++;

        return Person::query();
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        return $query->top($this->filtered($text->apply($records, ['display_name']), $query)->orderBy('display_name')->orderBy('id'), $this->row(...));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return self::$byName
            ? $query->page($this->filtered($records, $query), $this->row(...), 'sort_name', "case when persons.display_name in ('Cyril', 'David') then null else persons.display_name end")
            : $query->page($this->filtered($records, $query), $this->row(...));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        self::$reads++;
        $person = $records->find($address->id);

        return $person === null ? null : ['address' => $address->toString(), 'name' => $person->display_name];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [new Measure(self::OWED, 'Kolik lidé dluží.', $this->owed(...))];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query->whereNotNull('display_name')->where('display_name', '!=', 'Utajený');
    }

    /**
     * Částky dokladů lidí, kteří odpovídají filtrům dotazu.
     *
     * @param  Builder<Model>  $records
     * @return list<int>
     */
    private function owed(Builder $records, RecordQuery $query): array
    {
        $amounts = [];
        foreach ($this->filtered($records, $query)->get() as $person) {
            $name = $person->getAttribute('display_name');
            $document = is_string($name) ? (self::$documents[$name] ?? null) : null;

            if ($document !== null) {
                $amounts[] = self::payable($document);
            }
        }

        return $amounts;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records
     * @return Builder<TModel>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        [$from, $until] = $query->period(Company::current()->timezone);

        if ($query->filter('person_kind') !== null) {
            $records->where('kind', $query->filter('person_kind'));
        }
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return $records;
    }

    private function row(Person $person): RecordRow
    {
        return new RecordRow(new RecordAddress(self::NAME, $person->id), (string) $person->display_name, date: $person->created_at?->toImmutable());
    }
}
