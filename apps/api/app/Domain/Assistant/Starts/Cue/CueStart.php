<?php

namespace App\Domain\Assistant\Starts\Cue;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Myslící tah z podnětů (CONTEXT: Podnět, Myslící tah; ADR 0044, #1093): vstupem jsou čekající
 * podněty subjektu, na které přišla řada ({@see AssistantCue::awaitingTurn()}), ne zprávy.
 *
 * Pořadí: nejdřív se založí tah (`trigger = event`, bez `last_input_id`), pak se pod zámkem
 * subjektu zaberou podněty s klíčem `cues:take:{turn_id}` ({@see TakeCues}). Pád mezi kroky podnět
 * neztratí: převzatý tah je zabere stejným klíčem, a když už je zabral, dostane tytéž. Podnět, který
 * stráže nepustí, tah nevezme; když nevezme žádný, tah skončí bez modelu.
 */
final readonly class CueStart implements TurnStart
{
    /** Podnět tahu z podnětů (`assistant_turns.trigger`). */
    public const string TRIGGER = 'event';

    public function __construct(
        private TurnJournal $journal,
        private TurnContext $context,
        private Actions $actions,
    ) {}

    public function name(): string
    {
        return self::TRIGGER;
    }

    /** Hranici vstupů z obnovy jobu podněty nemají ({@see self::range()}), proto `$untilInputId` nečte. */
    public function open(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): ?AssistantTurn
    {
        if (! $this->waiting($companyId, $subject, $subjectId, $mode)) {
            return null;
        }

        return $this->journal->start(
            $companyId, $mode->mode(), $subject->name(), $subjectId, null, null, $this->context->agentVersion($mode->mode()), self::TRIGGER,
        ) ?? throw new RuntimeException("Na subjektu {$subject->name()} {$subjectId} mezitím začal jiný tah.");
    }

    public function take(AssistantTurn $turn): bool
    {
        $result = $this->actions->run(Actor::system($turn->companyId), new TakeCues($turn->subjectType, $turn->subjectId, $turn->id), "cues:take:{$turn->id}");

        if (! $result->ok()) {
            throw new RuntimeException("Tah {$turn->id} nezabral podněty: {$result->reason}");
        }

        return ($result->data['cue_ids'] ?? []) !== [];
    }

    public function took(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn () => AssistantCue::query()->where('turn_id', $turn->id)->exists());
    }

    public function waiting(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): bool
    {
        return CompanyContext::run($companyId, fn () => AssistantCue::awaitingTurn($subject->name(), $subjectId, now())->exists());
    }

    /**
     * Podněty nejsou zprávy: obnova jobu nemá co předat řemeslníkovi. Nepřevzatý podnět znovu
     * probudí plánovač ({@see AssistantCue::awaitingWake()}); když ho nezabral selhaný tah, až po
     * okně řetězu ({@see RecoverAssistantTurn::chainSeconds()}).
     */
    public function range(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): array
    {
        return ['after_input_id' => null, 'last_input_id' => null];
    }
}
