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
use App\Domain\Proposals\Informing\About;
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
 * Výpadek, který Bára sama dožene, není nedokončený úkol: věta je jen v aplikaci a telefon nezazvoní (zakladatel 31. 12. 2026:
 * „Upozornění přijde až po vyčerpání automatických pokusů o nápravu.“). Až pokusy dojdou, zazvoní předání ze zálohy.
 *
 * Věta je jedna pro všechny režimy a vzniká nejvýš jednou na tah ({@see TradesmanNotices} pod klíčem tahu), ať se tah
 * odkládá kolikrát chce. Tah, který nikomu nic nedluží ({@see TurnMode::answered()}: myšlení, odpověď už odešla),
 * ji nezakládá, stejně jako nezakládá předání.
 */
final readonly class ModelOutage
{
    /**
     * Věta pro řemeslníka; znění schválil zakladatel 23. 12. 2026 (#83). Mluví jen o odpovědích: zprávy, které posílá kód bez
     * modelu (potvrzení termínu, schválené karty, zprávy ve frontě), odcházejí i během výpadku.
     */
    public const string TEXT = 'Teď mi to nejde, zákazníkům zatím neodpovídám a dodělám to, jakmile to zase půjde.';

    public function __construct(
        private AssistantTurns $turns,
        private TurnModes $modes,
        private TurnSubjects $subjects,
        private TradesmanNotices $notices,
    ) {}

    /**
     * Odloží tah `$turnId`, jen když pořád běží v pokusu `$attempt` (nový ani převzatý tah ne): řekne to řemeslníkovi
     * a zavolá `$retry` (pošle job dalšího kola). Strop převzetí tah neukončí: pokusy, které skončily výpadkem, se do
     * něj nepočítají ({@see TurnJournal::outage()}).
     *
     * Vrátí `false`, když tah čekat nemá: nikomu nic nedluží ({@see TurnMode::answered()}: myšlení Hlídače, tah po
     * odeslané odpovědi). Čekající tah drží subjekt, takže by hodiny blokoval zprávy zákazníka v téže místnosti a
     * řemeslník by se o tom nedozvěděl; volající ho ukončí zálohou a subjekt uvolní. Převzaté podněty se znovu nebudí,
     * stejně jako u každého selhaného tahu; další podnět založí nový tah.
     *
     * @param  Closure(): void  $retry
     */
    public function postpone(string $companyId, string $subjectType, string $subjectId, string $turnId, int $attempt, Closure $retry): bool
    {
        $turn = $this->turns->same($companyId, $subjectType, $subjectId, $turnId, $attempt);

        if ($turn === null) {
            return true;
        }
        if ($this->modes->of($turn->mode)->answered($turn)) {
            return false;
        }
        $this->tell($turn);
        $retry();

        return true;
    }

    private function tell(AssistantTurn $turn): void
    {
        $subject = $this->subjects->proposalSubjectOf($turn);

        $this->notices->raise($turn->companyId, $subject->type, $subject->id, TurnKey::outage($turn->id), About::inApp(), fn (): string => self::TEXT);
    }
}
