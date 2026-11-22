<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Co se stane s podnětem, který stráž nepustila: změna jeho sloupců, u sloučení navíc nalezená nebo
 * založená porada. Jádro verdikt jen použije ({@see self::apply()}) a podle jeho druhu se nevětví.
 * Nic se tím neztrácí, podnět dál existuje.
 */
final readonly class CueVerdict
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function __construct(private array $attributes, private ?RecordCue $briefing = null) {}

    public static function drop(CueDropReason $reason): self
    {
        return new self(['status' => CueStatus::Dropped, 'drop_reason' => $reason]);
    }

    /**
     * Porada čte sloučené podněty a následuje `merged_into` přes všechny kroky (večerní porada nad měkkým
     * i tvrdým stropem odkazuje na ranní; nad měkkým je to běžný stav, #1137): `CueSource` (#263).
     * Odkazy se při změně stropu nepřepisují.
     */
    public static function mergeInto(RecordCue $briefing): self
    {
        return new self(['status' => CueStatus::Merged], $briefing);
    }

    /**
     * Zapíše verdikt do podnětu a událost o tom, kdo rozhodl (`$by`: stráž, nebo strop karet u odmítnuté karty, #248).
     *
     * @throws Rejection
     */
    public function settle(AssistantCue $cue, ActionContext $context, string $by): void
    {
        $this->apply($cue, $context);
        $context->record(CueUpdated::class, $cue->id, [
            'target_type' => $cue->subject_type, 'target_id' => $cue->subject_id,
            'status' => $cue->status->value, 'turn_id' => null, 'guard' => $by,
            'drop_reason' => $cue->drop_reason?->value, 'merged_into' => $cue->merged_into,
        ]);
    }

    /**
     * Zapíše verdikt do podnětu. Porada, sloučení a události jdou do téže transakce (ADR 0044).
     *
     * @throws Rejection
     */
    public function apply(AssistantCue $cue, ActionContext $context): void
    {
        $cue->forceFill($this->attributes);

        if ($this->briefing !== null) {
            $cue->merged_into = $this->briefingId($this->briefing, $context);
        }
        $cue->save();
    }

    /** @throws Rejection */
    private function briefingId(RecordCue $briefing, ActionContext $context): string
    {
        return $briefing->handle($context)['cue_id'] ?? AssistantCue::query()
            ->where('kind', $briefing->kind)
            ->where('source_ref', $briefing->sourceRef)
            ->firstOrFail()->id;
    }

    /**
     * Dávka: podnět počká a vezme ho tah spolu s dalšími, které mezitím přišly, takže nad stropem
     * parťák přemýšlí nejvýš jednou za dávku. Podnět se přidá k dávce, která u subjektu už běží;
     * jinak založí novou s `due_at` = teď + `assistant.cues.batch_minutes`. Podnět, který si svou
     * dávku odčekal, projde (`null`): strop ho znovu odkládat nesmí, jinak by nikdy nebyl na řadě.
     *
     * Dávku v `due_at` budí plánovač, i když mezitím nepřišla další událost (#534).
     */
    public static function batch(AssistantCue $cue, CarbonImmutable $now): ?self
    {
        if ($cue->batched_at !== null) {
            return null;
        }
        $running = AssistantCue::ofSubject($cue->subject_type, $cue->subject_id)
            ->where('status', CueStatus::Pending)
            ->whereNotNull('batched_at')
            ->where('due_at', '>', $now->toIso8601ZuluString('microsecond'))
            // Jen dávka stropu: odklad stráže vlastního kroku (hodina) se jako dávka nebere, jinak by zdržel i časovač termínu.
            ->where('due_at', '<=', $now->addMinutes(Config::integer('assistant.cues.batch_minutes'))->toIso8601ZuluString('microsecond'))
            ->min('due_at');
        $dueAt = is_string($running) ? CarbonImmutable::parse($running) : $now->addMinutes(Config::integer('assistant.cues.batch_minutes'));

        return new self(self::deferral($dueAt, $now));
    }

    /**
     * `batched_at` značí „odložený, už se neodkládá“ u dávky i u tohoto odkladu; dávka stropu se k odkladu nepřidává.
     *
     * Odklad na pevný čas: podnět nebudí hned, počká do `$dueAt` a pak ho vezme tah (stráž ho podruhé
     * neodloží, protože `batched_at` je vyplněné). Nic se neztratí, podnět dál existuje. Dávku
     * v `due_at` budí plánovač stejně jako u {@see self::batch()}.
     */
    public static function postpone(CarbonImmutable $dueAt, CarbonImmutable $now): self
    {
        return new self(self::deferral($dueAt, $now));
    }

    /**
     * Sloupce odloženého podnětu.
     *
     * @return array<string, mixed>
     */
    private static function deferral(CarbonImmutable $dueAt, CarbonImmutable $now): array
    {
        return [
            'due_at' => $dueAt,
            'batched_at' => $now,
            'wake_requested_at' => null,
            // Po půlnoci už podnět patří do nového dne firmy, do toho se počítá jeho tah.
            'local_date' => (string) Company::current()->timezone->localDate($dueAt),
        ];
    }
}
