<?php

namespace App\Domain\Assistant\Modes\Watcher\Cards\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Company\Company;

/**
 * Karta, kterou denní strop z myšlení odmítl ({@see DailyCardCap}, #248), jde do nejbližší čekající večerní porady:
 * podnět `revisit` subjektu tahu sloučený do porady stejně jako podnět nad stropem tahů ({@see CueVerdict::mergeInto()}).
 * Porada ho dostane jako vstup s `merged_from`, takže ví, nad kým se zamyslet. Jeden podnět na tah (zdroj
 * `card_cap:{turn_id}`), i když tah narazí víckrát. Ve večerní poradě samotné je nejbližší čekající ta další.
 *
 * Podnět nese jen subjekt, ne znění karty: u porady na plném stropu je subjektem firma, takže věc drží jen oznámení,
 * které má podle {@see DailyCardCap::FULL} poslat model. TODO(#746): eval „porada na plném stropu věc řekne oznámením“.
 */
final readonly class DeferCardToBriefing implements Action, Free
{
    public function __construct(public string $turnId) {}

    /** Zdroj podnětu odmítnuté karty a zároveň klíč idempotence akce. */
    public static function sourceRef(string $turnId): string
    {
        return DailyCardCap::NAME.':'.$turnId;
    }

    /**
     * @return array{cue_id: string|null}
     *
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        $turn = TurnRecord::query()->findOrFail($this->turnId);
        $now = now()->toImmutable();
        $recorded = new RecordCue($turn->subject_type, $turn->subject_id, CueKind::Revisit, self::sourceRef($this->turnId), $now->toIso8601ZuluString('microsecond'), (string) Company::current()->timezone->localDate($now))->handle($context);
        if (! isset($recorded['cue_id'])) {
            return ['cue_id' => null];
        }
        $cue = AssistantCue::query()->findOrFail($recorded['cue_id']);
        CueVerdict::mergeInto(app(Briefings::class)->evening($now))->settle($cue, $context, DailyCardCap::NAME);

        return ['cue_id' => $cue->id];
    }
}
