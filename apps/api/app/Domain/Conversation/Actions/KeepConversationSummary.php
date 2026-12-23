<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Support\Database\TransactionLock;

/**
 * Uloží shrnutí rozhovoru (#807) a nahradí předchozí. `$previousToSeq` je konec shrnutí, ze kterého
 * nové vzniklo (`null` = žádné nebylo): když se mezitím posunulo, je nové zastaralé a odmítne se,
 * takže opakovaný nebo pozdní běh shrnutí nepřepíše novější paměť. Záznamů rozhovoru se nedotýká.
 * Píše jen systém v `UserContext` vlastníka rozhovoru (RLS `company_user_owner`).
 *
 * Text jmenuje lidi a jako celý vstup příkazu je i v `action_invocations.input`, bez vazby na
 * člověka (ADR 0040).
 *
 * Výmaz kohokoli ve firmě plošně smaže shrnutí firmy (krok `assistant_derived_texts`, #298); podle jména hledat nejde
 * (ADR 0041). Příští záznam shrnutí složí znovu. TODO(#296): výmaz rediguje i vstup všech `KeepConversationSummary`.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do rozhovoru řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class KeepConversationSummary implements Action, CustomerNever, Free
{
    private const string LOCK_SCOPE = 'conversation_summary';

    public function __construct(
        public string $userId,
        public int $fromSeq,
        public int $toSeq,
        public string $text,
        public ?string $modelCallId,
        public ?int $previousToSeq,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('not_system', 'Shrnutí rozhovoru skládá jen systém.');
        }
        $userId = strtolower($this->userId);
        TransactionLock::acquire(self::LOCK_SCOPE, strtolower($context->companyId()).":{$userId}");
        $row = ConversationSummary::query()->where('user_id', $userId)->first() ?? new ConversationSummary(['user_id' => $userId]);
        if (($row->exists ? $row->to_seq : null) !== $this->previousToSeq) {
            throw new Rejection('summary_moved', 'Shrnutí se mezitím posunulo, tohle je zastaralé.');
        }
        $row->fill([
            'from_seq' => $this->fromSeq,
            'to_seq' => $this->toSeq,
            'text' => $this->text,
            'model_call_id' => $this->modelCallId,
            'composed_at' => now(),
        ])->save();

        return ['to_seq' => $row->to_seq];
    }
}
