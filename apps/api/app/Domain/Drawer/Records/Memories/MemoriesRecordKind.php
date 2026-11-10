<?php

namespace App\Domain\Drawer\Records\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Mention;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `memories` (#851): co si Bára pamatuje (CONTEXT: Paměť), aby šlo dohledat „co jsem
 * si poznamenal k Malému“ i „ten kotel, co tekl“. Hledá se v textu paměti; filtruje se podle
 * toho, o kom nebo o čem paměť je, co je zač a kdy si ji Bára zapamatovala.
 *
 * Co Bára už nedrží (`forgotten_at`: zapomenuté i nahrazené opravou), se neukáže nikdy, ani jako
 * prázdný řádek, a paměť o řemeslníkovi dostane jen on sám (zakladatel 10. 11. 2026: „Ano, jen
 * on sám“). Obojí je hranice paměti, ne filtr druhu: drží ji {@see HeldMemories}, jediné místo,
 * kde se paměť čte, takže ji zdroj nese už od začátku.
 * TODO(#285): Hlídač za žádného uživatele nejedná; paměť člena dostane až přes vybavování.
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

    /** Filtr => sloupec, podle kterého zužuje; člověka zužuje {@see filtered()} i přes jeho zakázky. */
    private const array COLUMNS = [
        FilterSchema::JOB => 'job_id',
        self::SUBJECT => 'subject_type',
        self::KIND => 'kind',
    ];

    /** O kom nebo o čem paměť je, říká řádku modul jejího subjektu, stejně jako při vybavování. */
    public function __construct(private RecallSubjects $subjects) {}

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
            FilterSchema::JOB => FilterSchema::reference('Zakázka, o které paměť je.'),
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

        return HeldMemories::for($audience)->with(['person.identifiers', 'job']);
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
            'valid_until' => $memory->valid_until === null ? null : IsoTimeRange::instantIn($memory->valid_until, $timezone),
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
        return 'Hranici paměti (zapomenuté, nahrazené, cizí paměť o řemeslníkovi) drží HeldMemories už ve zdroji; druhá kopie tady by byla druhé místo, kde se o viditelnosti paměti rozhoduje.';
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
     * platnost; původ (odkud to Bára ví) dostane aplikace ke slovu pod pamětí v detailu člověka.
     * Do věty Báry se nedosazuje ({@see Mention::none()}): je to celá věta, Bára ji řekne svými
     * slovy a paměť je pod ní.
     */
    private function row(Memory $memory, Timezone $timezone): RecordRow
    {
        return new RecordRow(
            new RecordAddress(self::NAME, $memory->id),
            (string) $memory->text,
            Mention::none(),
            implode(', ', array_filter([$this->subjects->nameOf($memory), $this->validity($memory, $timezone)], is_string(...))) ?: null,
            $memory->created_at->setTimezone($timezone->name),
            origin: $memory->origin->value,
        );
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
