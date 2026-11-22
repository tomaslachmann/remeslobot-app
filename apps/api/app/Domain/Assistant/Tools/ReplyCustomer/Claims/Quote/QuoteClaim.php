<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Company\Company;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Tvrzení `quote` (návrh §2.2, #634): Bára zákazníkovi řekne částku a platnost jeho nabídky. Nabídka ve
 * scénáři není, oporu dá jen nabídka zakázky zákazníka místnosti ({@see ScriptContent::$personId}), firma je
 * vždy z tahu. Částku a platnost do textu doplní kód z poslední odeslané verze, tedy z té, kterou zákazník
 * vidí; rozpracovaná úprava se neřekne. Částka je `payable` ze součtů verze ({@see SentQuotes::latest()}),
 * nic se tu nepočítá (ADR 0039); verze bez celočíselné částky oporu nedá, nula se neřekne.
 *
 * K částce patří, jak je to s daní, podle dat verze: s daní v součtech „s DPH“, a když daň odvede zákazník
 * (verze nese povinný text režimu, dnes přenesená daňová povinnost), „bez DPH“ jako u tvrzení `price`
 * (rozhodnutí orchestrátora v review #1353). TODO(#487): znění u režimů bez daně potvrdí účetní.
 *
 * Oporu dá nabídka, která čeká na zákazníka, a nabídka schválená. Nabídka, která nikdy neodešla, odmítnutá,
 * prošlá a nabídka po dni platnosti oporu nedá: zákazníkovi by se řekla cena, která už neplatí, jako u termínu,
 * který skončil (moje volba k #634). U schválené se platnost neříká, už o nic nejde.
 *
 * Třída rizika a konec tahu bez opory jako u ceny (`price`): zakladatel 7. 11. 2026: „Bez ceny a termínu
 * sama (Recommended)“.
 *
 * TODO(#47): model zatím nemá odkud `quote_id` vzít: tah zákazníka nabídky nečte (`get_job_status` je nevrací).
 * Dokud je kontext tahu nebo čtecí nástroj nedodá, tvrzení `quote` ani `handoff.quote_id` nenaplní.
 */
final readonly class QuoteClaim implements ClaimKind, ConfirmUntilGranted
{
    public const string NAME = 'quote';

    /** Stavy, ve kterých částka poslední odeslané verze pro zákazníka platí. */
    private const array STANDING = [Quote::SENT, Quote::ACCEPTED];

    public function __construct(private CustomerJobs $jobs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'quote_id' => ['type' => 'string', 'description' => 'id odeslané nabídky tohoto zákazníka. Do textu dej {claim:n}: doplní se částka a platnost nabídky, třeba „8 470 Kč s platností do 5. prosince“, u ceny s daní i „s DPH“, bez daně „bez DPH“. Částku, daň ani datum kolem {claim:n} nepiš, třeba „Nabídka vychází na {claim:1}.“'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $standing = $this->standing($claim, $script);
        if ($standing === null) {
            return null;
        }
        [$quote, $revision] = $standing;

        return [
            'id' => $quote->id,
            'state' => $quote->state,
            'revision_no' => $revision->revision_no,
            'total' => self::total($revision),
            'valid_until' => $revision->valid_until,
        ];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $standing = $this->standing($claim, $script);
        if ($standing === null) {
            return null;
        }
        [$quote, $revision] = $standing;
        $until = $quote->state === Quote::SENT ? self::validUntil($revision) : null;

        return self::total($revision).($until === null ? '' : ' s platností do '.SpokenTime::date($until));
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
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

    /**
     * Nabídka a její poslední odeslaná verze, jejíž částku Bára zákazníkovi smí říct.
     *
     * @param  array<string, mixed>  $claim
     * @return array{Quote, QuoteRevision}|null
     */
    private function standing(array $claim, ScriptContent $script): ?array
    {
        $quote = $this->shownTo($claim, $script);
        $revision = $quote !== null && in_array($quote->state, self::STANDING, true) ? SentQuotes::latest($quote->id) : null;
        if ($quote === null || $revision === null || ! is_int($revision->totals['payable'] ?? null)) {
            return null;
        }
        $until = self::validUntil($revision);
        $lapsed = $quote->state === Quote::SENT && $until !== null
            && $until->compare(Company::current()->timezone->localDate(CarbonImmutable::now())) < 0;

        return $lapsed ? null : [$quote, $revision];
    }

    /**
     * Částka k úhradě ze součtů verze, jak ji čte člověk, a jak je to s daní. Volá se jen s verzí
     * ze {@see standing()}, která celočíselnou částku má.
     */
    private static function total(QuoteRevision $revision): string
    {
        $totals = $revision->totals;
        $payable = is_int($totals['payable'] ?? null) ? $totals['payable'] : 0;
        $vat = is_int($totals['vat'] ?? null) ? $totals['vat'] : 0;
        // Povinný text režimu na verzi znamená daň mimo částku (odvede ji zákazník); na jméno režimu se kód neptá.
        $taxNote = $vat > 0 ? ' s DPH' : (($totals['notices'] ?? []) === [] ? '' : ' bez DPH');

        return SpokenAmount::of($payable, $revision->currency).$taxNote;
    }

    private static function validUntil(QuoteRevision $revision): ?LocalDate
    {
        return $revision->valid_until === null ? null : LocalDate::fromString($revision->valid_until);
    }
}
