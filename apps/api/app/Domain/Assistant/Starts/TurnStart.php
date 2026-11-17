<?php

namespace App\Domain\Assistant\Starts;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Registry\Named;

/**
 * Jak začíná nový tah a odkud bere vstupy, než začne (#1093): modul v podsložce `Starts/<Start>`
 * registrovaný pod {@see AssistantServiceProvider::STARTS}, jméno je podnět tahu
 * (`assistant_turns.trigger`). Který start režim používá, říká {@see TurnMode::startsFrom()};
 * {@see AssistantTurns} se podle režimu ani podnětu nevětví. Volá se pod zámkem subjektu.
 *
 * Co tah čte za běhu, řeší zdroj tahu (`Sources/<Zdroj>`) podle téhož podnětu; tenhle modul jen
 * rozhodne, jestli a s čím tah začne, a jestli na další tah něco čeká.
 */
interface TurnStart extends Named
{
    /**
     * Založí běžící tah režimu `$mode` nad subjektem, nebo vrátí `null`, když tah nemá co vzít.
     * `$untilInputId` je hranice vstupů z obnovy jobu ({@see AssistantTurns::recover()}), `null` = bez hranice.
     */
    public function open(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): ?AssistantTurn;

    /**
     * Zabere vstupy, které založený tah ještě nemá, idempotentně podle tahu: i převzatý tah po pádu
     * workeru mezi založením a zabráním. `false` = tah nemá nad čím pracovat a skončí bez modelu.
     */
    public function take(AssistantTurn $turn): bool;

    /**
     * Zabral tah svoje vstupy? `false` = vstupy, které po něm čekají, jsou tytéž, které nezabral
     * (záloha před zabráním): řetěz jobů pak nezačíná od nuly ({@see RecoverAssistantTurn::next()}).
     */
    public function took(AssistantTurn $turn): bool;

    /** Čekají na subjektu vstupy, na které má začít další tah režimu `$mode`? */
    public function waiting(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): bool;

    /**
     * Rozsah vstupů, které čekají na tah (`after_input_id` výlučně, `last_input_id`), do logu a jako
     * hranice obnovy jobu. `last_input_id` = `null`: obnova nemá co předat.
     *
     * @return array{after_input_id: ?string, last_input_id: ?string}
     */
    public function range(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): array;
}
