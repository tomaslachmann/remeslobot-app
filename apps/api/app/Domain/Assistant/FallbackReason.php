<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Proč tah skončil zálohou (návrh §1.3): co sám nezvládl, předá řemeslníkovi návrhem
 * `handoff` s odkazy na vstupy a čekající nástroje a kódem důvodu (rozhodnutí zakladatele
 * 2. 11. 2026: řemeslník se dozví, co se mělo stát a kdo co chtěl). Co důvod znamená pro konec
 * tahu, říká jeho modul ({@see TurnFallback}); jádro podle důvodu nevětví.
 */
enum FallbackReason: string
{
    /** Tah došel na pojistku kol jádra (`TurnRounds`, #1274); hodnota zůstává z dob stropu volání režimu. */
    case ToolLimit = 'tool_limit';
    /** Tah vyčerpal strop útraty tahu svého režimu (#1273): model tahu se už nezavolá. */
    case TurnBudget = 'turn_budget';
    /** Režim vrátil k přepsání víc odpovědí, než jádro pustí (`TurnFinish::retry()`, #923). */
    case RetryLimit = 'retry_limit';
    /**
     * Odpověď modelu neskončila řádně (#1712): useknutá limitem délky, odmítnutá, nad kontextovým oknem, nebo prázdná tam,
     * kde ji režim čeká, a nepovedla se ani po výtce ({@see UnfinishedReply}).
     */
    case UnfinishedReply = 'unfinished_reply';
    /** Režim odpověď modelu zákazníkovi předat nemůže (bez `reply_customer`, #104). */
    case NoCustomerReply = 'no_customer_reply';
    /** Myslící tah skončil bez rozhodnutí ani po vynuceném volání (#1094): kód zapíše mlčení `no_decision`. */
    case NoDecision = 'no_decision';
    /** Rozpracovaný tah nejde obnovit: záznam volání modelu chybí nebo ho kodek nepřečte. */
    case UnrecoverableRecord = 'unrecoverable_record';
    /** Job tahu vyčerpal pokusy (selhání modelu, opakovaná výjimka). */
    case RetriesExhausted = 'retries_exhausted';
    /** Model neodpovídal déle, než tah čeká (#83): zákazník nedostane nic, řemeslník předání. */
    case ModelUnavailable = 'model_unavailable';
    /** Tah převzal job víckrát, než je strop (pád workeru znovu a znovu). */
    case ResumeLimit = 'resume_limit';
    /** Vstupy tahu už nejsou (výmaz, smazaná místnost). */
    case InputsGone = 'inputs_gone';
    /** Tah ani nezačal: job vypršel ve frontě dřív, než tah založil; vstupy dostane řemeslník bez volání modelu. */
    case NotStarted = 'not_started';
    /** Zákazník došel na denní strop tahů (K10, #235): první jeho tah nad stropem bez modelu, zákazník dostane šablonu předání. */
    case DailyTurnCap = 'daily_turn_cap';
    /** Další tah zákazníka nad denním stropem téhož dne (#235): bez modelu a bez zprávy zákazníkovi. */
    case OverDailyTurnCap = 'over_daily_turn_cap';
    /**
     * Firma je v úsporném režimu nebo nad tvrdým stropem útraty (#1121, CONTEXT: Úsporný režim): první tah zákazníka
     * dne bez modelu, zákazník dostane potvrzení příjmu a řemeslník předání.
     */
    case ReducedMode = 'reduced_mode';
    /** Další tah zákazníka téhož dne v úsporném režimu (#1121): bez modelu a bez zprávy zákazníkovi, řemeslník předání. */
    case OverReducedMode = 'over_reduced_mode';
    /** Píše kontaktní osoba v místnosti zákazníka (#137): bez modelu, dostane šablonu předání a řemeslník předání s její zprávou. */
    case ContactPerson = 'contact_person';

    /**
     * Důvod zálohy tahu, kterému job vyčerpal pokusy: po výpadku modelu ten, který zákazníkovi nic neposílá (#83).
     * Jediné místo té volby pro všechny úklidy tahu.
     */
    public static function afterFailure(bool $modelUnavailable): self
    {
        return $modelUnavailable ? self::ModelUnavailable : self::RetriesExhausted;
    }
}
