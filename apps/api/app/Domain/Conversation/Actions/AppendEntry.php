<?php

namespace App\Domain\Conversation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PersonalInput;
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
use App\Domain\Conversation\Kinds\Erased\ConversationErasureStep;
use App\Domain\Proposals\Proposal;
use App\Domain\Steps\AssistantStep;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Připíše záznam do rozhovoru uživatele (agregát záznam, ADR 0038). Volá ho {@see Conversation}.
 * Kdo smí psát, jaký obsah a odkazy záznam má, říká modul druhu; jádro ověří, že uživatel je
 * aktivní člen firmy a odkazovaný návrh či krok ve firmě existuje (jinak odmítnutí, ne chyba
 * databáze). Pořadí `seq` a den firmy přidělí pod zámkem rozhovoru drženým do commitu, takže se
 * záznamy uživatele nepředbíhají. Volající běží v `UserContext` vlastníka rozhovoru (tah #219,
 * konzument události), jinak je to chyba volajícího, ne odmítnutí.
 *
 * Obsah záznamu je i ve vstupu příkazu; výmaz člověka ho tam vyprázdní spolu se záznamem ({@see ConversationErasureStep}).
 *
 * Třída rizika: zápis bez dopadu ven (`Free`), ale do rozhovoru řemeslníka nikdy nepíše strana
 * zákazníka (`CustomerNever`: odkaz z portálu ani parťák, který nejedná za uživatele).
 */
final readonly class AppendEntry implements Action, CustomerNever, Free, PersonalInput
{
    private const string LOCK_SCOPE = 'conversation';

    private const string ID_CONSTRAINT = 'conversation_entries_pkey';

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

    public static function personalInput(): array
    {
        return ['body'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        // ID uživatele jednou malými písmeny: zámek, pořadí i zápis musí mluvit o tomtéž rozhovoru.
        $userId = strtolower($this->userId);
        if (UserContext::current() !== $userId) {
            throw new LogicException('Do rozhovoru se zapisuje jen v UserContext jeho vlastníka (RLS company_user_owner).');
        }
        $kind = app(EntryKinds::class)->get($this->kind);
        $kind->author()->assertWrittenBy($context->actor, $userId);
        $kind->validate(new EntryContent($this->body, $this->proposalId, $this->stepId));
        $this->assertReferences($userId);

        TransactionLock::acquire(self::LOCK_SCOPE, strtolower($context->companyId()).":{$userId}");
        $last = ConversationEntry::query()->where('user_id', $userId)->max('seq');
        $seq = (is_numeric($last) ? (int) $last : 0) + 1;

        try {
            $entry = ConversationEntry::query()->create([
                'id' => strtolower($this->entryId),
                'user_id' => $userId,
                'local_date' => (string) Company::current()->today(),
                'seq' => $seq,
                'kind' => $kind->name(),
                // Prázdný obsah (odkaz na návrh či krok) je v databázi JSON objekt `{}`, ne pole.
                'body' => $this->body === [] ? new stdClass : $this->body,
                'proposal_id' => $this->proposalId,
                'step_id' => $this->stepId,
                'turn_id' => $this->turnId,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Jen kolize ID: záznam s ním je tu neviditelný (jiná firma nebo jiný uživatel). Kolize
            // pořadí by byla chyba zámku a nesmí se tvářit jako obsazené ID.
            if (! str_contains($e->getMessage(), self::ID_CONSTRAINT)) {
                throw $e;
            }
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
    private function assertReferences(string $userId): void
    {
        foreach (['entryId' => $this->entryId, 'userId' => $userId, 'turnId' => $this->turnId] as $field => $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new Rejection(EntryContent::INVALID, "Pole {$field} musí být UUID.");
            }
        }
        if (Membership::activeFor($userId) === null) {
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
