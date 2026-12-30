<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\MonthlyPack\MonthlyPackNotice;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Jak export dopadl, řekne řemeslníkovi (#71): oznámení, ze kterého stávající tok oznámení řemeslníkovi udělá push,
 * a u hotového exportu krok v deníku toho, kdo o něj požádal. Klíče jsou z ID exportu, takže opakovaná úloha nic
 * nezdvojí. Větu dává druh exportu ({@see ExportKinds}), vzniká bez volání modelu.
 *
 * Balík pro účetní, který Bára složila sama od sebe (#2538), místo oznámení nabídne nebo pošle ({@see MonthlyPackOffer}) a
 * jestli o něm, i neúspěšném, dá vědět na telefon, říkají dohody. Kdo si o export řekl, dozví se to vždy.
 */
final readonly class AnnounceExport
{
    public const string READY = 'Data jsou připravená. Stáhnout si je můžeš 24 hodin.';

    /** Připojí se za {@see self::READY}, když se do archivu něco nedostalo. */
    public const string READY_INCOMPLETE = ' Něco se do nich nedostalo, seznam najdeš v souboru missing.txt.';

    public const string FAILED = 'Data ke stažení se nepodařilo připravit. Zkus to prosím znovu.';

    public function __construct(private NoticeOnce $notices, private Steps $steps, private StepEntries $entries, private ExportKinds $kinds, private MonthlyPackOffer $offer, private MonthlyPackNotice $monthly) {}

    public function ready(CompanyExport $export): void
    {
        $step = $this->steps->record(
            Actor::system($export->company_id),
            new RecordStep(StepKind::Did, result: ['change' => StepChange::DataExported->value, 'export_id' => $export->id]),
            "export:{$export->id}:step",
        );
        $stepId = $step->data['step_id'] ?? null;
        if (! is_string($stepId)) {
            throw new RuntimeException("Krok exportu nejde zapsat: {$step->reason}");
        }
        $this->entries->place($export->company_id, $export->requested_by, $stepId);
        if (! $export->self_started) {
            $this->notice($export, $this->kinds->get($export->kind)->readyText($export));

            return;
        }
        $inform = $this->inform($export);
        $question = CompanyContext::run($export->company_id, fn (): ?string => $this->offer->offer($export, $inform));
        if ($question !== null) {
            $this->notice($export, "{$this->kinds->get($export->kind)->readyText($export)} {$question}", $inform);
        }
    }

    public function failed(CompanyExport $export): void
    {
        $this->notice($export, $this->kinds->get($export->kind)->failedText($export), $export->self_started ? $this->inform($export) : Inform::Alert);
    }

    private function inform(CompanyExport $export): Inform
    {
        return CompanyContext::run($export->company_id, fn (): Inform => $this->monthly->inform($export->company_id));
    }

    /** Řekne řemeslníkovi `$text` o exportu; `$about` je o čem, každou věc řekne jednou. */
    public function notice(CompanyExport $export, string $text, Inform $inform = Inform::Alert, string $about = 'notice'): void
    {
        $this->notices->raise($export->company_id, ExportSubject::NAME, $export->id, "export:{$export->id}:{$about}", fn () => $text, quiet: $inform !== Inform::Alert);
    }
}
