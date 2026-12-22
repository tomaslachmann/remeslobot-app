<?php

namespace App\Domain\Exports\Parts\Agreements;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\Agreements\AgreementsRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Time\DatabaseTime;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Dohody firmy s Bárou (#1621), `agreements.json`: každá verze, i ukončená a nahrazená; platí ta bez `valid_until`.
 * Druh záznamu `agreements` dává jen platné, proto tu není zdrojem; adresa a popisek rozsahu jsou tytéž.
 *
 * Dohody vymazaného člověka a jeho zakázek smazal krok výmazu i s verzemi (#296, `ErasedWithPerson`).
 */
final readonly class AgreementsPart implements ExportPart
{
    public function __construct(private ScopeTypes $scopes) {}

    public function name(): string
    {
        return 'agreements';
    }

    public function title(): string
    {
        return 'Dohody';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('agreements.json', (new RecordsFile($system))->add(
            fn () => RuleVersion::query()->select('rule_versions.*')->selectRaw('lower(valid_during) as valid_from, upper(valid_during) as valid_until'),
            fn (Collection $versions, Timezone $timezone) => array_values($versions->map(fn (RuleVersion $version) => $this->record($version, $timezone))->all()),
        )->json());
    }

    /** @return array<string, mixed> */
    private function record(RuleVersion $version, Timezone $timezone): array
    {
        $scope = $this->scopes->get($version->scope_type);
        $scopeKind = $scope->recordKind();

        return [
            'address' => RecordsFile::address(AgreementsRecordKind::NAME, $version->id),
            'kind' => $version->kind,
            'sentence' => $version->canonical_sentence,
            // Objekt, ne pole: prázdné parametry zůstanou `{}`.
            'params' => json_decode($version->params, flags: JSON_THROW_ON_ERROR),
            'scope_type' => $version->scope_type,
            'scope' => $scopeKind === null ? $version->scope_id : RecordsFile::address($scopeKind, $version->scope_id),
            'applies_to' => $scope->label($version->scope_id),
            'origin' => $version->origin->value,
            'valid_from' => RecordsFile::instant(DatabaseTime::parse($version->getAttribute('valid_from')), $timezone),
            'valid_until' => RecordsFile::instant(DatabaseTime::parse($version->getAttribute('valid_until')), $timezone),
            'replaces' => RecordsFile::address(AgreementsRecordKind::NAME, $version->supersedes_id),
        ];
    }
}
