<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\MorningBriefing;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use RuntimeException;

/**
 * Jak export dopadl, řekne řemeslníkovi (#71): oznámení, ze kterého stávající tok oznámení řemeslníkovi udělá push,
 * a u hotového exportu krok v deníku toho, kdo o něj požádal. Klíče jsou z ID exportu, takže opakovaná úloha nic
 * nezdvojí. Větu dává druh exportu ({@see ExportKinds}), vzniká bez volání modelu.
 *
 * Hotový balík pro účetní místo oznámení přijde jako karta s odesláním, nebo ho Bára podle dohody rovnou pošle
 * ({@see MonthlyPackOffer}, #2538). Export, který se nepodařilo připravit, řekne vždy i na telefon, ať o něm dohody
 * říkají cokoli (zakladatel 31. 12. 2026, #2539). Kdo si o export řekl, dozví se to hned; s balíkem, který složila
 * sama, Bára v noci nepřijde.
 */
final readonly class AnnounceExport
{
    public const string READY = 'Data jsou připravená. Stáhnout si je můžeš 24 hodin.';

    /** Připojí se za {@see self::READY}, když se do archivu něco nedostalo. */
    public const string READY_INCOMPLETE = ' Něco se do nich nedostalo, seznam najdeš v souboru missing.txt.';

    public const string FAILED = 'Data ke stažení se nepodařilo připravit. Zkus to prosím znovu.';

    /**
     * Za jak dlouho po složení je balík nejpozději odeslaný a ohlášený na telefon: minuta na vrácení e-mailu, dispečer
     * jednou za minutu, slučování oznámení a rezerva.
     */
    private const int ANNOUNCED_WITHIN_MINUTES = 5;

    public function __construct(private NoticeOnce $notices, private Steps $steps, private StepEntries $entries, private ExportKinds $kinds, private MonthlyPackOffer $offer, private Activities $activities, private MorningBriefing $mornings) {}

    public function ready(CompanyExport $export): void
    {
        if ($this->waitsForMorning($export)) {
            return;
        }
        if ($export->expired()) {
            // Balík čekal na ráno a mezitím ho zahodil výmaz člověka: řemeslník o něm ještě neví a připravený už není.
            $this->failed($export);

            return;
        }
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
        // Export za měsíc je balík pro účetní; všechna data firmy se nikomu neposílají.
        $question = $export->month === null ? ['', []] : CompanyContext::run($export->company_id, fn (): ?array => $this->offer->offer($export));
        if ($question !== null) {
            [$text, $people] = $question;
            $this->notice($export, rtrim("{$this->kinds->get($export->kind)->readyText($export)} {$text}"), self::always($export), people: $people);
        }
    }

    /** Volá se, až když se export sám už nedokončí: pokusy došly ({@see BuildExport::failed()}), nebo ho zahodil výmaz člověka. */
    public function failed(CompanyExport $export): void
    {
        if ($this->waitsForMorning($export) || ! CompanyContext::run($export->company_id, fn (): bool => $this->awaited($export))) {
            return;
        }
        $this->notice($export, $this->kinds->get($export->kind)->failedText($export), self::always($export));
    }

    /**
     * V noci ({@see MorningBriefing::opensAt()}) balík, který Bára složila sama, počká: úloha se zařadí znovu na ráno a
     * dohody se přečtou až pak. Musí se to stihnout celé, ať „odešel“ nezabzučí po 22:00 ({@see self::ANNOUNCED_WITHIN_MINUTES}). Trvá v databázové frontě, takže přežije restart workeru.
     */
    private function waitsForMorning(CompanyExport $export): bool
    {
        $opensAt = $export->self_started ? CompanyContext::run($export->company_id, fn (): CarbonImmutable => $this->mornings->opensAt(CarbonImmutable::now()->addMinutes(self::ANNOUNCED_WITHIN_MINUTES))) : null;
        if ($opensAt === null || $opensAt <= CarbonImmutable::now()) {
            return false;
        }
        Bus::dispatch(new BuildExport($export->company_id, $export->id)->delay($opensAt));

        return true;
    }

    /** Stojí o export ještě někdo? Ne, když ho nahradil novější, ani o balík, který Bára skládala sama a řemeslník činnost mezitím vypnul. */
    private function awaited(CompanyExport $export): bool
    {
        return CompanyExport::newest($export->kind, $export->month)?->id === $export->id
            && (! $export->self_started || $this->activities->enabled(MonthlyPackActivity::NAME));
    }

    /**
     * Řekne řemeslníkovi `$text` o exportu; `$about` říká dohodám, o čem je, a `$key` je věc, kterou řekne jen jednou.
     *
     * @param  list<string>  $people  lidé, o kterých text je
     */
    public function notice(CompanyExport $export, string $text, About $about, string $key = 'notice', array $people = []): void
    {
        $this->notices->raise($export->company_id, ExportSubject::NAME, $export->id, self::key($export->id, $key), $about, fn () => $text, people: $people);
    }

    /** Proč zní nahlas: řemeslník si o export řekl, nebo Bára balík skládala sama a dál to bez něj nepůjde. */
    private static function always(CompanyExport $export): About
    {
        return About::always($export->self_started ? AlwaysAlert::UnfinishedTask : AlwaysAlert::AskedFor);
    }

    /** Klíč zprávy o exportu `$exportId`; `$what` je o čem. */
    public static function key(string $exportId, string $what): string
    {
        return "export:{$exportId}:{$what}";
    }
}
