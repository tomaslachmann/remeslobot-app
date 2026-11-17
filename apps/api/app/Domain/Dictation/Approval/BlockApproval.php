<?php

namespace App\Domain\Dictation\Approval;

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Dictation\Dictation;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Hotový blok diktátu jako návrh ke schválení (ADR 0042, návrh §3.1; #269). Po konci diktátu bez
 * otázek převede modul druhu věty blok na odložený příkaz ({@see SentenceKind::proposal()})
 * a parťák ho navrhne řemeslníkovi, který diktoval, v jeho rozhovoru. Bez souhlasu se nic
 * neprovede; podpis určí příkaz. Jádro se podle druhu věty nevětví: druh bez příkazu návrh nemá.
 *
 * Klíč návrhu je `dictation:{id}:proposal`, takže opakovaný nebo souběžný konec druhý návrh
 * nezaloží a konec, který po pádu požadavku návrh nezaložil, ho založí při opakování.
 *
 * TODO(#1149): dokud jsou otázky po domluvení, návrh nevznikne; vznikne z bloku doplněného odpověďmi.
 */
final readonly class BlockApproval
{
    public function __construct(private Proposals $proposals, private SentenceKinds $kinds, private DeferredCommands $commands) {}

    /** Založí návrh z hotového bloku skončeného diktátu, když ho blok má a ještě nevznikl. */
    public function raise(string $companyId, string $dictationId): void
    {
        [$userId, $proposal, $text] = CompanyContext::run($companyId, fn () => $this->proposal($dictationId)) ?? [null, null, null];

        if ($userId === null || $proposal === null) {
            return;
        }
        $payload = [...($text === null ? [] : ['text' => $text]), 'command' => ['type' => $proposal->command, 'input' => $proposal->input]];

        try {
            $result = $this->proposals->raise(Actor::assistantFor($companyId, $userId), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $userId, $payload, self::key($dictationId)));
        } catch (IdempotencyKeyConflict) {
            // Dřívější pokus klíč odmítl nad jiným vstupem (ceník se mezitím změnil): návrh nevznikne.
            $result = null;
        }
        if ($result === null || ! $result->ok()) {
            Log::warning('Návrh z hotového bloku diktátu nevznikl.', ['dictation_id' => $dictationId, 'reason' => $result?->rejectionCode('rejected') ?? 'idempotency_conflict']);
        }
    }

    /** Návrh z hotového bloku diktátu `$dictation`; `null`, dokud nevznikl. */
    public function idOf(Dictation $dictation): ?string
    {
        return $dictation->finished() ? CompanyContext::run($dictation->company_id, fn () => $this->existing($dictation->id)) : null;
    }

    /**
     * Kdo diktoval, příkaz a text karty, nebo `null`, když návrh nemá vzniknout: diktát neskončil,
     * zbývají otázky, návrh už je, nebo druh věty pro blok příkaz nemá.
     *
     * @return array{string, BlockProposal, string|null}|null
     */
    private function proposal(string $dictationId): ?array
    {
        $dictation = Dictation::query()->findOrFail($dictationId);
        $block = $dictation->block();

        if (! $dictation->finished() || ($dictation->questions ?? []) !== [] || $block->sentenceKind === null || $this->existing($dictationId) !== null) {
            return null;
        }
        $proposal = $this->kinds->get($block->sentenceKind)->proposal($block);
        if ($proposal === null) {
            return null;
        }
        $command = $this->commands->find($proposal->command);

        return [$dictation->user_id, $proposal, $command instanceof ComposesText ? $command->text($proposal->input) : null];
    }

    /** Návrh diktátu podle klíče, ve firmě z kontextu. */
    private function existing(string $dictationId): ?string
    {
        $id = Proposal::query()->where('idempotency_key', self::key($dictationId))->value('id');

        return is_string($id) ? $id : null;
    }

    private static function key(string $dictationId): string
    {
        return "dictation:{$dictationId}:proposal";
    }
}
