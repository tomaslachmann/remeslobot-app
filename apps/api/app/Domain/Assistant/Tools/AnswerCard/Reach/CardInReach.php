<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Reach;

use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;

/**
 * Mohla jeho věta odpovídat na tuhle kartu? Hranice odpovědi větou ({@see AnswerCardTool}, ADR 0049 zásada 6: kterou kartu
 * myslí, posuzuje Bára; kód hlídá hranice a češtině nerozumí). Obě hranice jsou fakta rozhovoru, ne čtení jeho slov:
 *
 * 1. Viděl ji ({@see self::seen()}): karta vznikla dřív, než to napsal.
 * 2. Je na řadě ({@see self::onTable()}): karta je to poslední, co před ním v rozhovoru stálo. Buď vznikla až po poslední
 *    odpovědi Báry, takže po ní Bára nic jiného neřekla, nebo se jí týkal tah, který tu poslední odpověď napsal: založil
 *    ji (`proposals.turn_id`, i poznámka Hlídače ke kartě z jeho tahu), nebo s ní jednal (krok tahu s kartou, i odmítnutý
 *    pokus o odpověď: Bára se po něm na kartu zeptá a jeho další věta už projde).
 *
 * Bez druhé hranice „Ano.“ na otázku, kterou Bára položila jen v odpovědi, zapsal model na čekající kartu o jiném
 * zákazníkovi, kterou mezitím založil Hlídač (živá zkouška #2311, kolo 2; ADR 0049: „uvidime a potom domyslime“).
 * Karta, která na řadě není, se větou vyřídí o jeden tah později; ťuknutím jde vyřídit vždy.
 */
final readonly class CardInReach
{
    /** Karta není na řadě ({@see self::onTable()}). TODO(#746): nový text pro model bez evalu. */
    public const string NOT_ASKED = 'Nic se nezapsalo: na tuhle věc ses ho naposledy neptala a od chvíle, kdy na něj čeká, jsi mu psala o něčem jiném, takže jeho slova k ní nejde přiřadit. Když odpovídá na to, co jsi mu psala naposledy, zařiď to. Když myslí tuhle věc, řekni mu, o co v ní jde, a zeptej se ho na ni; jeho odpověď pak zapíšeš.';

    /** Proč jeho slova z `$saidAt` ({@see HisWordsInTurn::heard()}) na kartu `$card` zapsat nejde, nebo `null`. */
    public function refusal(ToolRun $run, Proposal $card, CarbonImmutable $saidAt): ?string
    {
        return match (true) {
            ! self::seen($card, $saidAt) => AnswerCardTool::NOT_SEEN,
            ! $this->onTable($run, $card, $saidAt) => self::NOT_ASKED,
            default => null,
        };
    }

    /**
     * Mohl kartu vidět, když to psal? Jedna definice (review #1812 B1, #1854 S1): karta vznikla dřív než poslední jeho
     * zpráva tahu, ve které ta slova jsou, a to aspoň o celou sekundu. Pokryje kartu z tohoto tahu i kartu, kterou mezitím
     * založil kdokoli jiný (žádost o termín bez tahu, diktát, souběžný tah). Oba časy jsou z hodin aplikace (`now()` při
     * zápisu); `created_at` karty má jen celé sekundy, proto se zpráva bere od začátku své sekundy: karta ze stejné sekundy
     * jako jeho zpráva neprojde, a to je bezpečný směr (na kartu, která se objevila před méně než sekundou, odpovídat nemohl).
     */
    private static function seen(Proposal $card, CarbonImmutable $saidAt): bool
    {
        return $card->created_at !== null && $card->created_at->lessThan($saidAt->startOfSecond());
    }

    /**
     * Je karta to poslední, co před ním stálo? Poslední odpověď Báry v jeho rozhovoru před `$saidAt` (i poznámka
     * Hlídače) buď není, nebo je starší než karta (karta ze stejné sekundy se bere jako novější, `created_at` karty má jen
     * celé sekundy), nebo ji napsal tah, který kartu založil či s ní jednal.
     */
    private function onTable(ToolRun $run, Proposal $card, CarbonImmutable $saidAt): bool
    {
        $turn = $run->turn;

        return CompanyContext::run($turn->companyId, fn (): bool => UserContext::run(ConversationOwner::of($turn), function () use ($card, $saidAt): bool {
            $reply = ConversationEntry::query()->where('user_id', UserContext::active())->where('kind', TextAssistantKind::NAME)
                ->where('created_at', '<', $saidAt)->orderByDesc('seq')->first();
            if ($reply === null || $card->created_at === null || $card->created_at->greaterThanOrEqualTo($reply->created_at->startOfSecond())) {
                return true;
            }

            return $reply->turn_id !== null && (strtolower($reply->turn_id) === strtolower($card->turn_id ?? '')
                || TurnStepRecord::query()->where('turn_id', $reply->turn_id)->where('proposal_id', $card->id)->exists());
        }));
    }
}
