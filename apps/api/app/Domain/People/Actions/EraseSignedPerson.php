<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\ApprovedCommand;

/**
 * Výmaz člověka ze schválené karty (#1568): nejde vrátit, proto se bez platného podpisu zařízení neprovede ani tady, nejen
 * při odpovědi na kartu (ADR 0033; zařízení odhlášené mezi souhlasem a provedením výmaz zastaví). Podepsaná je zpráva
 * souhlasu s kartou, takže souhlas nejde přenést na jiného člověka ani jinou kartu. Maže {@see ErasePerson}; ta zůstává
 * bez podpisu pro opakování po obnově ze zálohy, které spouští systém.
 *
 * Zpráva souhlasu ve vstupu nese jen ID, rozhodnutí a otisk karty, stejně jako návrh, kterému po výmazu zůstanou.
 */
final readonly class EraseSignedPerson implements AlwaysConfirm, ConcernsCustomer, CustomerNever, RequiresSignature, WithoutArea
{
    private function __construct(public ErasePerson $erasure, public string $approvedMessage) {}

    /** Zprávu souhlasu dá schválená karta; zvenku ji předat nejde. */
    public static function fromApproved(ApprovedCommand $command, ErasePerson $erasure): self
    {
        return new self($erasure, $command->signedMessage());
    }

    public function customerId(): string
    {
        return $this->erasure->customerId();
    }

    public function handle(ActionContext $context): array
    {
        return $this->erasure->handle($context);
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
