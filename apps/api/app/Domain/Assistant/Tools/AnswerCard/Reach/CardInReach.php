<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Reach;

use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Mohla jeho věta odpovídat na tuhle kartu? Hranice odpovědi větou ({@see AnswerCardTool}, ADR 0049 zásada 6 a dodatek:
 * kterou kartu myslí, posuzuje Bára; kód hlídá hranice a češtině nerozumí). Obě hranice jsou fakta rozhovoru:
 *
 * 1. Viděl ji ({@see self::seen()}): karta vznikla dřív, než to napsal.
 * 2. Je na řadě ({@see self::offTable()}), jedna definice (zakladatel 24. 12. 2026: „‚Ano.‘ platí bez ptaní jen když je
 *    jasné, na co odpovídáte“). Před ním stojí dvě skupiny čekajících karet: ty, které mu **předložil poslední tah Báry**
 *    (tah, který napsal její poslední odpověď v jeho rozhovoru, {@see PresentedCards}), a ty, které **přišly až po té
 *    odpovědi**. Karta je na řadě, když patří do jedné z nich a druhá je prázdná; karta, která přišla po odpovědi, navíc
 *    jen když se ho Bára v té odpovědi nástrojem na nic neptala ({@see QuestionCards}). Starší karta na
 *    řadě není ({@see self::notAsked()}); když něco čeká v obou skupinách, není jasné, na co odpovídá
 *    ({@see self::NOT_ALONE}); po otázce nástrojem taky ne ({@see self::AFTER_QUESTION}).
 *
 * Otázka položená jen textem stav nemá: na tu kód nevidí (ADR 0041) a kartu neblokuje ani neotevírá.
 * Kartu, která na řadě není, vyřídí věta o jednu otázku později; ťuknutím jde vyřídit vždy.
 */
