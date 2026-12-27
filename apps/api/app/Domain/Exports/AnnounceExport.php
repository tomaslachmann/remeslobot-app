<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use RuntimeException;

/**
 * Jak export dopadl, řekne řemeslníkovi (#71): oznámení, ze kterého stávající tok oznámení řemeslníkovi udělá push,
 * a u hotového exportu krok v deníku toho, kdo o něj požádal. Klíče jsou z ID exportu, takže opakovaná úloha nic
 * nezdvojí. Balík pro účetní, který vznikl sám, místo oznámení čeká na nabídku ({@see PackOffers}, #2442). Větu dává druh exportu ({@see ExportKinds}), vzniká bez volání modelu.
 */
final readonly class AnnounceExport
{
    public const string READY = 'Data jsou připravená. Stáhnout si je můžeš 24 hodin.';

    /** Připojí se za {@see self::READY}, když se do archivu něco nedostalo. */
    public const string READY_INCOMPLETE = ' Něco se do nich nedostalo, seznam najdeš v souboru missing.txt.';

    public const string FAILED = 'Data ke stažení se nepodařilo připravit. Zkus to prosím znovu.';

    public function __construct(private NoticeOnce $notices, private Steps $steps, private StepEntries $entries, private ExportKinds $kinds, private PackOffers $offers) {}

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
        if ($export->offers_sending) {
            $this->offers->schedule($export);
        } else {
            $this->readyNotice($export);
        }
    }

    /** Oznámení o hotovém exportu, za ním případná otázka `$question`; k jednomu exportu nejvýš jedno. */
    public function readyNotice(CompanyExport $export, ?string $question = null): void
    {
        $text = $this->kinds->get($export->kind)->readyText($export);
        $this->notice($export, $question === null ? $text : "{$text} {$question}");
    }

    public function failed(CompanyExport $export): void
    {
        $this->notice($export, $this->kinds->get($export->kind)->failedText($export));
    }

    private function notice(CompanyExport $export, string $text): void
    {
        $this->notices->raise($export->company_id, ExportSubject::NAME, $export->id, "export:{$export->id}:notice", fn () => $text);
    }
}
