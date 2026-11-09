<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\EntryThinking;

/**
 * Doplní přemýšlení k už zapsanému záznamu rozhovoru (#705, #760): blok se zapisuje během tahu,
 * přemýšlení je známé až na jeho konci. Volá ji {@see Conversation}. Záznam hledá v kontextu firmy
 * a `UserContext` vlastníka rozhovoru, cizí záznam je 404. Jestli druh přemýšlení nese, říká jeho
 * modul; jádro se podle druhu nevětví.
 *
 * Text přemýšlení může jmenovat lidi a jako celý vstup příkazu je i v `action_invocations.input`,
 * stejně jako obsah záznamu u {@see AppendEntry} (ADR 0040).
 *
 * TODO(#296): výmaz člověka musí počítat i se vstupem `AttachEntryThinking` a s textem přemýšlení
 * u bloků (`conversation_entries.body.thinking.text`).
 *
 * Třída rizika stejná jako {@see AppendEntry}: zápis bez dopadu ven (`Free`), strana zákazníka do
 * rozhovoru řemeslníka nepíše nikdy (`CustomerNever`).
 */
final readonly class AttachEntryThinking implements Action, CustomerNever, Free
{
    public function __construct(
        public string $entryId,
        public EntryThinking $thinking,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $entry = AggregateLookup::find(ConversationEntry::class, $this->entryId, forUpdate: true);
        $kind = app(EntryKinds::class)->stored($entry->kind);
        $kind->author()->assertWrittenBy($context->actor, $entry->user_id);
        $body = [...$entry->body, EntryThinking::FIELD => $this->thinking->body()];
        $kind->validate(new EntryContent($body, $entry->proposal_id, $entry->step_id));
        $entry->body = $body;
        $entry->save();

        return ['entry_id' => $entry->id];
    }
}
