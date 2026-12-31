<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Support\Tenancy\UserContext;

/**
 * Co čeká na rozhodnutí řemeslníka (#644): otevřené návrhy firmy napříč subjekty, jak je vidí ve výpisu
 * v aplikaci ({@see Proposals::waiting()}, #170, #645), jako podklad pro tah nad jeho rozhovorem. U každého
 * druh, stav, kdy vznikl a obsah ({@see EntryDigest::proposal()}), termíny, na které odkazuje, a kdo a co
 * chtěl (u předání zpráva zákazníka, kvůli které vzniklo, u odpovědi zákazníkovi zpráva, na kterou odpovídá). `id` je stejné jako `proposal_id` v historii,
 * takže parťák pozná kartu, na kterou se řemeslník ptá. U karty, na kterou smí Bára odpovědět za něj podle jeho věty
 * (`answer_card`, #1809), i na co se karta ptá a co znamenají její možnosti (`answer_question`, {@see ProposalTypes::sentenceQuestionOf()},
 * review #1855 B1), odpovědi, které karta nabízí k ťuknutí (`answer_choices`), jestli bere jeho vlastní slova
 * (`answer_own_words`) a jestli souhlas chce podpis (`requires_signature`); říká to druh karty
 * ({@see ProposalTypes::sentenceAnswersOf()}), popis nástroje proto druhy nevyjmenovává. Text zákazníka je nedůvěryhodný obsah: jde jen
 * jako data v popisu subjektu. Je to podklad, ne seznam k odříkání: co z něj řekne, rozhoduje parťák.
 *
 * Každá čekající věc říká, jestli ji Bára navrhla v tomhle rozhovoru (`yours`, {@see CardConversation::raisedInConversationOf()},
 * review #2153 S1): tatáž definice rozhoduje, co smí vzít zpátky (`withdraw_proposal`), takže model původ nehádá.
 *
 * Oznámení nečeká na rozhodnutí (#1822), proto není mezi `open_proposals` ani v počtu: Bára o něm ale ví (ADR 0049 zásada 10)
 * z `recent_notices`, nejvýš {@see self::NOTICES} nejnovějších čerstvých ({@see Listing::NOTICE_DAYS} dní, nepotvrzují se),
 * ve stejném tvaru jako `open_proposals` (u oznámení o návratu zákazníka i jeho zpráva, #856); kolik se nevešlo, říká
 * `recent_notices_not_listed`.
 *
 * TODO(#1820): `recent_notices` je přechodná cesta, dokud oznámení nejsou záznamem v rozhovoru (ADR 0049, zásada 10).
 *
 * Čte v `UserContext` vlastníka rozhovoru, takže výběr je stejný jako jeho výpis: návrhy z jeho soukromého
 * rozhovoru ano, z cizího ne; omezení podle rolí přijde s #596 ve výpisu. Ve firmě z `CompanyContext::run()`.
 */
