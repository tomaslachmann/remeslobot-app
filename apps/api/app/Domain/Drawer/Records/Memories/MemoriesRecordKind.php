<?php

namespace App\Domain\Drawer\Records\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Memories\Authors\MemoryAuthors;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\Job\JobRecall;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Druh záznamu `memories` (#851): co si Bára pamatuje (CONTEXT: Paměť), aby šlo dohledat „co jsem
 * si poznamenal k Malému“ i „ten kotel, co tekl“. Hledá se v textu paměti; filtruje se podle
 * toho, o kom nebo o čem paměť je, co je zač a kdy si ji Bára zapamatovala.
 *
 * Co Bára už nedrží (`forgotten_at`: zapomenuté i nahrazené opravou), se neukáže nikdy, ani jako
 * prázdný řádek, paměť o řemeslníkovi dostane jen on sám (zakladatel 10. 11. 2026: „Ano, jen
 * on sám“) a paměť o penězích jen vlastník firmy (#975). To vše je hranice paměti, ne filtr
 * druhu: drží ji {@see HeldMemories}, jediné místo, kde se paměť čte, takže ji zdroj nese už od
 * začátku.
 * Hlídač za žádného uživatele nejedná, dostane jen paměť firmy; paměť člena až podle
 * TODO(#192) ve `WatcherMode`, až bude vědět, do čího rozhovoru píše.
 *
 * Paměť, které platnost vypršela, Bára dál drží; řádek proto říká, dokdy platila, aby ji nebrala
 * jako dnešní.
 *
 * Kdo paměť přes čtecí nástroje dostane, říkají režimy nástrojů (#843): zákazník ani telefon ne.
 *
 * @implements RecordKind<Memory>
 */
final readonly class MemoriesRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'memories';

    private const string SUBJECT = 'subject';

    private const string KIND = 'kind';

    /** Filtr => sloupec, podle kterého zužuje; člověka a zakázku zužuje {@see filtered()} i přes jejich vazby. */
    private const array COLUMNS = [
        self::SUBJECT => 'subject_type',
        self::KIND => 'kind',
    ];

    /**
     * Kdo z firmy Báře paměť řekl, pro člena firmy, za kterého se čte ({@see MemoryAuthors}): naráz
     * pro všechny paměti, které dotaz vrátí, ne pro každý řádek zvlášť. Kdo za žádného člena
     * nejedná, třeba zákazník nebo Hlídač, autora nedostane.
     *
     * @var WeakMap<Memory, array{you: bool, name: string|null, gender: AccountGender|null}>
     */
    private WeakMap $authors;

    /**
     * O kom nebo o čem paměť je, říká řádku modul jejího subjektu, stejně jako při vybavování;
     * co patří k zakázce, říká modul zakázky stejně, jako co se Báře u zakázky vybaví.
     */
    public function __construct(private RecallSubjects $subjects, private JobRecall $jobRecall)
    {
        $this->authors = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'agreements';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Člověk, o kterém paměť je; přijdou i paměti o zakázkách, kde je zákazníkem.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, o které paměť je; přijdou i paměti o jejím zákazníkovi.'),
            self::SUBJECT => FilterSchema::oneOf(array_column(MemorySubject::cases(), 'value'), 'O kom nebo o čem paměť je: person o člověku, job o zakázce, tradesman o řemeslníkovi samotném, none bez vazby.'),
            self::KIND => FilterSchema::oneOf(array_column(MemoryKind::cases(), 'value'), 'Co je paměť zač: fact fakt, preference jak to kdo chce, vocabulary slovo, které řemeslník používá.'),
            ...FilterSchema::period('Kdy si to Bára zapamatovala'),
        ]);
    }

    /**
     * Co Bára drží a smí ukázat tomu, za koho se čte: člen firmy je posluchačem sám, kdo za
     * žádného člena nejedná, dostane jen paměť firmy.
     */
    public function source(Actor $actor): Builder
    {
        $audience = $actor->actsForUser() && $actor->id !== null ? MemoryAudience::member($actor->id) : MemoryAudience::firm();

        return HeldMemories::for($audience)->with(['person.identifiers', 'job'])->afterQuery(function (Collection $result) use ($audience): void {
            /** @var Collection<int, Memory> $memories */
            $memories = $result;
            $authors = $audience->memberId === null ? [] : MemoryAuthors::heardBy($memories, $audience->memberId);
            foreach ($memories as $memory) {
                if (isset($authors[$memory->id])) {
                    $this->authors[$memory] = $authors[$memory->id];
                }
            }
        });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;
        $found = $this->filtered($text->apply($records, ['text']), $query, $timezone)->orderByDesc('created_at')->orderByDesc('id');

        return $query->top($found, fn (Memory $memory) => $this->row($memory, $timezone));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        $timezone = Company::current()->timezone;

        return $query->page($this->filtered($records, $query, $timezone), fn (Memory $memory) => $this->row($memory, $timezone));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $memory = $records->find($address->id);

        if ($memory === null) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return [
            'address' => $address->toString(),
            'text' => $memory->text,
            'kind' => $memory->kind->value,
            'subject' => $this->subject($memory),
            // Původ: odkud to Bára ví a odkdy.
            'origin' => $memory->origin->value,
            'remembered_at' => IsoTimeRange::instantIn($memory->created_at, $timezone),
            'valid_until' => self::validUntil($memory, $timezone),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record, Company::current()->timezone);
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
        return 'Hranici paměti (zapomenuté, nahrazené, cizí paměť o řemeslníkovi, peníze jen vlastníkovi) drží HeldMemories už ve zdroji; druhá kopie tady by byla druhé místo, kde se o viditelnosti paměti rozhoduje.';
    }

    /**
     * @param  Builder<Memory>  $records
     * @return Builder<Memory>
     */
    private function filtered(Builder $records, RecordQuery $query, Timezone $timezone): Builder
    {
        [$from, $until] = $query->period($timezone);
        $person = $query->filter(FilterSchema::PERSON);

        // „Co jsem si poznamenal ke Svobodovi“ je i to, co Bára ví o jeho zakázkách (návrh §4.2).
        if ($person !== null) {
            $records->where(fn (Builder $about) => $about
                ->where('person_id', $person)
                ->orWhereHas('job', fn (Builder $jobs) => $jobs->where('customer_person_id', $person)));
        }
        // K zakázce patří i to, co Bára ví o jejím zákazníkovi, stejně jako se jí to u zakázky vybaví (zakladatel 11. 11. 2026).
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $this->jobRecall->touchedBy($records, $job);
        }
        foreach (self::COLUMNS as $filter => $column) {
            if ($query->filter($filter) !== null) {
                $records->where($column, $query->filter($filter));
            }
        }
        if ($from !== null) {
            $records->where('created_at', '>=', $from);
        }
        if ($until !== null) {
            $records->where('created_at', '<', $until);
        }

        return $records;
    }

    /**
     * O kom nebo o čem paměť je, s adresou záznamu, ke kterému patří.
     * TODO(#297): člověk a zakázka u paměti míjejí `excluded()` svých druhů (i v řádku výsledku);
     * až některý začne něco vyřazovat (omezení zpracování, role z #596), musí to platit i tady.
     *
     * @return array<string, string|null>
     */
    private function subject(Memory $memory): array
    {
        $subject = ['type' => $memory->subject_type->value];

        if ($memory->person_id !== null) {
            return [...$subject, 'address' => (new RecordAddress(PeopleRecordKind::NAME, $memory->person_id))->toString(), 'name' => $memory->person?->shownName()];
        }
        if ($memory->job_id !== null) {
            return [...$subject, 'address' => (new RecordAddress(JobsRecordKind::NAME, $memory->job_id))->toString(), 'title' => $memory->job?->title];
        }

        return $subject;
    }

    /**
     * Řádek je paměť celá (je to jedna věta) a pod ní, o kom nebo o čem je a dokdy platí, má-li
     * platnost; původ (odkud to Bára ví) dostane aplikace ke slovu pod pamětí v detailu člověka
     * a zakázky. Jen aplikaci ke kreslení jde v `memory` kdo z firmy to Báře řekl a dokdy paměť
     * platí: model obojí nedostane, platnost už má větou pod pamětí.
     */
    private function row(Memory $memory, Timezone $timezone): RecordRow
    {
        return new RecordRow(
            new RecordAddress(self::NAME, $memory->id),
            (string) $memory->text,
            implode(', ', array_filter([$this->subjects->nameOf($memory), $this->validity($memory, $timezone)], is_string(...))) ?: null,
            $memory->created_at->setTimezone($timezone->name),
            origin: $memory->origin->value,
            memory: AppOnly::each([
                'author' => $this->authors[$memory] ?? null,
                'valid_until' => self::validUntil($memory, $timezone),
            ]),
        );
    }

    /** Okamžik, kdy paměť přestala nebo přestane platit, v pásmu firmy; `null` u paměti bez omezené platnosti. */
    private static function validUntil(Memory $memory, Timezone $timezone): ?string
    {
        return $memory->valid_until === null ? null : IsoTimeRange::instantIn($memory->valid_until, $timezone);
    }

    /**
     * Dokdy paměť platí, nebo že už neplatí; `null` u paměti bez omezené platnosti. Platí jen před
     * svým koncem: přesně v něm už ne, stejně jako platnost při zápisu (`RememberMemory`).
     */
    private function validity(Memory $memory, Timezone $timezone): ?string
    {
        if ($memory->valid_until === null) {
            return null;
        }
        // Hodina bez úvodní nuly, jak ji píše i `SpokenTime` („8:00“).
        $until = $memory->valid_until->setTimezone($timezone->name)->format('j. n. Y G:i');

        return $memory->valid_until->isFuture() ? "platí do {$until}" : "platilo do {$until}, už neplatí";
    }
}
