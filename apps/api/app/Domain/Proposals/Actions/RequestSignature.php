<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Proposals\Events\ProposalSignatureRequested;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Žádost o podpis karty (#1810; zakladatel 6. 12. 2026: „Věta + Face ID (Doporučeno)“ a „Ano, hned“; ADR 0049 zásada 7):
 * ke kartě, jejíž souhlas chce podpis zařízení, se zapíše, kdo o podpis žádá, kdy a jeho slova, a telefon mu nabídne
 * Face ID nebo kód (událost {@see ProposalSignatureRequested}, stream). Žádost není schválení: stav karty ani odpověď se
 * nemění, nic se neprovede a nic neodejde; schválí ji až podepsaná odpověď ({@see AnswerSignedProposal}) jako dnes.
 * Platí jen pro obsah, ke kterému vznikla (`payload_hash`), a jen dokud karta čeká ({@see Proposal::signatureRequest()}).
 *
 * Tahle akce je žádost z věty (`answer_card` u karty, která čeká) nebo u karty, o které měla rozhodnout dohoda a zůstala čekat (#1617): jedná parťák za uživatele, karta je ve firmě
 * (404 pod RLS) a uživatel ji vidí, čeká a podpis chce. Žádost při vzniku karty z jeho pokynu zapíše {@see RaiseProposal}
 * týmž zápisem ({@see self::record()}). Třída `FreeForUser` jako odpověď větou: sama nic neposílá.
 */
final readonly class RequestSignature implements Action, ConcernsNoCustomer, FreeForUser, PersonalInput
{
    public function __construct(
        public string $proposalId,
        /** Jeho slova, kterými s kartou souhlasil, doslova z tahu; `null` u karty, kterou nechala čekat dohoda (#1617). */
        public ?string $said = null,
    ) {}

    public static function personalInput(): array
    {
        return ['said'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $actor = $context->actor;
        if (! $actor->assistsUser() || $actor->id === null) {
            throw new Rejection('answer_by_tradesman', 'Potvrzení v telefonu takhle vyžádá jen parťák za uživatele.');
        }
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);
        if (! app(ProposalSubjects::class)->visibleTo($proposal->subject_type, $proposal->subject_id, $actor->id)) {
            throw (new ModelNotFoundException)->setModel(Proposal::class, [$this->proposalId]);
        }
        if (! $proposal->requires_signature) {
            throw new Rejection('signature_not_required', 'Tohle v telefonu potvrzovat nemusíš.');
        }
        self::record($context, $proposal, $actor->id, $this->said);

        return ['proposal_id' => $proposal->id, 'status' => $proposal->status->value];
    }

    /**
     * Zapíše žádost uživatele `$userId` ke kartě `$proposal` a událost. Podmíněný zápis: karta musí čekat se stejným
     * obsahem, jinak `already_decided` (karta mezitím vyřízená nebo změněná). Novější žádost starší přepíše.
     *
     * @internal Sdílený zápis žádosti z věty a při vzniku karty ({@see RaiseProposal}).
     *
     * @throws Rejection
     */
    public static function record(ActionContext $context, Proposal $proposal, string $userId, ?string $said): void
    {
        $request = ['requested_by' => strtolower($userId), 'requested_at' => now()->toIso8601ZuluString('microsecond'), 'said' => $said, 'payload_hash' => $proposal->payload_hash];
        $written = Proposal::query()
            ->whereKey($proposal->id)
            ->whereIn('status', ProposalStatus::open())
            ->where('payload_hash', $proposal->payload_hash)
            ->update(['signature_request' => json_encode($request, JSON_THROW_ON_ERROR)]);
        if ($written !== 1) {
            throw new Rejection('already_decided', 'Už vyřízeno.');
        }
        $context->record(ProposalSignatureRequested::class, $proposal->id, ['requested_by' => $request['requested_by']]);
    }
}
