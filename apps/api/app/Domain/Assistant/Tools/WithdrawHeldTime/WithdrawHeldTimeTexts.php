<?php

namespace App\Domain\Assistant\Tools\WithdrawHeldTime;

use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\TurnNotice;

/**
 * Texty nástroje `withdraw_held_time` pro model (#1210): popis a instruktivní výsledky (návrh §1.3). Každý výsledek
 * po pravdě řekne, co se stalo, a co má Bára udělat dál; hádat, který termín zákazník myslel, nemá.
 *
 * TODO(#746): texty pro model bez evalu, eval sada neumí termín čekající na řemeslníka.
 */
final class WithdrawHeldTimeTexts
{
    public const string DESCRIPTION = 'Zavolej, když zákazník jasně odvolal svůj termín, který čeká na potvrzení řemeslníka (třeba ho podržel a teď ho nechce). '
        .'Termín uvolníš, karta termínu se řemeslníkovi stáhne a řemeslník dostane zprávu. '
        .'Když zákazník jen váhá nebo odvolání není jasné, nevolej ho; jiný čas je change_appointment_time. Domluvený termín tím nezrušíš.';

    public const string STARTS_AT = 'Začátek čekajícího termínu, který zákazník odvolal, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00.';

    public const string JOB_ID = 'ID otevřené zakázky zákazníka, u které termín je (z open_jobs v kontextu). Nutné, jen když v tom čase čeká víc termínů zákazníka u různých zakázek; jinak null.';

    /** Co o stažení řemeslník ví ({@see TurnNotice::saying()}). */
    public const string TOLD = TurnNotice::TOLD.', že zákazník žádost stáhl';

    public const string WITHDRAWN = 'Termín je uvolněný, karta termínu se řemeslníkovi stáhne%s. '
        .'Napiš zákazníkovi svými slovy, že mu termín už nedržíš. Řemeslníka se na to neptej a neslibuj, že se ozve.';

    public const string ORIGINAL_STAYS = 'Byl to přesun: původní domluvený termín (original_appointment) platí dál, tímhle se nezrušil.';

    public const string WITHDRAWN_IN_TURN = 'Tenhle termín jsi v tomto tahu už uvolnila (appointment_id %s), takže nic dalšího neuvolňuj a řemeslníka se na to neptej. '
        .'Jestli jsi to zákazníkovi ještě nenapsala, napiš mu svými slovy, že mu termín už nedržíš.';

    public const string AGREED = 'Tenhle čas je domluvený termín zákazníka (appointment_id %s), ne čekající žádost. Nic se neuvolnilo: domluvený termín tímhle nezrušíš. '
        .'Když ho zákazník chce zrušit, zruš ho přes cancel_agreed_time; když ho chce jen přesunout, je to change_appointment_time.';

    public const string OFFERED = 'Tenhle čas zákazníkovi nabídl řemeslník (appointment_id %s) a čeká na odpověď zákazníka; tímhle nástrojem ho neodvoláš a nic se neuvolnilo. '
        .'Když ho zákazník nechce, řekni mu, že to předáš, a dej to řemeslníkovi vědět přes ask_tradesman.';

    public const string NOT_HELD = 'S tímhle začátkem na řemeslníka nečeká žádný termín zákazníka. Nic se neuvolnilo.';

    public const string HELD_TIMES = 'Na řemeslníka teď čekají termíny zákazníka s těmito začátky: %s. Když zákazník odvolal některý z nich, zavolej nástroj znovu s jeho začátkem.';

    public const string AMBIGUOUS = 'V tomhle čase čeká na řemeslníka víc termínů zákazníka u různých zakázek: %s. Nic se neuvolnilo. '
        .'Zavolej nástroj znovu s job_id zakázky, u které zákazník termín odvolal. Když se to z rozhovoru poznat nedá, řekni zákazníkovi, že to předáš, a předej to řemeslníkovi přes ask_tradesman.';

    public const string OTHER_JOB = 'S tímhle job_id v tomhle čase žádný termín zákazníka nečeká, čeká ale u jiné zakázky: %s. Nic se neuvolnilo. '
        .'Když zákazník odvolal ten, zavolej nástroj znovu s jeho job_id (nebo null).';

    public const string UNCLEAR = 'V tomhle čase čeká na řemeslníka víc termínů zákazníka u téže zakázky. Nic se neuvolnilo a sama nevybereš, který to je: '
        .'řekni zákazníkovi, že to předáš, a předej to řemeslníkovi přes ask_tradesman.';

    public const string NOT_OPEN_JOB = CustomerJobs::NOT_OPEN.' Nic se neuvolnilo; pošli job_id z open_jobs v kontextu, nebo null.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se neuvolnilo; oprav ho a zavolej nástroj znovu.';
}
