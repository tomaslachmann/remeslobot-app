<?php

namespace App\Domain\Notebook\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\Recurrence;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Units\Unit;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše záznam do seznamu Zápisníku (#299, story #70 UC-1, UC-2): seznam, text, volitelně množství s jednotkou,
 * zakázka a původ přišly ve strukturovaném vstupu modelu; akce je jen ověří (tvar, meze, zakázka téže firmy),
 * nic nečte z textu. Nový záznam je otevřený.
 *
 * Seznam, který už ve firmě je, se zapíše jeho dosavadním jménem i při jiné velikosti písmen, ať se jeden seznam
 * nerozpadne na dva. Stejný otevřený záznam (týž seznam, text i zakázka bez ohledu na velikost písmen) se znovu
 * nezapíše: akce vrátí ten dosavadní s `already_open`. Když ale řemeslník řekl tutéž věc s časem připomínky,
 * čas i opakování dosavadního záznamu se přepíšou na nové („odložení větou“), výsledek nese, co bylo (`previous_reminder`);
 * záznam bez času (i po odeslané jednorázové připomínce) čas dostane. Bez času ve větě se připomínka záznamu nemění.
 * Bára zapisuje sama na výslovný pokyn; nic nejde ven.
 *
 * O kom záznam je (`personIds`, #1569), určil model; akce lidi jen ověří a uloží vedle textu, ať záznam najde výmaz
 * člověka i bez zakázky. K vymazanému člověku se nic nezapíše (`person_erased`). Když tatáž otevřená věc o někom z nich
 * ještě nebyla, k dosavadnímu záznamu se jen doplní (`people_added`).
 *
 * Připomínka (#300) je vlastnost záznamu, ne zvláštní druh: čas `remindAt` (okamžik v budoucnu, předal ho model v ISO 8601)
 * a volitelné opakování (četnost, krok, den v měsíci). V čas upozornění pošle plánovač ({@see FireNotebookReminder}).
 */
final readonly class AddNotebookEntry implements Action, CustomerNever, FreeForUser, PersonalInput
{
    public const string ADDED = 'added';

    public const string ALREADY_OPEN = 'already_open';

    public const int LIST_LIMIT = 60;

    public const int TEXT_LIMIT = 300;

    /** O kolika lidech nejvýš jeden záznam je. */
    public const int PEOPLE_LIMIT = 10;

    public const string TOO_MANY_PEOPLE = 'Záznam může být nejvýš o '.self::PEOPLE_LIMIT.' lidech.';

    /** Nejvzdálenější čas připomínky: o víc let dopředu je to spíš chyba v roce než připomínka. */
    public const int MAX_YEARS_AHEAD = 5;

    /** Největší množství, které sloupec `quantity` (12, 3) unese. */
    public const float MAX_QUANTITY = 999999999.999;

    /** @param  list<string>  $personIds  ID lidí, o kterých záznam je */
    public function __construct(
        public string $list,
        public string $text,
        public ?float $quantity,
        public ?Unit $unit,
        public ?string $jobId,
        public string $origin,
        public ?CarbonImmutable $remindAt = null,
        public ?string $repeat = null,
        public int $repeatEvery = 1,
        public ?int $repeatDay = null,
        public array $personIds = [],
    ) {}

    public static function personalInput(): array
    {
        return ['list', 'text'];
    }

    /**
     * @throws Rejection i `person_erased` u zakázky vymazaného zákazníka a záznamu o vymazaném člověku
     * @throws ConflictException zakázka mezitím přešla na jiného zákazníka
     * @throws ModelNotFoundException cizí nebo neexistující zakázka nebo člověk (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        // Lidé a zakázka napřed, hodnoty až po nich: odmítnutí kvůli hodnotě by text o vymazaném nechalo ve vstupu příkazu
        // napořád, po `person_erased` se rediguje (#1569).
        $personIds = $this->lockPeople();
        if ($this->jobId !== null) {
            // Text jsou volná slova: k zakázce vymazaného zákazníka nepřibude (#1569).
            JobCustomer::shareForText($this->jobId);
        }
        $list = trim($this->list);
        $text = trim($this->text);
        $this->assertValues($list, $text);
        $recurrence = $this->recurrence();
        $known = NotebookEntry::inList(DB::table('notebook_entries'), $list)->orderBy('created_at')->value('list');
        $list = is_string($known) ? $known : $list;
        $existing = $this->openEntry($list, $text);
        if ($existing !== null) {
            return $this->alreadyOpen($existing, $recurrence, $personIds);
        }

        $id = (string) Str::uuid7();
        try {
            // Savepoint: porušený unikátní index nesmí shodit celou transakci akce.
            DB::transaction(fn () => DB::table('notebook_entries')->insert([
                'id' => $id, 'company_id' => $context->companyId(), 'job_id' => $this->jobId, 'list' => $list, 'text' => $text,
                'quantity' => $this->quantity === null ? null : number_format($this->quantity, 3, '.', ''), 'unit' => $this->unit?->value,
                'origin' => $this->origin, 'state' => NotebookEntry::OPEN, 'created_at' => now(), 'updated_at' => now(),
                'remind_at' => $this->remindAt?->toIso8601String(), 'recurrence' => $recurrence === null ? null : json_encode($recurrence->toArray(), JSON_THROW_ON_ERROR),
            ]));
        } catch (UniqueConstraintViolationException $race) {
            // Souběžný tah zapsal tutéž otevřenou věc mezi kontrolou a vložením (index `notebook_entries_open_unique`).
            $existing = $this->openEntry($list, $text) ?? throw $race;

            return $this->alreadyOpen($existing, $recurrence, $personIds);
        }
        $this->linkPeople($id, $personIds);

        return ['entry_id' => $id, 'outcome' => self::ADDED];
    }

    /**
     * Lidé, o kterých záznam je, zamčení `FOR SHARE` do konce transakce, takže souběžný výmaz i sloučení počkají; ID
     * sloučeného vede na výsledného. Se zákazníkem zakázky se zamykají najednou v pořadí podle ID, jako při sloučení.
     *
     * @return list<string> ID výsledných lidí bez opakování
     *
     * @throws ModelNotFoundException
     * @throws Rejection
     */
    private function lockPeople(): array
    {
        if ($this->personIds === []) {
            return [];
        }
        if (count($this->personIds) > self::PEOPLE_LIMIT) {
            throw new Rejection('too_many_people', self::TOO_MANY_PEOPLE);
        }
        $people = UnmergedPerson::shareCurrentMany([...$this->personIds, ...($this->jobId === null ? [] : [JobCustomer::of($this->jobId)])]);
        $ids = [];
        foreach ($this->personIds as $personId) {
            $person = $people[strtolower($personId)];
            UnmergedPerson::refuseErased($person);
            $ids[] = $person->id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $personIds
     * @return int kolik lidí u záznamu přibylo
     */
    private function linkPeople(string $entryId, array $personIds): int
    {
        return DB::table('notebook_entry_people')->insertOrIgnore(array_map(fn (string $personId): array => [
            'id' => (string) Str::uuid7(), 'company_id' => Company::current()->id, 'entry_id' => $entryId, 'person_id' => $personId,
        ], $personIds));
    }

    /**
     * Otevřený záznam téhož seznamu, textu (bez ohledu na velikost písmen) a zakázky, jinak `null`. Zamkne ho: záznam, který právě maže
     * výmaz člověka, tak zápis po čekání nenajde a založí nový.
     *
     * @return array{id: string, quantity: string|null, unit: string|null, remind_at: string|null, recurrence: string|null}|null
     */
    private function openEntry(string $list, string $text): ?array
    {
        $row = NotebookEntry::inList(DB::table('notebook_entries'), $list)->whereRaw('lower(text) = lower(?)', [$text])
            ->where('job_id', $this->jobId)->where('state', NotebookEntry::OPEN)->lockForUpdate()->first(['id', 'quantity', 'unit', 'remind_at', 'recurrence']);
        /** @var array{id: string, quantity: string|null, unit: string|null, remind_at: string|null, recurrence: string|null}|null $found */
        $found = $row === null ? null : (array) $row;

        return $found;
    }

    /**
     * Dosavadní záznam zůstává; když řemeslník řekl jiné množství nebo jednotku než u něj, výsledek to nese
     * (`amount_differs`), ať se Bára zeptá, jestli ho má změnit. Čas a opakování se naopak přepíšou, když je
     * řemeslník řekl a liší se (`reminder_changed`, co bylo v `previous_reminder`).
     *
     * @param  array{id: string, quantity: string|null, unit: string|null, remind_at: string|null, recurrence: string|null}  $existing
     * @param  list<string>  $personIds
     * @return array{entry_id: string, outcome: string, amount_differs: bool, reminder_changed: bool, people_added?: true, previous_reminder?: array{remind_at: string|null, repeat: array<string, mixed>|null}}
     */
    private function alreadyOpen(array $existing, ?Recurrence $recurrence, array $personIds): array
    {
        $requested = $this->quantity === null ? null : number_format($this->quantity, 3, '.', '');
        $differs = $requested !== null && ($requested !== number_format((float) $existing['quantity'], 3, '.', '') || $this->unit?->value !== $existing['unit']);
        $peopleAdded = $this->linkPeople($existing['id'], $personIds) > 0;
        if ($peopleAdded) {
            DB::table('notebook_entries')->where('id', $existing['id'])->update(['updated_at' => now(), 'version' => DB::raw('version + 1')]);
        }
        $result = ['entry_id' => $existing['id'], 'outcome' => self::ALREADY_OPEN, 'amount_differs' => $differs, 'reminder_changed' => false, ...($peopleAdded ? ['people_added' => true] : [])];

        /** @var array<string, mixed>|null $storedRepeat */
        $storedRepeat = $existing['recurrence'] === null ? null : json_decode($existing['recurrence'], true, 512, JSON_THROW_ON_ERROR);
        $same = $existing['remind_at'] !== null && $this->remindAt?->equalTo(CarbonImmutable::parse($existing['remind_at'])) === true && $storedRepeat == $recurrence?->toArray();
        if ($this->remindAt === null || $same) {
            return $result;
        }
        DB::table('notebook_entries')->where('id', $existing['id'])->where('state', NotebookEntry::OPEN)->update([
            'remind_at' => $this->remindAt->toIso8601String(), 'recurrence' => $recurrence === null ? null : json_encode($recurrence->toArray(), JSON_THROW_ON_ERROR),
            'updated_at' => now(), 'version' => DB::raw('version + 1'),
        ]);
        $zone = Company::current()->timezone;

        return [...$result, 'reminder_changed' => true, 'previous_reminder' => [
            'remind_at' => $existing['remind_at'] === null ? null : IsoTimeRange::instantIn(CarbonImmutable::parse($existing['remind_at']), $zone),
            'repeat' => $storedRepeat,
        ]];
    }

    /** @throws Rejection */
    private function assertValues(string $list, string $text): void
    {
        if ($list === '' || mb_strlen($list) > self::LIST_LIMIT) {
            throw new Rejection('invalid_list', 'Seznam potřebuje krátký název, nejvýš na '.self::LIST_LIMIT.' znaků.');
        }
        if ($text === '' || mb_strlen($text) > self::TEXT_LIMIT) {
            throw new Rejection('invalid_text', 'Záznam potřebuje text, nejvýš na '.self::TEXT_LIMIT.' znaků.');
        }
        if ($this->quantity !== null && ($this->quantity <= 0 || $this->quantity > self::MAX_QUANTITY)) {
            throw new Rejection('invalid_quantity', 'Množství musí být kladné číslo.');
        }
        if ($this->unit !== null && $this->quantity === null) {
            throw new Rejection('unit_without_quantity', 'Jednotka patří jen k množství.');
        }
        if (! in_array($this->origin, NotebookEntry::ORIGINS, true)) {
            throw new Rejection('invalid_origin', 'Původ záznamu je z rozhovoru, nebo z nabídky.');
        }
    }

    /** @throws Rejection */
    private function recurrence(): ?Recurrence
    {
        if ($this->remindAt === null) {
            if ($this->repeat !== null) {
                throw new Rejection('repeat_without_time', 'Opakování patří jen k připomínce s časem.');
            }

            return null;
        }
        if ($this->remindAt <= CarbonImmutable::now()) {
            throw new Rejection('reminder_in_past', 'Čas připomínky už byl, potřebuju budoucí okamžik.');
        }
        if ($this->remindAt > CarbonImmutable::now()->addYears(self::MAX_YEARS_AHEAD)) {
            throw new Rejection('reminder_too_far', 'Čas připomínky je moc daleko, nejvýš '.self::MAX_YEARS_AHEAD.' let dopředu.');
        }

        return $this->repeat === null ? null : Recurrence::start($this->repeat, $this->repeatEvery, $this->repeatDay, $this->remindAt, Company::current()->timezone);
    }
}
