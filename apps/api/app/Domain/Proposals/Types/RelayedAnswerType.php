<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/** Druh návrhu, jehož odpověď může Bára předat zákazníkovi, kvůli kterému návrh vznikl (#810). */
interface RelayedAnswerType extends ProposalType
{
    /** Má se uložená odpověď předat zákazníkovi? Kdo smí a kam, řeší navazující tah. */
    public function relaysAnswer(Proposal $proposal): bool;

    /**
     * Na co se Bára řemeslníka zeptala, jak to dostane navazující tah (#1073, review #1081, S2); `null` =
     * znění nemá. Na rozdíl od {@see SpokenAnswerType::spokenQuestion()} z odpovědi nedělá zprávu
     * v rozhovoru řemeslníka. Bere ho i výpis čekajících karet pro odpověď větou, když druh nemá
     * {@see self::plainQuestion()} ({@see ProposalTypes::sentenceQuestionOf()}, #1809).
     */
    public function relayedQuestion(Proposal $proposal): ?string;

    /** Téma rozhodnutí, o kterém řemeslník odpověděl (CONTEXT: Téma rozhodnutí; #1181, #1819); `null` = téma nemá. */
    public function relayedTopic(Proposal $proposal): ?string;

    /**
     * Totéž znění pro člověka a pro kontrolu odpovědi, bez pokynů pro Báru (#1235); `null` = znění nemá. Oznámení
     * řemeslníkovi a podklad kontroly ho berou místo {@see self::relayedQuestion()}.
     */
    public function plainQuestion(Proposal $proposal): ?string;
}
