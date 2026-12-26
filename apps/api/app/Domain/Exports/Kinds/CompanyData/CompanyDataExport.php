<?php

namespace App\Domain\Exports\Kinds\CompanyData;

use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKind;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Parts\ExportParts;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use LogicException;

/** Všechna data firmy, „Odnes si všechno“ (#71): všechny části z registru {@see ExportParts}, bez období. */
final readonly class CompanyDataExport implements ExportKind
{
    public const string NAME = ExportKinds::DEFAULT;

    public function name(): string
    {
        return self::NAME;
    }

    public function admit(?LocalDate $month): ?LocalDate
    {
        return $month === null ? null : throw new LogicException('Export všech dat je bez období.');
    }

    public function parts(CompanyExport $export): array
    {
        return app(ExportParts::class)->all();
    }

    public function missingFile(): string
    {
        return ExportArchive::MISSING_FILE;
    }

    public function validUntil(CarbonImmutable $ready): CarbonImmutable
    {
        return $ready->addHours(CompanyExport::VALID_HOURS);
    }

    /** Kopie všech dat je k okamžiku, kdy vznikla, a nikam se neposílá. */
    public function changed(CompanyExport $export): bool
    {
        return false;
    }

    public function unsentBefore(CompanyExport $export): array
    {
        return [];
    }

    public function readyText(CompanyExport $export): string
    {
        return AnnounceExport::READY.($export->missing > 0 ? AnnounceExport::READY_INCOMPLETE : '');
    }

    public function failedText(CompanyExport $export): string
    {
        return AnnounceExport::FAILED;
    }
}
