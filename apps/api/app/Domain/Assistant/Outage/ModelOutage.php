<?php

namespace App\Domain\Assistant\Outage;

use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Proposals\TurnKey;
use Closure;

/**
 * Výpadek modelu v tahu (#83, příběh 147): model teď neodpovídá ({@see ModelFailed::$unavailable}) a job tahu
 * vyčerpal pokusy. Tah se neukončí zálohou, jen počká: zákazníkovi nic neodejde (ani šablona předání), řemeslník
 * dostane jednu větu oznámením nad subjektem tahu a po obnově modelu tah doběhne od posledního zapsaného kroku.
 *
 * Kolikrát se čeká, hlídá řetěz kol úklidu ({@see RecoverAssistantTurn::ROUNDS}); když výpadek trvá déle, tah skončí
 * zálohou {@see FallbackReason::ModelUnavailable}, pořád bez zprávy zákazníkovi.
 *
 * Věta je jedna pro všechny režimy a vzniká nejvýš jednou na tah ({@see TradesmanNotices} pod klíčem tahu), ať se tah
 * odkládá kolikrát chce. Tah, který nikomu nic nedluží ({@see TurnMode::answered()}: myšlení, odpověď už odešla),
 * ji nezakládá, stejně jako nezakládá předání.
 */
final readonly class ModelOutage
{
    /** Věta pro řemeslníka. Znění schvaluje zakladatel (#83). */
    public const string TEXT = 'Teď nemůžu přemýšlet, zákazníkům zatím nic neposílám a dodělám to, jakmile to zase půjde.';

    public function __construct(
        private AssistantTurns $turns,
        private TurnJournal $journal,
        private TurnModes $modes,
        private TurnSubjects $subjects,
        private TradesmanNotices $notices,
    ) {}

    /**
     * Odloží tah `$turnId`, jen když pořád běží v pokusu `$attempt` (nový ani převzatý tah ne): řekne to řemeslníkovi,
     * zavolá `$retry` (pošle job dalšího kola) a nakonec začne počítat převzetí znovu, ať čekající tah neukončí strop
     * převzetí ({@see AssistantTurns::MAX_ATTEMPTS}), který hlídá pády workeru. V tomhle pořadí se po pádu uprostřed
     * dá zopakovat: dokud se převzetí nevynulují, je to pořád tentýž pokus.
     *
     * @param  Closure(): void  $retry
     */
    public function postpone(string $companyId, string $subjectType, string $subjectId, string $turnId, int $attempt, Closure $retry): void
    {
        $turn = $this->turns->same($companyId, $subjectType, $subjectId, $turnId, $attempt);

        if ($turn === null) {
            return;
        }
        if (! $this->modes->of($turn->mode)->answered($turn)) {
            $this->tell($turn);
        }
        $retry();
        $this->journal->rest($turn);
    }

    private function tell(AssistantTurn $turn): void
    {
        $subject = $this->subjects->proposalSubjectOf($turn);

        $this->notices->raise($turn->companyId, $subject->type, $subject->id, TurnKey::outage($turn->id), fn (): string => self::TEXT);
    }
}
