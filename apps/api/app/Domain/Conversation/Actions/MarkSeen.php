<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Seen\ConversationRead;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Řemeslník viděl na obrazovce svůj rozhovor po záznam `seq` (CONTEXT: Minule; zakladatel
 * 4. 11. 2026 v #220: Minule je poslední záznam, který skutečně viděl). Volá ho {@see Conversation}.
 * Minule se posouvá jen dopředu: starší `seq` (pozdě doručený požadavek z druhého telefonu) nic
 * nezmění. Stejné `seq` posune jen čas, kdy řemeslník rozhovor viděl (otevřel aplikaci a nic
 * nového nebylo). Záznamy začínají `seq` 1; `seq`, který v rozhovoru ještě není (i 0 v prázdném
 * rozhovoru), je odmítnutí `unknown_seq`, takže Minule nevznikne bez viděného záznamu.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class MarkSeen implements Action, CustomerNever, Free
{
    private const string LOCK_SCOPE = 'conversation_read';

    public function __construct(
        public string $userId,
        public int $seq,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = strtolower($this->userId);
        if (UserContext::current() !== $userId) {
            throw new LogicException('Minule se zapisuje jen v UserContext vlastníka rozhovoru (RLS company_user_owner).');
        }
        $actor = $context->actor;
        if ($actor->kind !== ActorKind::Tradesman || strtolower((string) $actor->id) !== $userId) {
            throw new Rejection('not_conversation_owner', 'Kde skončil v rozhovoru, říká jen řemeslník sám.');
        }

        TransactionLock::acquire(self::LOCK_SCOPE, strtolower($context->companyId()).":{$userId}");
        $last = ConversationEntry::query()->where('user_id', $userId)->max('seq');
        if ($this->seq < 1 || $this->seq > (is_numeric($last) ? (int) $last : 0)) {
            throw new Rejection('unknown_seq', 'Takový záznam v rozhovoru není.');
        }

        $read = ConversationRead::query()->where('user_id', $userId)->first();
        if ($read === null) {
            $read = ConversationRead::query()->create(['user_id' => $userId, 'seen_seq' => $this->seq, 'seen_at' => now()]);
        } elseif ($this->seq >= $read->seen_seq) {
            $read->seen_seq = $this->seq;
            $read->seen_at = now()->toImmutable();
            $read->save();
        }

        return ['seen_seq' => $read->seen_seq];
    }
}
