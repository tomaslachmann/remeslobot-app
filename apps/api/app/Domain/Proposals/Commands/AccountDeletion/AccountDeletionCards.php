<?php

namespace App\Domain\Proposals\Commands\AccountDeletion;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\DeleteAccount\DeleteAccountCommand;
use App\Domain\Proposals\Commands\RestoreAccount\RestoreAccountCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Karta o smazání účtu v rozhovoru řemeslníka (#323). Jedno místo pro Báru, obrazovku Účet, čekání na export i přihlášení
 * v ochranné lhůtě: která karta k účtu teď patří ({@see self::card()}) a jestli nejdřív doběhne export dat
 * ({@see self::waitsForExport()}). Stejná karta nečeká dvakrát.
 */
final readonly class AccountDeletionCards
{
    public function __construct(private Actions $actions, private Proposals $proposals, private DeferredCommands $commands) {}

    /**
     * „Obnovit účet?“ u účtu ke smazání, jinak „Smazat účet?“: příkaz a text karty. Ve firmě z kontextu.
     *
     * @return array{CommandCall, string}
     *
     * @throws Rejection lhůta na obnovení skončila
     */
    public function card(string $userId): array
    {
        $deletion = AccountDeletion::of($userId);
        $call = $deletion === null ? new CommandCall(DeleteAccountCommand::NAME, []) : new CommandCall(RestoreAccountCommand::NAME, RestoreAccountCommand::input($deletion));
        $command = $this->commands->get($call->name);
        $command->validate($call->input, new SubjectRef(ConversationSubject::NAME, $userId));
        $text = $command instanceof ComposesText ? $command->text($call->input) : null;

        return [$call, $text ?? throw new LogicException("Příkaz {$call->name} nesložil text karty.")];
    }

    /**
     * Čeká karta „Smazat účet?“ na export dat firmy? Běžící export se vždy nechá doběhnout, ať o něj řemeslník odhlášením
     * nepřijde; s `$wanted` se spustí, když hotový ke stažení není. Kartu pak založí {@see RaiseCardAfterExport}. U účtu,
     * který už ke smazání je, se na nic nečeká.
     *
     * @param  string  $key  klíč idempotence volání
     *
     * @throws Rejection export spustit nešlo
     */
    public function waitsForExport(Actor $actor, string $companyId, string $userId, bool $wanted, string $key): bool
    {
        if (AccountDeletion::of($userId) !== null) {
            return false;
        }
        $export = CompanyContext::run($companyId, fn (): ?CompanyExport => CompanyExport::newest());
        if ($export?->running() !== true) {
            if (! $wanted || $export?->downloadable() === true) {
                return false;
            }
            $started = $this->actions->run($actor, new StartExport, $key.':export');
            if (! $started->ok()) {
                throw new Rejection($started->rejectionCode('export_not_started'), (string) $started->reason);
            }
            $export = CompanyContext::run($companyId, fn (): ?CompanyExport => CompanyExport::newest()) ?? throw new LogicException('Spuštěný export zmizel.');
        }
        RaiseCardAfterExport::dispatch($companyId, $userId, $export->id)->afterCommit();

        return true;
    }

    /**
     * Založí kartu, která k účtu teď patří, a vrátí její ID; když stejná už čeká, vrátí ID té.
     *
     * @throws Rejection lhůta na obnovení skončila
     */
    public function raise(string $companyId, string $userId, string $key): string
    {
        [$command, $text, $waiting] = CompanyContext::run($companyId, function () use ($userId): array {
            [$command, $text] = $this->card($userId);

            return [$command, $text, PendingApprovals::ofCommand(new SubjectRef(ConversationSubject::NAME, $userId), $command->name, array_map(fn (mixed $value): array => [is_string($value) ? $value : ''], $command->input))->first()];
        });
        if ($waiting !== null) {
            return $waiting->id;
        }

        return RaisedProposal::require($this->proposals->raise(
            Actor::assistantFor($companyId, $userId), new RaiseProposal(ApprovalType::NAME, ConversationSubject::NAME, $userId, ApprovalPayload::of($text, $command), $key),
        ), 'Kartu o smazání účtu');
    }
}
