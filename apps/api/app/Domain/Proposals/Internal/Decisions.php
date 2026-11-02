<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use Illuminate\Support\Facades\DB;

/**
 * Rozhodnutí o návrhu, společné akcím modulu. Rozhodnutí je podmíněný zápis
 * `UPDATE … WHERE status IN (pending, cancel_offered)` (ADR 0038): ze souběžných odpovědí
 * vyhraje první a druhá dostane odmítnutí `already_decided` („už vyřízeno“), ne „zastaralé“.
 */
final class Decisions
{
    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function answer(ActionContext $context, string $proposalId, array $answer, ?string $signedHash, ?string $signature): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('answer_by_tradesman', 'Na návrh odpovídá jen řemeslník.');
        }

        $proposal = AggregateLookup::find(Proposal::class, $proposalId);
        $accepted = app(ProposalTypes::class)->get($proposal->type)->answer($proposal, $answer);

        if ($proposal->requires_signature && $accepted->binding && $signature === null) {
            throw new Rejection('signature_required', 'Souhlas s tímto návrhem musí podepsat zařízení.');
        }
        if ($signedHash !== null && ! hash_equals($proposal->payload_hash, $signedHash)) {
            throw new Rejection('payload_changed', 'Podepsaný obsah neodpovídá návrhu.');
        }

        self::decide($proposal, ProposalStatus::Answered, [
            'answer' => json_encode((object) $accepted->value, JSON_THROW_ON_ERROR),
            'answered_by' => $context->actor->id,
            'answered_at' => now(),
            'signature' => $signature,
        ]);
        $context->record(ProposalAnswered::class, $proposal->id, ['answered_by' => $context->actor->id]);

        return ['proposal_id' => $proposal->id, 'status' => ProposalStatus::Answered->value];
    }

    /**
     * @return array<string, mixed>
     */
    public static function withdraw(ActionContext $context, string $proposalId): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $proposalId);
        self::decide($proposal, ProposalStatus::Withdrawn, ['withdrawn_at' => now()]);
        $context->record(ProposalWithdrawn::class, $proposal->id);

        return ['proposal_id' => $proposal->id, 'status' => ProposalStatus::Withdrawn->value];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function decide(Proposal $proposal, ProposalStatus $status, array $changes): void
    {
        $decided = Proposal::query()
            ->whereKey($proposal->id)
            ->whereIn('status', ProposalStatus::open())
            ->update([
                ...$changes,
                'status' => $status,
                // Rozhodnutý návrh už žádný navazující krok nemá.
                'follow_up_at' => null,
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

        if ($decided !== 1) {
            $current = Proposal::query()->whereKey($proposal->id)->value('status');

            throw new Rejection('already_decided', 'Už vyřízeno.', ['status' => $current instanceof ProposalStatus ? $current->value : $current]);
        }
    }
}
