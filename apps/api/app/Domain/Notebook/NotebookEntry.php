<?php

namespace App\Domain\Notebook;

use App\Domain\Jobs\Job;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Units\Unit;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Záznam Zápisníku (CONTEXT: Zápisník, #299): jedna věc v seznamu, který si řemeslník nebo Bára pojmenuje („Nákup“,
 * „Půjčovna“…). Seznam je jen jméno u záznamu, kód podle něj nic nerozlišuje. Zapisují ho jen akce
 * {@see AddNotebookEntry} a {@see ChangeNotebookEntryState} přes `Actions::run`; model nikdo neukládá.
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
     * @return array{entry_id: string, list: string, text: string, amount: string|null, job_id: string|null, state: string, origin: string}
     */
    public function described(): array
    {
        return [
            'entry_id' => $this->id, 'list' => $this->list, 'text' => $this->text, 'amount' => $this->amount(),
            'job_id' => $this->job_id, 'state' => $this->state, 'origin' => $this->origin,
        ];
    }
}
