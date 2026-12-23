<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\JobBriefEdits;

use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationHistory;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\OpenItems\Appointments\SubjectJobs;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co řemeslník doplnil k poptávce“ (#1217, smyčka učení #1207): zápis poptávky zakázky ({@see EnquiryBrief}, každá strana zvlášť: před je předchozí znění téže strany, #1580)
 * přepsal řemeslník nebo parťák za něj ({@see Actor::actsForUser()}). Řádek nese znění před a po
 * (`about`, `open`; před chybí, když zápis do té doby neexistoval) a kdo ho změnil (`by`, druh aktéra). Zápis, který
 * přepsala Bára v rozhovoru se zákazníkem, a přepis beze změny sem nepatří. Znění před je vstup předchozího příkazu
 * zakázky ({@see InvocationHistory}), takže nic nového se neukládá. Co řemeslník doplnil, se pozná ze záznamů, kód
 * text nečte (ADR 0041); zda se doplnění opakuje, pozná model. Text zápisu nese označení strany z kódu ({@see EnquiryBrief::sourceOf()}).
 * Složka firmy ho nemá: zakázky patří ohnisku místnosti, člověka a zakázky ({@see SubjectJobs}).
 *
 * Po výmazu člověka jsou texty ve vstupech příkazů `null` (#1570) a řádek bez textu se ve složce nezobrazí.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class JobBriefEdits implements ObservationSource
{
    public const string NAME = 'job_brief_edits';

    public function __construct(private SubjectJobs $jobs) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $edits = InvocationHistory::successions(KeepEnquiryBrief::class, $this->jobs->ids($focus), $since, 'side', BriefSide::Customer->value);
        $rows = [];
        foreach ($edits as $edit) {
            $jobId = $edit['input']['jobId'] ?? null;
            if (! is_string($jobId) || ! isset($edit['input']['about']) || ! $edit['actor']->actsForUser()
                || $this->texts($edit['input']) === ($edit['before'] === null ? null : $this->texts($edit['before']))) {
                continue;
            }
            /** @var Observation $row `at` a `ref` vždy, zbytek jen vyplněná pole */
            $row = [
                'at' => IsoTimeRange::instantIn($edit['at'], $timezone),
                'ref' => (new RecordAddress(JobsRecordKind::NAME, $jobId))->toString(),
                'by' => $edit['actor']->kind->value,
                'source' => EnquiryBrief::sourceOf(BriefSide::tryFrom(is_string($edit['input']['side'] ?? null) ? $edit['input']['side'] : '') ?? BriefSide::Customer),
                ...$this->wording('before', $edit['before']),
                ...$this->wording('after', $edit['input']),
            ];
            $rows[] = $row;
        }

        return $limit <= 0 ? [] : array_slice($rows, -$limit);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{about: mixed, open: mixed}
     */
    private function texts(array $input): array
    {
        return ['about' => $input['about'] ?? null, 'open' => $input['open'] ?? null];
    }

    /**
     * Znění zápisu pod klíčem `$key` s částmi zkrácenými jako zprávy složky; bez zápisu nic.
     *
     * @param  array<string, mixed>|null  $input
     * @return array<string, array<string, string|true|null>>
     */
    private function wording(string $key, ?array $input): array
    {
        if ($input === null || ! isset($input['about'])) {
            return [];
        }
        $open = is_string($input['open'] ?? null) ? $input['open'] : '';

        return [$key => [...Dossier::shortened('about', is_string($input['about']) ? $input['about'] : ''), ...Dossier::shortened('open', $open)]];
    }
}
