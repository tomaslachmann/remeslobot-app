<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Support\Tenancy\UserContext;

/**
 * Co čeká na rozhodnutí řemeslníka (#644): otevřené návrhy firmy napříč subjekty, jak je vidí ve výpisu
 * v aplikaci ({@see Proposals::waiting()}, #170, #645), jako podklad pro tah nad jeho rozhovorem. U každého
 * druh, stav, kdy vznikl a obsah ({@see EntryDigest::proposal()}), termíny, na které odkazuje, a kdo a co
 * chtěl (u předání zpráva zákazníka, kvůli které vzniklo, u odpovědi zákazníkovi zpráva, na kterou odpovídá, u oznámení o návratu zákazníka zpráva, kterou se ozval).
 * U karty, na kterou smí Bára odpovědět za něj podle jeho věty (#1809), i odpovědi, které karta nabízí k ťuknutí
 * (`answer_choices`), jestli bere jeho vlastní slova (`answer_own_words`) a jestli souhlas chce podpis (`requires_signature`); říká to druh karty
 * ({@see ProposalTypes::sentenceAnswersOf()}), popis nástroje proto druhy nevyjmenovává. `id` je stejné jako `proposal_id` v historii,
 * takže parťák pozná kartu, na kterou se řemeslník ptá. Text zákazníka je nedůvěryhodný obsah: jde jen
 * jako data v popisu subjektu. Je to podklad, ne seznam k odříkání: co z něj řekne, rozhoduje parťák.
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

    public function __construct(private Proposals $proposals, private EntryDigest $digest, private ProposalTypes $types) {}

    /**
     * Návrhy čekající na uživatele `$userId` od nejstaršího, časy v pásmu `$timezone`; nic, když nic nečeká.
     *
     * @return array{open_proposals?: list<array<string, mixed>>, open_proposals_not_listed?: int}
     */
    public function of(string $userId, string $timezone): array
    {
        [$waiting, $total] = UserContext::run($userId, fn (): array => [$this->proposals->waiting(self::LIMIT), $this->proposals->open()->count()]);

        if ($waiting === []) {
            return [];
        }
        $unlisted = $total - count($waiting);

        return [
            'open_proposals' => array_map(fn (OpenProposal $open) => $this->brief($open, $timezone), $waiting),
            ...($unlisted > 0 ? ['open_proposals_not_listed' => $unlisted] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function brief(OpenProposal $open, string $timezone): array
    {
        $message = $open->customerMessage;

        return [
            'id' => $open->proposal->id,
            ...$this->digest->proposal($open->proposal, $timezone),
            ...$this->answers($open->proposal),
            ...($open->appointments === [] ? [] : ['appointments' => ScheduleSlots::forModel($open->appointments)]),
            // Text zákazníka jen jako data se zdrojem (kanál), stejně jako historie místnosti.
            ...($message === null ? [] : ['customer_message' => $message->forModel()]),
        ];
    }

    /**
     * Odpovědi větou; u karty s podpisem i `requires_signature`, ať model souhlas větou nezkouší naslepo (review #1812 L1).
     *
     * @return array{answer_choices?: list<array<string, mixed>>, answer_own_words?: bool, requires_signature?: true} nic u karty, na kterou se větou neodpovídá
     */
    private function answers(Proposal $proposal): array
    {
        $answers = $this->types->sentenceAnswersOf($proposal);

        return $answers === null ? [] : [
            'answer_choices' => $answers->choices,
            'answer_own_words' => $answers->freeTextField !== null,
            ...($proposal->requires_signature ? ['requires_signature' => true] : []),
        ];
    }
}
