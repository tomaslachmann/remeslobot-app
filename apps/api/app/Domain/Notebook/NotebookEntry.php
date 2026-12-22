<?php

namespace App\Domain\Notebook;

use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\PersonErasure\NotebookErasureStep;
use App\Domain\Notebook\Reminders\Recurrence;
use App\Domain\Units\Unit;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Záznam Zápisníku (CONTEXT: Zápisník, #299): jedna věc v seznamu, který si řemeslník nebo Bára pojmenuje („Nákup“,
 * „Půjčovna“…). Seznam je jen jméno u záznamu, kód podle něj nic nerozlišuje. Zapisují ho jen akce
 * {@see AddNotebookEntry} a {@see ChangeNotebookEntryState} přes `Actions::run`; model nikdo neukládá.
 * Záznamy u zakázek vymazaného člověka maže {@see NotebookErasureStep} (#1569).
 * TODO(#1570): text záznamu bez zakázky (třeba jméno v něm) výmaz člověka nepokrývá.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $job_id
 * @property string $list
 * @property string $text
 * @property string|null $quantity
 * @property Unit|null $unit
 * @property string $origin {@see self::ORIGINS}
 * @property string $state {@see self::STATES}
 * @property int $version posouvá výslovně každá akce, která řádek mění (ADR 0038)
 * @property CarbonImmutable|null $remind_at okamžik příštího upozornění, `null` = nic nepřipomíná (#300)
 * @property array<string, mixed>|null $recurrence opakování připomínky ({@see Recurrence})
 * @property CarbonImmutable $created_at
 * @property-read Job|null $job
 */
final class NotebookEntry extends Model
{
    use BelongsToCompany, HasUuids;

    public const string OPEN = 'open';

    public const string DONE = 'done';

    public const string CANCELLED = 'cancelled';

    /** Stavy záznamu: otevřený, hotový (odškrtnutý), zrušený. Zrušení je stav, ne smazání. */
    public const array STATES = [self::OPEN, self::DONE, self::CANCELLED];

    /** Původ záznamu: z rozhovoru, nebo převzatý z nabídky zakázky (UC-2). */
    public const array ORIGINS = ['conversation', 'quote'];

    protected $table = 'notebook_entries';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'unit' => Unit::class,
            'version' => 'integer',
            'remind_at' => 'immutable_datetime',
            'recurrence' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Zakázka záznamu; `null` u záznamu bez zakázky.
     *
     * @return BelongsTo<Job, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    /**
     * Zúží dotaz na záznamy seznamu téhož jména bez ohledu na velikost písmen (jediná definice „téhož seznamu“ pro
     * zápis i čtení; žádná další normalizace, diakritika a tvary zůstávají na modelu).
     *
     * @template TQuery of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function inList(object $query, string $list): object
    {
        $query->whereRaw('lower(list) = lower(?)', [$list]);

        return $query;
    }

    /** Množství s jednotkou („2 ks“, „3,5“), nebo `null` bez množství. */
    public function amount(): ?string
    {
        if ($this->quantity === null) {
            return null;
        }
        $number = str_replace('.', ',', rtrim(rtrim($this->quantity, '0'), '.'));

        return $this->unit === null ? $number : "{$number} {$this->unit->label()}";
    }

    /**
     * Záznam pro výsledek nástroje a čtení v šuplíku.
     *
     * Připomínka (#300) je u záznamu, který ji má: `remind_at` v pásmu firmy a `repeat` (četnost, krok, den, čas dne).
     *
     * @return array{entry_id: string, list: string, text: string, amount: string|null, job_id: string|null, state: string, origin: string, remind_at?: string, repeat?: array<string, mixed>}
     */
    public function described(): array
    {
        $reminder = $this->remind_at === null ? [] : ['remind_at' => IsoTimeRange::instantIn($this->remind_at, Company::current()->timezone)];

        return [
            'entry_id' => $this->id, 'list' => $this->list, 'text' => $this->text, 'amount' => $this->amount(),
            'job_id' => $this->job_id, 'state' => $this->state, 'origin' => $this->origin,
            ...$reminder, ...($this->recurrence === null ? [] : ['repeat' => $this->recurrence]),
        ];
    }
}
