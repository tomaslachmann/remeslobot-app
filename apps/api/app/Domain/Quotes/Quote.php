<?php

namespace App\Domain\Quotes;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventType;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Pdf\QuoteRenders;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Kořen nabídky. Verze agregátu chrání příkazy; `revision_no` čísluje verze obsahu.
 * Stav říká, jak je na tom poslední odeslaná verze, kterou zákazník vidí: rozpracovaná úprava
 * (koncept, `sent_at is null`) ho nemění, dokud se neodešle (rozhodnutí orchestrátora 21. 11. 2026, #273).
 * Vícepráce patří nové nabídce téže zakázky (CONTEXT), ne schválené nabídce; odmítnutou nebo prošlou
 * nabídku jde upravit a poslat znovu (zakladatel 21. 11. 2026: „Smí, nová verze (Recommended)“); staženou také,
 * nové odeslání ji zase otevře (#1541).
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $state
 * @property int $version
 * @property int|null $last_line_key poslední přidělený klíč řádku ({@see Content\QuoteLine::$key}); čerstvě založená nabídka ho ještě nenačetla
 * @property string|null $accepted_revision_id verze, kterou zákazník přijal (ADR 0006); jen ve stavu `accepted`
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $decline_reason nepovinný důvod odmítnutí od zákazníka (#1542); jen ve stavu `declined`
 */
final class Quote extends Model
{
    use BelongsToCompany, HasUuids;

    /** Nabídka, která ještě nikdy neodešla. */
    public const string DRAFT = 'draft';

    /** Poslední odeslaná verze čeká na zákazníka. */
    public const string SENT = 'sent';

    /** Zákazník schválil verzi `accepted_revision_id` ({@see AcceptQuote}): měnit už nejde, vícepráce jsou nová nabídka. */
    public const string ACCEPTED = 'accepted';

    /** Zákazník odmítl; úprava a nové odeslání jsou dovolené. */
    public const string DECLINED = 'declined';

    /** Platnost uplynula; úprava a nové odeslání jsou dovolené. Stav dnes nic nenastavuje, platnost počítá {@see QuoteRevision::lapsedOn()}. */
    public const string EXPIRED = 'expired';

    /** Řemeslník odeslanou nabídku stáhl (#1541): zákazník ji nepřijme; úprava a nové odeslání jsou dovolené. */
    public const string WITHDRAWN = 'withdrawn';

    /** Stav pro zákazníka, když poslední odeslané verzi uplynula platnost. Neukládá se. */
    public const string LAPSED = 'lapsed';

    /** Všechny stavy; stejné hodnoty hlídá CHECK `quotes_state_check`. */
    public const array STATES = [self::DRAFT, self::SENT, self::ACCEPTED, self::DECLINED, self::EXPIRED, self::WITHDRAWN];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'accepted_at' => 'immutable_datetime'];
    }

    /** Poslední verze, i rozpracovaný koncept. */
    public function latestRevision(): QuoteRevision
    {
        return QuoteRevision::query()->where('quote_id', $this->id)->orderByDesc('revision_no')->firstOrFail();
    }

    /**
     * Smaže nabídku se všemi verzemi a jejich položkami. Odeslanou verzi databáze smazat dá, jen když nabídka na odpověď
     * nečeká a zákazník ji nepřijal; řádky PDF ({@see QuoteRenders::erase()}) musí zmizet dřív. Volající drží její zámek.
     */
    public function deleteWithRevisions(): void
    {
        self::deleteRevisions(QuoteRevision::query()->where('quote_id', $this->id));
        $this->delete();
    }

    /** Smaže rozepsanou úpravu, kterou zákazník nikdy neviděl; odeslané verze a stav zůstanou. Volající drží zámek nabídky. */
    public function deleteUnsentRevision(): void
    {
        self::deleteRevisions(QuoteRevision::query()->where('quote_id', $this->id)->whereNull('sent_at'));
    }

    /** @param  Builder<QuoteRevision>  $revisions */
    private static function deleteRevisions(Builder $revisions): void
    {
        DB::table('quote_lines')->whereIn('revision_id', $revisions->clone()->select('id'))->delete();
        $revisions->delete();
    }

    /** @throws Rejection */
    public static function forChange(string $id, int $expectedVersion): self
    {
        $quote = LockedAggregate::find(self::class, $id);
        AggregateVersion::expect($quote, $expectedVersion);
        if ($quote->state === self::ACCEPTED) {
            throw new Rejection('quote_closed', 'Schválenou nabídku už nelze upravit. Vícepráce patří do nové nabídky.');
        }

        return $quote;
    }

    /**
     * Uloží kořen, posune jeho verzi a zapíše událost změny.
     *
     * @param  class-string<EventType>  $event
     * @return array{quote_id: string, revision_id: string, revision_no: int, version: int}
     */
    public function recordChange(ActionContext $context, QuoteRevision $revision, string $event): array
    {
        $this->save();
        AggregateVersion::advance($this, $this->version);

        return $this->recorded($context, $revision, $event);
    }

    /**
     * Událost s vazbou na zakázku a verzi, bez obsahu nabídky, a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @return array{quote_id: string, revision_id: string, revision_no: int, version: int}
     */
    public function recorded(ActionContext $context, QuoteRevision $revision, string $event): array
    {
        $context->record($event, $this->id, ['job_id' => $this->job_id, 'revision_id' => $revision->id, 'revision_no' => $revision->revision_no]);

        return ['quote_id' => $this->id, 'revision_id' => $revision->id, 'revision_no' => $revision->revision_no, 'version' => $this->version];
    }
}
