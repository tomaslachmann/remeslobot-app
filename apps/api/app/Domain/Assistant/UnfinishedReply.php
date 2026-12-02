<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Odpověď modelu, která neskončila řádně (#1712): jádro tahu čte důvod zastavení ({@see StopReason}) a říká, co
 * s ní, stejně pro všechny režimy. Řádný konec je hotová odpověď (`EndTurn`) nebo volání nástrojů (`ToolCall`).
 * Useknutá odpověď (`MaxTokens`, `Unknown`) jde Báře zpět s výtkou ({@see TurnFinish::retry()}) a po stropu
 * vrácených odpovědí ({@see TurnLoop::MAX_RETURNED_ANSWERS}) skončí zálohou {@see FallbackReason::UnfinishedReply};
 * odmítnutí a plné kontextové okno rovnou zálohou, další pokus nad týmž kontextem by nepomohl.
 *
 * Nedopsané volání nástroje port zahodí (neprovede se), takže taková odpověď sem přijde bez něj a výtka Báře řekne,
 * že se neprovedlo: netvrdí pak, že je zapsáno. Když v odpovědi zbyla úplná volání, provedou se a větu dostane model
 * za jejich výsledky ({@see cutNotice()}). Volá ji modul režimu ze svého konce ({@see TurnMode::finish()});
 * režim s nástrojem na odpověď ji nepotřebuje, odpověď bez toho nástroje vynucuje celou ({@see TurnFinish::answer()}).
 *
 * TODO(#746): eval, jak často skutečný model po výtce dopíše odpověď místo zálohy.
 */
final class UnfinishedReply
{
    public const string CUT_REBUKE = 'Tvoje odpověď se useknula, než byla celá. Nic z ní nikdo nedostal, a pokud jsi v ní začala volat nástroj, to volání se neprovedlo. Napiš odpověď znovu a kratší; nástroj, který potřebuješ, zavolej znovu.';

    /** Věta za výsledky nástrojů odpovědi, která se useknula až za úplnými voláními ({@see cutNotice()}). */
    public const string CUT_NOTICE = 'Tvoje předchozí odpověď se useknula, než byla celá: provedla se jen volání, která tu mají výsledek. Volání, které tu výsledek nemá, se neprovedlo; když ho potřebuješ, zavolej ho znovu a netvrď, že se stalo.';

    public const string EMPTY_REBUKE = 'Tvoje odpověď je prázdná: ten, se kterým mluvíš, od tebe nedostal žádnou větu. Napiš mu krátce, co jsi udělala, nebo co potřebuješ vědět.';

    /**
     * Konec tahu pro odpověď, která neskončila řádně; `null` = skončila řádně a posoudí ji režim. Odpověď s voláním,
     * které tah ukončilo ({@see ToolOutcome::$endsTurn}), se nevrací: volání proběhlo a vrátit jde jen odpověď bez volání.
     */
    public static function of(Reply $reply): ?TurnFinish
    {
        if ($reply->toolCalls() !== []) {
            return null;
        }

        return match ($reply->stopReason) {
            StopReason::EndTurn, StopReason::ToolCall => null,
            StopReason::MaxTokens, StopReason::Unknown => TurnFinish::retry(self::CUT_REBUKE, FallbackReason::UnfinishedReply),
            StopReason::Refused, StopReason::ContextExceeded => TurnFinish::fallBack(FallbackReason::UnfinishedReply),
        };
    }

    /**
     * Věta pro model za výsledky nástrojů, když odpověď s voláními skončila jinak než voláním nebo koncem: port nedopsané
     * volání zahodil, provedla se jen úplná, a model by jinak nevěděl, že zbytek jeho plánu neproběhl. `null` = nic.
     */
    public static function cutNotice(Reply $reply): ?string
    {
        $cut = $reply->toolCalls() !== [] && ! in_array($reply->stopReason, [StopReason::ToolCall, StopReason::EndTurn], true);

        return $cut ? self::CUT_NOTICE : null;
    }

    /** Řádná, ale prázdná odpověď tam, kde ji režim čeká: zpět Báře s výtkou, po stropu záloha. */
    public static function silent(): TurnFinish
    {
        return TurnFinish::retry(self::EMPTY_REBUKE, FallbackReason::UnfinishedReply);
    }
}
