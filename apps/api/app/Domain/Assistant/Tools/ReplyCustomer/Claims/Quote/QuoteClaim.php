<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ExplainsLostSupport;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\KnownToCustomer;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RecordOnJob;
use App\Domain\Company\Company;
use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Tvrzení `quote` (návrh §2.2, #634): Bára zákazníkovi řekne částku a platnost jeho nabídky. Nabídka ve
 * scénáři není, oporu dá jen nabídka zakázky zákazníka místnosti ({@see ScriptContent::$personId}), firma je
 * vždy z tahu. Částku a platnost do textu doplní kód z poslední odeslané verze, tedy z té, kterou zákazník
 * vidí; rozpracovaná úprava se neřekne. Částka je `payable` ze součtů verze ({@see SentQuotes::latest()}),
 * nic se tu nepočítá (ADR 0039); verze bez celočíselné částky oporu nedá, nula se neřekne.
 *
 * K částce patří, jak je to s daní, podle režimů v rekapitulaci verze: s daní v součtech „s DPH“, a když daň
 * odvede zákazník ({@see VatMode::customerOwesVat()}), „bez DPH“ stejnými slovy jako tvrzení `price`
 * (rozhodnutí orchestrátora v review #1353). Na jméno režimu se kód neptá.
 * TODO(#487): nabídka, kde je daň zčásti v částce a zčásti ji odvede zákazník, a režim, který registr nezná,
 * oporu nedají: ani jedna z obou vět by nebyla pravdivá, znění určí účetní.
 *
 * Oporu dá nabídka, která čeká na zákazníka, a nabídka schválená. Nabídka, která nikdy neodešla, odmítnutá,
 * prošlá a nabídka po dni platnosti oporu nedá: zákazníkovi by se řekla cena, která už neplatí, jako u termínu,
 * který skončil (moje volba k #634). U schválené se platnost neříká, už o nic nejde.
 *
 * Nabídka bez opory tah nekončí: `quote_id` může být z paměti nástrojů a nabídka se mezitím mohla změnit, proto
 * Bára dostane radu zjistit stav přes `get_job_details` (#1668, pravidlo průchodu nástroji z #1492). Rada je pro
 * neznámou, cizí i neplatnou nabídku stejná, o cizí nabídce nic neprozradí.
 *
 * Třída rizika jako u ceny (`price`): zakladatel 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“. Nabídka, kterou
 * zákazník dostal, je známý údaj ({@see known()}, #1990) a třída o odpovědi nerozhoduje.
 *
 * Dokud na odeslání čeká novější verze nabídky ({@see SentQuotes::withNewerVersion()}), nemá cena oporu vůbec (zakladatel
 * 25. 12. 2026: „Bez ceny, starší karta neprojde (Doporučeno)“): Bára dostane radu odpovědět bez ceny ({@see UPDATING})
 * a schválení starší karty ani opakování nedoručené zprávy starou cenu nepošle ({@see lostSupport()}). Schválené nabídky
 * se to netýká: platí přijatá verze a úprava nad ní už odejít nemůže.
 */
final readonly class QuoteClaim implements ConfirmUntilGranted, ExplainsLostSupport, GuidesRetry, KnownToCustomer, RecordOnJob
{
    public const string NAME = 'quote';

    public const string UNKNOWN = 'Tuhle nabídku u tohoto zákazníka neznám nebo už neplatí (neodešla, je odmítnutá nebo prošlá), nic neodešlo. Stav jeho nabídek zjisti přes get_job_details.';

    /** TODO(#746): text pro model bez evalu. */
    public const string UPDATING = 'Tuhle nabídku řemeslník upravuje a novou verzi ještě neposlal, její starou cenu teď zákazníkovi neříkej; nic neodešlo. Odpověz mu bez ceny a vlastními slovy řekni, že nabídku řemeslník upravuje.';

    /** TODO(#746): text pro model bez evalu. */
    public const string OUTDATED = 'Cena nabídky v té zprávě je ze staré verze: nabídka se upravuje a nová verze ještě neodešla.';

    /** Stavy, ve kterých částka poslední odeslané verze pro zákazníka platí. */
    private const array STANDING = [Quote::SENT, Quote::ACCEPTED];

    public function __construct(private CustomerJobs $jobs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'quote_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'id odeslané nabídky tohoto zákazníka. Do textu dej {claim:n}: doplní se částka a platnost nabídky, třeba „8 470 Kč s platností do 5. prosince“, u ceny s daní i „s DPH“, bez daně „bez DPH“. Částku, daň ani datum kolem {claim:n} nepiš, třeba „Nabídka vychází na {claim:1}.“'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $standing = $this->standing($claim, $script);
        if ($standing === null) {
            return null;
        }
        [$quote, $revision, $total] = $standing;

        return [
            'id' => $quote->id,
            'state' => $quote->state,
            'revision_no' => $revision->revision_no,
            'total' => $total,
            'valid_until' => $revision->valid_until,
        ];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $standing = $this->standing($claim, $script);
        if ($standing === null) {
            return null;
        }
        [$quote, $revision, $total] = $standing;
        $until = $quote->state === Quote::SENT ? $revision->validUntil() : null;

        return $total.($until === null ? '' : ' s platností do '.SpokenTime::date($until));
    }

    /** Nabídku s oporou zákazník vždy dostal (zakladatel 13. 12. 2026: „Zopakuje sama“). */
    public function known(array $claim, array $support): bool
    {
        return true;
    }

    public function retryAdvice(array $claim, ScriptContent $script): string
    {
        return self::updating($this->shownTo($claim, $script)) ? self::UPDATING : self::UNKNOWN;
    }

    public function stated(array $support): array
    {
        return ['total' => $support['total'], 'valid_until' => $support['valid_until']];
    }

    /** Stejná částka a platnost, i když je v nové verzi. U schválené nabídky o platnost už nejde ({@see phrase()}). */
    public function stillStated(array $stated, array $support): bool
    {
        return ($stated['total'] ?? null) === $support['total']
            && ($support['state'] === Quote::ACCEPTED || ($stated['valid_until'] ?? null) === $support['valid_until']);
    }

    public function lostSupport(array $claim, ScriptContent $script): ?string
    {
        return self::updating($this->shownTo($claim, $script)) ? self::OUTDATED : null;
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function jobIds(array $ids): array
    {
        return Quote::query()->whereKey($ids)->get(['id', 'job_id'])->mapWithKeys(fn (Quote $quote): array => [$quote->id => $quote->job_id])->all();
    }

    /** Bez opory nikdy nekončí: rada {@see retryAdvice()} má přednost. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Nabídka zákazníka místnosti, která už někdy odešla, v jakémkoli stavu; cizí zákazník ani cizí firma ji
     * nenajdou, nabídka zakázky ke kontrole řemeslníka taky ne (#738). Podle `quote_id` tvrzení; čte i
     * tvrzení `handoff`.
     *
     * @param  array<string, mixed>  $claim
     */
    public function shownTo(array $claim, ScriptContent $script): ?Quote
    {
        $id = $claim['quote_id'] ?? null;
        $quote = is_string($id) && Str::isUuid($id) ? Quote::query()->whereKey(strtolower($id))->first() : null;
        if ($quote === null || $quote->state === Quote::DRAFT || $script->personId === null) {
            return null;
        }

        return $this->jobs->ofPerson($script->personId, $quote->job_id) === null ? null : $quote;
    }

    /** Čeká nad nabídkou `$quote` z {@see shownTo()} novější, ještě neodeslaná verze? Cizí nabídka (`null`) ne, o té se nic neprozradí. */
    private static function updating(?Quote $quote): bool
    {
        return $quote !== null && SentQuotes::withNewerVersion([$quote->id]) !== [];
    }

    /**
     * Nabídka, její poslední odeslaná verze a částka, kterou Bára zákazníkovi smí říct; `null`, i když řemeslník nabídku
     * upravuje ({@see updating()}).
     *
     * @param  array<string, mixed>  $claim
     * @return array{Quote, QuoteRevision, string}|null
     */
    private function standing(array $claim, ScriptContent $script): ?array
    {
        $quote = $this->shownTo($claim, $script);
        $revision = $quote === null || self::updating($quote) ? null : self::standingRevision($quote);
        $total = $revision === null ? null : $revision->spokenPayable();

        return $quote === null || $revision === null || $total === null ? null : [$quote, $revision, $total];
    }

    /**
     * Poslední odeslaná verze nabídky, jejíž částka pro zákazníka pořád platí: nabídka čeká na zákazníka a den
     * platnosti neprošel, nebo je schválená; jinak `null`. Pravidlo sdílí i volby slevy (#64). Čte ve firmě
     * z kontextu volajícího. Platnost posuzuje {@see QuoteRevision::lapsedOn()} k dnešku firmy.
     */
    public static function standingRevision(Quote $quote): ?QuoteRevision
    {
        $revision = in_array($quote->state, self::STANDING, true) ? SentQuotes::latest($quote->id) : null;
        $state = $revision === null ? null : QuoteRevision::customerState($quote->state, $revision->validUntil(), Company::current()->today());

        return in_array($state, self::STANDING, true) ? $revision : null;
    }
}
