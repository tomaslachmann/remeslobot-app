<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Reach;

use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\Conversation\AnsweredQuestion;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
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
 *    (tah, který napsal její poslední odpověď v jeho rozhovoru, {@see self::presentedBy()}), a ty, které **přišly až po té
 *    odpovědi**. Karta je na řadě, když patří do jedné z nich a druhá je prázdná. Starší karta na řadě není
 *    ({@see self::NOT_ASKED}); když něco čeká v obou skupinách, není jasné, na co odpovídá ({@see self::NOT_ALONE}).
 *
 * Co je „předložil“, ví kód z deníku tahu, ne z textu odpovědi: tah kartu založil (`proposals.turn_id`), výsledek jeho
 * nástroje o čekající kartě mluvil ({@see ToolOutcome::$waitingCardId}: založená, nebo tatáž už čekala), karta navázala
 * na kartu, kterou řemeslník právě vyřídil ({@see self::followingOn()}), Bára se na ni
 * zeptala otázkou s jejím id ({@see ToolOutcome::presenting()}, `ask_for_decision`), nebo bylo
 * odmítnutí nad kartou ({@see ToolOutcome::about()}) to poslední, co tah nástroji udělal: Bára po něm už nic nezařizovala
 * a jen odpověděla, tedy se doptala. Odmítnutí, po kterém tah zkusil cokoli dalšího, kartu nepředkládá (review #2336 S1).
 * Otázka položená jen textem stav nemá: na tu kód nevidí (ADR 0041) a kartu neblokuje ani neotevírá.
 *
 * Kartu, která na řadě není, vyřídí věta o jednu otázku později; ťuknutím jde vyřídit vždy.
 */
final readonly class CardInReach
{
    /** Starší karta, kterou poslední tah Báry nepředložil. Fakta a další krok, žádné tvrzení o tom, na co se ptala. TODO(#746): text pro model bez evalu. */
    public const string NOT_ASKED = 'Nic se nezapsalo: tahle věc na něj čeká déle a tvoje poslední odpověď mu ji nepředložila, takže jeho slova k ní nejde s jistotou přiřadit. Když myslí ji, zeptej se ho na ni přes '.AskForDecisionTool::NAME.' s jejím id v proposal_ids (krátce řekni, o co v ní jde); jeho odpověď pak zapíšeš napoprvé. Neříkej mu, že ses na ni neptala, ani jak se jeho slova přiřazují.';

    /** Fakt k {@see self::NOT_ASKED}, když poslední tah Báry nepředložil žádnou čekající kartu (živé přehrání #2336: po odmítnutí Bára nikdy nezařídila, na co se ptala). */
    public const string ANSWERS_LAST_REPLY = 'Tvoje poslední odpověď mu žádnou čekající věc nepředložila: nejspíš odpovídá na to, co jsi mu v ní psala. Jestli ses ho v ní na něco ptala, zařiď to.';

    /** Čeká něco z toho, co mu Bára předložila, i něco, co přišlo po její odpovědi. TODO(#746): text pro model bez evalu. */
    public const string NOT_ALONE = 'Nic se nezapsalo: čeká na něj věc, kterou jsi mu naposledy předložila, a po tvé odpovědi mu přibyla další, takže není jasné, ke které jeho slova patří. Zeptej se ho přes '.AskForDecisionTool::NAME.', kterou myslí, s id obou v proposal_ids (krátce řekni, o co v nich jde); jeho odpověď pak zapíšeš napoprvé. Neříkej mu, jak se jeho slova přiřazují.';

    public function __construct(private AnsweredQuestion $asked, private ProposalSubjects $subjects, private ProposalTypes $types) {}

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
        $presented = array_values(array_unique([...$this->presentedBy($reply), ...$this->followingOn($saidAt)]));
        $beside = $this->waitingBeside($card, $saidAt, $userId, $presented, $reply);
        $isPresented = fn (Proposal $other): bool => in_array(strtolower($other->id), $presented, true);
        $cameAfter = fn (Proposal $other): bool => self::cameAfter($other, $reply);

        return match (true) {
            $isPresented($card) => array_filter($beside, fn (Proposal $other): bool => ! $isPresented($other) && $cameAfter($other)) === [] ? null : self::NOT_ALONE,
            $cameAfter($card) => array_filter($beside, $isPresented) === [] ? null : self::NOT_ALONE,
            default => $presented === [] ? self::NOT_ASKED."\n\n".self::ANSWERS_LAST_REPLY : self::NOT_ASKED,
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
     * Karty, které mu předložil tah, jenž napsal odpověď `$reply` (malými písmeny); odpověď bez tahu (zpráva od systému)
     * nepředkládá nic. Odmítnutí nad kartou se počítá, jen když je posledním výsledkem nástroje v tahu.
     *
     * @return list<string>
     */
    private function presentedBy(ConversationEntry $reply): array
    {
        if ($reply->turn_id === null) {
            return [];
        }
        $results = TurnStepRecord::query()->where('turn_id', $reply->turn_id)->where('kind', TurnStepKind::ToolResult)->orderBy('seq')->get();
        $last = $results->last();
        $ids = [];
        foreach ($results as $step) {
            if (! $step->is_error || $step === $last) {
                $ids = [...$ids, ...array_map(strtolower(...), $step->presented_proposal_ids ?? [])];
            }
        }
        foreach (Proposal::query()->where('turn_id', $reply->turn_id)->get() as $raised) {
            $ids[] = strtolower($raised->id);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Karty, které navázaly na kartu, kterou řemeslník právě vyřídil: mají s ní společný původní tah (`proposals.turn_id`,
     * karta z provedení příkazu ho dědí), vznikly až po jeho odpovědi na ni a od té odpovědi do `$saidAt` nic dalšího
     * nenapsal. Vzniknou dřív, než mu Bára o výsledku řekne („Zrušeno. Mám mu to napsat?“), takže by jinak na řadě
     * nebyly. Karta bez původního tahu nic nenavazuje.
     *
     * @return list<string>
     */
    private function followingOn(CarbonImmutable $saidAt): array
    {
        // `answered_at` má jen celé sekundy, jeho záznam mikrosekundy: bere se od začátku jeho sekundy, jinak by odpověď z téže sekundy vypadla.
        $since = $this->asked->lastOwnBefore($saidAt)?->created_at->startOfSecond();
        $settled = Proposal::query()->whereNotNull('turn_id')->whereNotNull('answered_at')
            ->when($since !== null, fn (Builder $query) => $query->where('answered_at', '>=', $since?->format('Y-m-d H:i:s.uP')))->get();
        $ids = [];
        foreach ($settled as $answered) {
            foreach (Proposal::query()->where('turn_id', $answered->turn_id)->whereKeyNot($answered->id)->where('created_at', '>=', $answered->answered_at?->startOfSecond()->format('Y-m-d H:i:s.uP'))->get() as $next) {
                $ids[] = strtolower($next->id);
            }
        }

        return $ids;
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
