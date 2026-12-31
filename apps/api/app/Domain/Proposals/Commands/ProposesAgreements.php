<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\CrossingDecision;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Odložený příkaz, jehož schválením vzniknou dohody, jedna nebo víc (#2470, #2538). Řemeslník na kartě může některé odškrtnout
 * a u dohod, které se kříží, řekne, co má platit (zakladatel 29. 12. 2026: „Jednat, nebo se ptát (Recommended)“). Schválení
 * se podle příkazu nevětví, zeptá se modulu; odpověď je `{"decision": "approve", "parts": [0, 2], "crossings": [{"between":
 * ["0", "<verze>"], "decision": "act"}], "basis": "…"}` a příkaz ji čte z {@see ApprovedCommand::$answer}.
 */
interface ProposesAgreements extends ComposesText
{
    /** Pole odpovědi s pořadím vybraných dohod; bez něj všechny. */
    public const string PARTS = 'parts';

    /** Pole odpovědi s rozhodnutími o střetech. */
    public const string CROSSINGS = 'crossings';

    /** Dvojice dohod ve střetu: pořadí dohody na kartě, nebo ID platné verze. */
    public const string BETWEEN = 'between';

    /** Co ve střetu platí: {@see self::ACT}, nebo {@see self::ASK}. */
    public const string DECISION = 'decision';

    /** V místě střetu má Bára jednat sama: platí ta z obou dohod, která povoluje. */
    public const string ACT = 'act';

    /** V místě střetu se má Bára ptát dál: dohody se zapíšou a střet zůstane. */
    public const string ASK = 'ask';

    /** Pole odpovědi s otiskem toho, co řemeslník na kartě viděl ({@see AgreementPreview::basis()}). */
    public const string BASIS = 'basis';

    /**
     * Co by po potvrzení platilo a co karta řekne; ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @param  list<int>|null  $chosen  jako {@see AgreementPreview::of()}
     * @param  list<CrossingDecision>  $decisions
     *
     * @throws Rejection|ModelNotFoundException
     */
    public function preview(array $input, ?array $chosen = null, array $decisions = []): AgreementPreview;
}
