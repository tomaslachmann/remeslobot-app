<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Domain\Proposals\Proposal;

/**
 * Výsledek schválené karty s přesuny víc termínů (#1611): které termíny dostaly nový čas a které se přeskočily a proč.
 * Přesuny a zprávy provedl {@see MoveAppointmentsCommand} akcemi termínů a odchozích zpráv; tenhle záznam je jen drží
 * pohromadě, aby je Bára po souhlasu řekla po pravdě. Jména zákazníků v něm nejsou, čtou se z termínů.
 */
final readonly class RecordAppointmentMoves implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /**
     * @param  list<array{appointment_id: string, starts_at: string}>  $moved  původní termín a začátek nabídnutého času
     * @param  list<array{appointment_id: string, reason: string}>  $skipped  důvod je stálá věta z kódu
     * @param  int|null  $messagesAtUnix  kdy zprávy odejdou, když v noci čekají na ráno
     */
    public function __construct(
        public string $proposalId,
        public array $moved,
        public array $skipped,
        public ?int $messagesAtUnix = null,
    ) {}

    /** Zákazník subjektu návrhu; karta v rozhovoru řemeslníka žádného jednoho nemá. */
    public function customerId(): ?string
    {
        return ProposalCustomer::of($this->proposalId);
    }

    public function handle(ActionContext $context): array
    {
        $proposal = LockedAggregate::find(Proposal::class, $this->proposalId);

        return ['proposal_id' => $proposal->id, 'moved' => $this->moved, 'skipped' => $this->skipped, 'messages_at_unix' => $this->messagesAtUnix];
    }
}
