<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;
use App\Domain\Steps\AssistantStep;
use App\Support\Database\TransactionLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * Připíše záznam do rozhovoru uživatele (agregát záznam, ADR 0038). Volá ho {@see Conversation}.
 * Kdo smí psát, jaký obsah a odkazy záznam má, říká modul druhu; jádro ověří, že uživatel je
 * aktivní člen firmy a odkazovaný návrh či krok ve firmě existuje (jinak odmítnutí, ne chyba
 * databáze). Pořadí `seq` a den firmy přidělí pod zámkem rozhovoru, takže se záznamy uživatele
 * nepředbíhají.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`), ale do rozhovoru řemeslníka nikdy nepíše strana
 * zákazníka (`CustomerNever`: odkaz z portálu ani parťák, který nejedná za uživatele).
 */
final readonly class AppendEntry implements Action, CustomerNever, Free
{
    private const string LOCK_SCOPE = 'conversation';

    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public string $entryId,
        public string $userId,
        public string $kind,
        public array $body,
        public ?string $proposalId = null,
        public ?string $stepId = null,
        public ?string $turnId = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $kind = app(EntryKinds::class)->get($this->kind);
        $kind->author()->assertWrittenBy($context->actor, $this->userId);
        $kind->validate(new EntryContent($this->body, $this->proposalId, $this->stepId));
        $this->assertReferences();

        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:{$this->userId}");
        $last = ConversationEntry::query()->where('user_id', $this->userId)->max('seq');
        $seq = (is_numeric($last) ? (int) $last : 0) + 1;
        $company = Company::query()->findOrFail($context->companyId());

        try {
            $entry = ConversationEntry::query()->create([
                'id' => strtolower($this->entryId),
                'user_id' => strtolower($this->userId),
                'local_date' => (string) $company->timezone->localDate(now()),
                'seq' => $seq,
                'kind' => $kind->name(),
                // Prázdný obsah (odkaz na návrh či krok) je v databázi JSON objekt `{}`, ne pole.
                'body' => $this->body === [] ? new stdClass : $this->body,
                'proposal_id' => $this->proposalId,
                'step_id' => $this->stepId,
                'turn_id' => $this->turnId,
            ]);
        } catch (UniqueConstraintViolationException) {
            // ID už má záznam, který tu nejde vidět (jiná firma nebo jiný uživatel).
            throw new Rejection('entry_id_taken', 'Záznam s tímto ID už existuje.');
        }
        $context->record(EntryAdded::class, $entry->id, [
            'kind' => $entry->kind,
            'user_id' => $entry->user_id,
            'seq' => $entry->seq,
            'proposal_id' => $entry->proposal_id,
            'step_id' => $entry->step_id,
            'turn_id' => $entry->turn_id,
        ]);

        return ['entry_id' => $entry->id, 'seq' => $entry->seq, 'local_date' => $entry->local_date];
    }

    /** @throws Rejection */
    private function assertReferences(): void
    {
        foreach (['entryId' => $this->entryId, 'userId' => $this->userId, 'turnId' => $this->turnId] as $field => $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new Rejection(EntryContent::INVALID, "Pole {$field} musí být UUID.");
            }
        }
        if (Membership::activeFor($this->userId) === null) {
            throw new Rejection('not_a_member', 'Rozhovor patří jen aktivnímu členovi firmy.');
        }
        if ($this->proposalId !== null && ! AggregateLookup::exists(Proposal::class, $this->proposalId)) {
            throw new Rejection('unknown_proposal', 'Návrh ve firmě neexistuje.');
        }
        if ($this->stepId !== null && ! AggregateLookup::exists(AssistantStep::class, $this->stepId)) {
            throw new Rejection('unknown_step', 'Krok ve firmě neexistuje.');
        }
    }
}
