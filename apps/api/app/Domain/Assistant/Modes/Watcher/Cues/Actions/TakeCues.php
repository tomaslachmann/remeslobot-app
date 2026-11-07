<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;

/**
 * Začátek myslícího tahu (ADR 0044): tah vezme všechny čekající podněty subjektu, na které přišla
 * řada. Nic se nesčítá ani neslučuje do jednoho: každý podnět je dál zvlášť, jen má `thought`
 * a týž `turn_id`. Podnět, který přijde potom, zůstane `pending` a vezme ho další tah.
 *
 * Stráže ({@see CueGuards}) platí i tady, ne jen před odesláním jobu: mezi odesláním a začátkem tahu
 * mohl parťák přemýšlet o tomtéž člověku jiným tahem. Podnět, který neprojde, se nezabere. Prázdné
 * `cue_ids` znamená, že tah nemá nad čím přemýšlet a nemá začít.
 *
 * Volá se pod zámkem subjektu, s klíčem podle tahu (`cues:take:{turn_id}`), ať obnova tahu po pádu
 * workeru vrátí tytéž podněty a nevezme novější.
 *
 * TODO(#224): zavolat na začátku tahu `watcher`; po tahu další job, když je
 * {@see AssistantCue::awaitingTurn()} neprázdné. Tah `watcher` zatím nezačíná, takže teď by job
 * čekající podněty nikdy nevzal a posílal by se dokola.
 */
final readonly class TakeCues implements Action, Free
{
    public function __construct(
        public string $subjectType,
        public string $subjectId,
        public string $turnId,
    ) {}

    public function handle(ActionContext $context): array
    {
        CueGuards::lockCompany($context);
        $now = now()->toImmutable();
        $guards = app(CueGuards::class);
        $taken = [];

        $waiting = AssistantCue::awaitingTurn($this->subjectType, $this->subjectId, $now)
            ->orderBy('due_at')->orderBy('id')->lockForUpdate()->get();

        // Od nejnovějšího: když se všechno nevejde pod strop, počká to nejnovější, ne to nejstarší.
        foreach ($waiting->reverse() as $cue) {
            if ($guards->admit($cue, $now, $context)) {
                $taken[] = $cue;
            }
        }
        $taken = array_reverse($taken);

        foreach ($taken as $cue) {
            $cue->forceFill(['status' => CueStatus::Thought, 'turn_id' => $this->turnId])->save();
            $context->record(CueUpdated::class, $cue->id, [
                'target_type' => $cue->subject_type, 'target_id' => $cue->subject_id,
                'status' => CueStatus::Thought->value, 'turn_id' => $this->turnId, 'guard' => null, 'drop_reason' => null, 'merged_into' => null,
            ]);
        }

        return ['cue_ids' => array_map(fn (AssistantCue $cue) => $cue->id, $taken)];
    }
}
