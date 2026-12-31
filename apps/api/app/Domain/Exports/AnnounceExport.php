<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Assistant\MorningBriefing;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\TypeAuthorization;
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
 * ({@see MonthlyPackOffer}, #2538). U balíku, který složila sama od sebe, říkají dohody i to, jestli dá vědět na telefon;
 * kdo si o export řekl, dozví se to vždy a hned. S balíkem, který složila sama, Bára v noci nepřijde.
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

    public function __construct(private NoticeOnce $notices, private Steps $steps, private StepEntries $entries, private ExportKinds $kinds, private MonthlyPackOffer $offer, private TypeAuthorization $authorization, private Activities $activities, private MorningBriefing $mornings) {}

    public function ready(CompanyExport $export): void
    {
        if ($this->waitsForMorning($export)) {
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
            $this->notice($export, rtrim("{$this->kinds->get($export->kind)->readyText($export)} {$text}"), people: $people);
        }
    }

    /** Nesložený balík nemá příjemce: o tom, který Bára skládala sama, rozhodují dohody celé firmy. */
    public function failed(CompanyExport $export): void
    {
        if ($this->waitsForMorning($export)) {
            return;
        }
        $inform = $export->self_started ? CompanyContext::run($export->company_id, fn (): ?Inform => $this->informOfFailure($export)) : Inform::Alert;
        if ($inform === null) {
            return;
        }
        $this->notice($export, $this->kinds->get($export->kind)->failedText($export), $inform);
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

    /** Jak dát vědět, že se balík, který Bára skládala sama, nepodařilo složit; `null`, když řemeslník činnost mezitím vypnul, nebo si o balík řekl znovu. */
    private function informOfFailure(CompanyExport $export): ?Inform
    {
        return $this->activities->enabled(MonthlyPackActivity::NAME) && CompanyExport::newest($export->kind, $export->month)?->id === $export->id
            ? $this->authorization->decide(Actor::system($export->company_id), SharePack::class, [], Effect::Outward)->inform
            : null;
    }

    /**
     * Řekne řemeslníkovi `$text` o exportu; `$about` je o čem, každou věc řekne jednou.
     *
     * @param  list<string>  $people  lidé, o kterých text je
     */
    public function notice(CompanyExport $export, string $text, Inform $inform = Inform::Alert, string $about = 'notice', array $people = []): void
    {
        $this->notices->raise($export->company_id, ExportSubject::NAME, $export->id, self::key($export->id, $about), fn () => $text, quiet: $inform !== Inform::Alert, people: $people);
    }

    /** Klíč zprávy o exportu `$exportId`; `$about` je o čem. */
    public static function key(string $exportId, string $about): string
    {
        return "export:{$exportId}:{$about}";
    }
}
