<?php

namespace App\Domain\Assistant\Tools\SaveJobAddress;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Proposals\TurnKey;

/**
 * Uložení adresy k zakázce s nabídkou míst z mapy (#866, zakladatel v #818: „Hned neověřená“, „Pamatovat nabídnuté“):
 * text se uloží jako neověřený a s ním `place_id`, která k němu geocoding nabídl. Kód adresu nerozkládá a mezi návrhy
 * nevybírá (ADR 0041). Jedno místo pro uložení adresy zákazníkem (`save_job_address`) i zakázku z věty řemeslníka
 * (`create_job`, #1573).
 *
 * Výpadek geocodingu ani nepoužitelná nabídka adresu nezastaví: uloží se bez nabídky. Geocoding je síť, volá se mimo
 * transakci, před akcí. Po obnově tahu může nabídnout něco jiného, proto má uložení s nabídkou klíč podle nabídky
 * a zakázky: stejná nabídka se přehraje, jiná je nové uložení téhož textu, které jen nahradí nabídku.
 */
final readonly class GeocodedJobSite
{
    /** Odmítnutí akce, po kterém se adresa uloží bez nabídky (recenze #869). */
    private const string UNUSABLE_OFFER = 'invalid_offered_places';

    /**
     * @param  list<AddressCandidate>  $candidates  nabídka, která se k adrese uložila; prázdná, když žádná
     */
    private function __construct(
        public Result $result,
        public array $candidates,
        public GeocodingStatus $status,
    ) {}

    /** Uloží `$address` k zakázce `$jobId` pod klíčem běhu `$run`. */
    public static function save(ToolRun $run, string $jobId, string $address): self
    {
        // Síť, proto mimo transakci: `Actions::run` si ji otevře až pro zápis.
        $found = app(Geocoding::class)->search($address);
        $candidates = $found->candidates;
        $result = $candidates === [] ? null : self::saveOffered($run, $jobId, $address, $candidates);
        if ($result === null || (! $result->ok() && $result->rejectionCode('') === self::UNUSABLE_OFFER)) {
            $candidates = [];
            $result = app(Actions::class)->run($run->actor(), new SetJobSite($jobId, $address), $run->idempotencyKey);
        }

        return new self($result, $candidates, $found->status);
    }

    /**
     * Uložení s nabídkou má klíč podle nabídky a zakázky: vstup akce pod jedním klíčem je tak vždy
     * stejný, i když geocoding po obnově tahu nabídne něco jiného nebo obnova určí jinou zakázku.
     *
     * @param  non-empty-list<AddressCandidate>  $candidates
     */
    private static function saveOffered(ToolRun $run, string $jobId, string $address, array $candidates): Result
    {
        $offered = array_map(fn (AddressCandidate $candidate) => $candidate->placeId, $candidates);
        $key = TurnKey::offer($run->idempotencyKey, hash('xxh128', implode("\n", [$jobId, ...$offered])));

        return app(Actions::class)->run($run->actor(), new SetJobSite($jobId, $address, offeredPlaceIds: $offered), $key);
    }
}
