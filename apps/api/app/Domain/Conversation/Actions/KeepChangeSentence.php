<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Changes\Prepared\PreparedSentence;
use App\Domain\Conversation\Changes\Prepared\PreparedSentences;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Uloží větu o změnách, kterou tah `tradesman` připravil předem (#461), pro rozhovor uživatele:
 * nahradí předchozí a připočte ji k vět dne firmy `$preparedOn` (denní strop volání modelu).
 * Volá ho {@see PreparedSentences}. Píše jen systém (příprava na pozadí), nikdy řemeslník ani
 * zákazník.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class KeepChangeSentence implements Action, CustomerNever, Free
{
    private const string LOCK_SCOPE = 'conversation_change_sentence';

    public function __construct(
        public string $userId,
        public string $fingerprint,
        public string $sentence,
        public string $preparedOn,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = strtolower($this->userId);
        if (UserContext::current() !== $userId) {
            throw new LogicException('Věta o změnách se zapisuje jen v UserContext vlastníka rozhovoru (RLS company_user_owner).');
        }
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('not_system', 'Větu o změnách připravuje jen systém.');
        }

        TransactionLock::acquire(self::LOCK_SCOPE, strtolower($context->companyId()).":{$userId}");
        $kept = PreparedSentence::query()->where('user_id', $userId)->first() ?? new PreparedSentence(['user_id' => $userId]);
        $kept->prepared_count = $kept->exists && $kept->prepared_on === $this->preparedOn ? $kept->prepared_count + 1 : 1;
        $kept->fill(['fingerprint' => $this->fingerprint, 'sentence' => $this->sentence, 'prepared_on' => $this->preparedOn, 'prepared_at' => now()]);
        $kept->save();

        return ['prepared_count' => $kept->prepared_count];
    }
}