final readonly class WaitingProposals
{
    /**
     * Kolik nejnovějších návrhů nejvýš kontext nese, ať nepřeteče (moje rozhodnutí, #644): s textem
     * zákazníka do {@see CustomerMessages::MAX_LENGTH} znaků je to nejvýš pár tisíc tokenů. Kolik
     * se nevešlo, říká `open_proposals_not_listed`.
     */
    public const int LIMIT = 10;

    /** Kolik nejnovějších oznámení nejvýš kontext nese (`recent_notices`). */
    public const int NOTICES = 10;

    public function __construct(private Proposals $proposals, private EntryDigest $digest, private ProposalTypes $types, private ReplacedCards $replaced, private ProposalWording $wording, private CardConversation $cards) {}

    /**
     * Návrhy čekající na uživatele `$userId` od nejstaršího, časy v pásmu `$timezone`; nic, když nic nečeká.
     *
     * @return array{open_proposals?: list<array<string, mixed>>, open_proposals_not_listed?: int, recent_notices?: list<array<string, mixed>>, recent_notices_not_listed?: int}
     */
    public function of(string $userId, string $timezone): array
    {
        [$waiting, $notices, $total, $noticeTotal] = UserContext::run($userId, fn (): array => [
            ...$this->shown(),
            $this->proposals->open()->count(),
            $this->proposals->notices()->count(),
        ]);
        $unlisted = $total - count($waiting);
        // Co čekající karta nahradila, jako u výsledku karty v historii (`replaces`, review #2125 L2).
        $replaced = $this->replaced->of(array_map(fn (OpenProposal $open) => $open->proposal, [...$waiting, ...$notices]));

        return [
            ...($waiting === [] ? [] : ['open_proposals' => array_map(fn (OpenProposal $open) => [...$this->brief($open, $timezone, $replaced), 'yours' => $this->cards->raisedInConversationOf($open->proposal, $userId)], $waiting)]),
            ...($unlisted > 0 ? ['open_proposals_not_listed' => $unlisted] : []),
            ...($notices === [] ? [] : ['recent_notices' => array_map(fn (OpenProposal $open) => $this->brief($open, $timezone, $replaced), $notices)]),
            ...($noticeTotal > count($notices) ? ['recent_notices_not_listed' => $noticeTotal - count($notices)] : []),
        ];
    }

    /**
     * Karty, které tah dostane v `open_proposals` a `recent_notices` ({@see of()}), jako návrhy: podklad kontroly
     * odpovědi o kartách, které Bára v tahu viděla ({@see SeenCards}, #1717).
     *
     * @return list<Proposal>
     */
    public function cards(string $userId): array
    {
        return UserContext::run($userId, fn (): array => array_map(fn (OpenProposal $open) => $open->proposal, array_merge(...$this->shown())));
    }

    /**
     * Čekající karty a čerstvá oznámení, jak je tah ukáže, každé nejvýš do svého stropu.
     *
     * @return array{0: list<OpenProposal>, 1: list<OpenProposal>}
     */
    private function shown(): array
    {
        return [$this->proposals->waiting(self::LIMIT), $this->proposals->waiting(self::NOTICES, listing: Listing::Information)];
    }

    /**
     * @param  array<string, array<string, mixed>>  $replaced  `replaces` podle ID karty ({@see ReplacedCards})
     * @return array<string, mixed>
     */
    private function brief(OpenProposal $open, string $timezone, array $replaced): array
    {
        $message = $open->customerMessage;
        $facts = $this->wording->facts($open->proposal);

        return [
            'id' => $open->proposal->id,
            ...$this->digest->proposal($open->proposal, $timezone),
            ...$this->answers($open->proposal),
            ...($open->appointments === [] ? [] : ['appointments' => ScheduleSlots::forModel($open->appointments)]),
            ...(isset($replaced[$open->proposal->id]) ? ['replaces' => $replaced[$open->proposal->id]] : []),
            // Fakta znění ve tvaru k vyslovení jako u výsledku karty v historii (#1717 B1').
            ...($facts === [] ? [] : ['facts' => $facts]),
            // Text zákazníka jen jako data se zdrojem (kanál), stejně jako historie místnosti.
            ...($message === null ? [] : ['customer_message' => $message->forModel()]),
        ];
    }

    /**
     * Odpovědi větou, v pořadí tlačítek, a kdy odejde odložená zpráva (`send_later`, #2550); u karty s podpisem i `requires_signature`, ať model souhlas větou nezkouší naslepo (review #1812 L1).
     *
     * @return array{answer_question?: string, answer_choices?: list<array<string, mixed>>, send_later?: string|null, answer_own_words?: bool, requires_signature?: true} nic u karty, na kterou se větou neodpovídá
     */
    private function answers(Proposal $proposal): array
    {
        $answers = $this->types->sentenceAnswersOf($proposal);
        $question = $this->types->sentenceQuestionOf($proposal);

        return $answers === null ? [] : [
            ...($question === null ? [] : ['answer_question' => $question]),
            'answer_choices' => $answers->choices,
            ...($answers->sendTime?->later() === null ? [] : ['send_later' => $answers->sendTime->spoken]),
            'answer_own_words' => $answers->freeTextField !== null,
            ...($proposal->requires_signature ? ['requires_signature' => true] : []),
        ];
    }
}
