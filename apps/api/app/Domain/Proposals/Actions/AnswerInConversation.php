<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Bára zavře otevřenou otázku podle odpovědi řemeslníka v rozhovoru (#616, zakladatel 7. 11. 2026:
 * „Bára ji zavře sama (Recommended)“): že je to odpověď, posoudil model, kód hlídá jen to, co je
 * jeho. Návrh musí patřit firmě (404 pod RLS), být otevřený (`already_decided`) a jeho obsah to
 * musí dovolovat ({@see ClosableInConversationType}, ne větvení podle druhu): řemeslník jedná slovy,
 * Bára je jen zapíše. Odpověď je totéž co odpověď vlastními slovy na kartě: `{"text": …}`, navíc s jeho zprávami z tahu.
 * Třída `FreeForUser` (ADR 0041): akce sama nic neposílá a jedná jen ten, kdo jedná za uživatele.
 */
final readonly class AnswerInConversation implements Action, ConcernsNoCustomer, FreeForUser, PersonalInput
{
    /** Klíč výsledku: vznikl slib zákazníkovi? Podle něj se řídí obnova tahu. */
    public const string RELAY_PROMISED = 'relay_promised';

    public function __construct(
        public string $proposalId,
        public string $said,
        /** Slíbila Bára, že to zákazníkovi předá? Model chtěl vzkaz (`tell_customer`, #731) a při zavření mu nic nebránilo. */
        public bool $tellCustomer = false,
        /** Všechny jeho zprávy z tahu, ve kterém `said` řekl (#830): dostane je kontrola odpovědi, zákazníkovi nejdou. */
        public ?string $message = null,
        /** Záznam rozhovoru, ve kterém `said` řekl: podle něj kontrola pozdější zprávy ví, na co ta věta odpovídala (#1819). */
        public ?string $entryId = null,
    ) {}

    public static function personalInput(): array
    {
        return ['said', 'message'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);

        $type = app(ProposalTypes::class)->get($proposal->type);

        if (! $type instanceof ClosableInConversationType || ! $type->closesInConversation($proposal->payload)) {
            throw new Rejection('not_closable_in_conversation', 'Tenhle návrh se odpovědí v rozhovoru nezavírá.');
        }

        $answered = Decisions::answerInConversation($context, $proposal->id, $this->said, $this->message, $this->entryId);

        if ($this->tellCustomer) {
            $context->record(AnswerRelayRequested::class, $proposal->id, []);
        }

        return [...$answered, self::RELAY_PROMISED => $this->tellCustomer];
    }
}