final readonly class CardInReach
{
    /** Karta, kterou poslední odpověď Báry nepředložila (starší, nebo z téhož tahu, na kterou se jeho otázka neptala): fakt. TODO(#746): texty pro model bez evalu. */
    public const string NOT_ASKED = 'Nic se nezapsalo: tvoje poslední odpověď mu tuhle věc nepředložila, takže jeho slova k ní nejde s jistotou přiřadit.';

    /** Fakt k {@see self::NOT_ASKED}, když poslední tah Báry nepředložil žádnou čekající kartu (živé přehrání #2336: po odmítnutí Bára nikdy nezařídila, na co se ptala). */
    public const string NOTHING_PRESENTED = 'Tvoje poslední odpověď mu nepředložila žádnou čekající věc. Jestli ses ho v ní na něco ptala a jeho slova na to odpovídají, zařiď napřed to.';

    /** Další krok k {@see self::NOT_ASKED}. */
    public const string ASK_ABOUT_IT = 'Když myslí tuhle věc, zeptej se ho na ni přes '.AskForDecisionTool::NAME.' s jejím id v proposal_ids a řekni mu jen, o co v ní jde; jeho odpověď pak zapíšeš napoprvé.';

    /** Čeká něco z toho, co mu Bára předložila, i něco, co přišlo po její odpovědi. */
    public const string NOT_ALONE = 'Nic se nezapsalo: čeká na něj věc, kterou jsi mu naposledy předložila, a po tvé odpovědi mu přibylo něco dalšího, takže není jasné, ke které věci jeho slova patří. Zeptej se ho přes '.AskForDecisionTool::NAME.', kterou myslí, s id všech, mezi kterými vybírá, v proposal_ids a řekni mu jen, o co v nich jde; jeho odpověď pak zapíšeš napoprvé.';

    /** Karta přišla po odpovědi, ve které se ho Bára nástrojem na něco ptala (zakladatel 24. 12. 2026: „Ano, napřed se zeptat“). */
    public const string AFTER_QUESTION = 'Nic se nezapsalo: tahle věc mu přišla až po tvé poslední odpovědi a v té ses ho ptala na něco jiného, takže není jasné, jestli jeho slova patří k tvé otázce, nebo k téhle věci. Jestli odpovídá na tvou otázku, zařiď to. Jinak se ho zeptej přes '.AskForDecisionTool::NAME.', co z toho myslí, s id téhle věci v proposal_ids a řekni mu jen, o co v ní jde; jeho odpověď pak zapíšeš napoprvé.';

    public function __construct(private AnsweredQuestion $asked, private PresentedCards $presented, private ProposalSubjects $subjects, private ProposalTypes $types) {}

    /** Odmítnutí nepředložené karty: fakt, co poslední odpověď předložila (`$nothingPresented`: žádnou čekající kartu), a další krok. */
    public static function notAsked(bool $nothingPresented): string
    {
        return implode(' ', [self::NOT_ASKED, ...($nothingPresented ? [self::NOTHING_PRESENTED] : []), self::ASK_ABOUT_IT]);
    }

    /** Proč jeho slova z `$saidAt` ({@see HisWordsInTurn::heard()}) na kartu `$card` zapsat nejde, nebo `null`. */
    public function refusal(ToolRun $run, Proposal $card, CarbonImmutable $saidAt): ?string
    {
        if (! self::seen($card, $saidAt)) {
            return AnswerCardTool::NOT_SEEN;
        }
        $turn = $run->turn;

        return CompanyContext::run($turn->companyId, fn (): ?string => UserContext::run(ConversationOwner::of($turn), fn (): ?string => $this->offTable($card, $saidAt, $run->actor()->id)));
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
     * Proč karta není na řadě, nebo `null`. Dokud Bára v jeho rozhovoru nic neřekla, je na řadě každá karta, kterou viděl.
     * Jinak rozhodují dvě skupiny z popisu třídy; vedle karty se počítají jen karty, které na něj čekají, vidí je
     * a jde na ně odpovědět větou ({@see self::waitingBeside()}).
     */
    private function offTable(Proposal $card, CarbonImmutable $saidAt, ?string $userId): ?string
    {
        $reply = $this->asked->lastReplyBefore($saidAt);
        if ($reply === null) {
            return null;
        }
        $presented = $this->presented->by($reply);
        $beside = $this->waitingBeside($card, $saidAt, $userId, $presented, $reply);
        $isPresented = fn (Proposal $other): bool => in_array(strtolower($other->id), $presented, true);
        $cameAfter = fn (Proposal $other): bool => self::cameAfter($other, $reply);
        $presentedWaits = array_filter($beside, $isPresented) !== [];

        return match (true) {
            $isPresented($card) => array_filter($beside, fn (Proposal $other): bool => ! $isPresented($other) && $cameAfter($other)) === [] ? null : self::NOT_ALONE,
            ! $cameAfter($card) => self::notAsked(! $presentedWaits),
            $presentedWaits => self::NOT_ALONE,
            // Otázka nástrojem ukazuje jen na své karty a tahle mezi nimi není: jeho slova můžou patřit k té otázce.
            QuestionCards::stored($reply->body) !== null => self::AFTER_QUESTION,
            default => null,
        };
    }

    /**
     * Přišla karta až po odpovědi Báry? Porovnává se ostře: `created_at` karty má jen celé sekundy, takže karta ze stejné
     * sekundy jako odpověď se za novější nebere. Bezpečný směr, nejvýš otázka navíc; karta z téhož tahu je předložená tak jako tak.
     */
    private static function cameAfter(Proposal $card, ConversationEntry $reply): bool
    {
        return $card->created_at !== null && $card->created_at->greaterThan($reply->created_at);
    }

    /**
     * Jiné karty než `$card` z obou skupin (předložené `$presented`, nebo novější než `$reply`), které na něj ve chvíli
     * jeho věty čekaly: viděl je ({@see self::seen()}), smí je vidět a jde na ně odpovědět větou (stejný výběr, jaký Bára
     * dostává jako karty s `answer_choices`).
     *
     * @param  list<string>  $presented
     * @return list<Proposal>
     */
    private function waitingBeside(Proposal $card, CarbonImmutable $saidAt, ?string $userId, array $presented, ConversationEntry $reply): array
    {
        $waiting = Proposal::query()->whereKeyNot($card->id)->whereIn('status', ProposalStatus::open())
            ->where(fn (Builder $query) => $query->whereIn('id', $presented)->orWhere('created_at', '>', $reply->created_at->format('Y-m-d H:i:s.uP')))
            ->orderBy('created_at')->orderBy('id')->get()->all();

        return array_values(array_filter($waiting, fn (Proposal $other): bool => self::seen($other, $saidAt)
            && $this->subjects->visibleTo($other->subject_type, $other->subject_id, $userId)
            && $this->types->sentenceAnswersOf($other) !== null));
    }
}
