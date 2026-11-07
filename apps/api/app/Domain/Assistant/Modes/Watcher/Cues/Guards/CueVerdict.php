<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Co se stane s podnětem, který stráž nepustila: změna jeho sloupců. Jádro ji jen zapíše a podle
 * druhu verdiktu se nevětví. Nic se tím neztrácí, podnět dál existuje.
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

    public static function mergeInto(RecordCue $briefing): self
    {
        return new self(['status' => CueStatus::Merged], $briefing);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public function attributes(ActionContext $context): array
    {
        if ($this->briefing === null) {
            return $this->attributes;
        }

        // Složená akce: porada, sloučení a události se zapíšou v téže transakci.
        $result = $this->briefing->handle($context);
        $id = $result['cue_id'] ?? AssistantCue::query()
            ->where('kind', $this->briefing->kind)
            ->where('source_ref', $this->briefing->sourceRef)
            ->firstOrFail()->id;

        return [...$this->attributes, 'merged_into' => $id];
    }

    /**
     * Dávka: podnět počká a vezme ho tah spolu s dalšími, které mezitím přišly, takže nad stropem
     * parťák přemýšlí nejvýš jednou za dávku. Podnět se přidá k dávce, která u subjektu už běží;
     * jinak založí novou s `due_at` = teď + `assistant.cues.batch_minutes`. Podnět, který si svou
     * dávku odčekal, projde (`null`): strop ho znovu odkládat nesmí, jinak by nikdy nebyl na řadě.
     *
     * TODO(#534): dávku v `due_at` budí plánovač. Do té doby ji nikdo nevzbudí: další událost nad
     * stropem jde taky do dávky a job nepošle, takže ji vezme až tah po události dalšího dne.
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
            ->min('due_at');
        $dueAt = is_string($running) ? CarbonImmutable::parse($running) : $now->addMinutes(Config::integer('assistant.cues.batch_minutes'));

        return new self([
            'due_at' => $dueAt,
            'batched_at' => $now,
            // Po půlnoci už podnět patří do nového dne firmy, do toho se počítá jeho tah.
            'local_date' => (string) Company::current()->timezone->localDate($dueAt),
        ]);
    }
}
