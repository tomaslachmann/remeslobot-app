<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Rules\Kinds\RequiresSignedConsent;

/**
 * Dohoda ze schválené karty, kterou podepsalo zařízení řemeslníka (#1617): povolení peněz ({@see RequiresSignedConsent}).
 * Bez platného podpisu se neprovede a povolení oblasti podpis nenahradí (akce nenese `GrantReplacesSignature`): parťák
 * si vlastní samostatnost nerozšíří. Podepsaná je zpráva souhlasu s kartou, tedy jednorázový návrh, takže týž podpis
 * nejde použít podruhé ani na jinou dohodu. Zápis je týž jako {@see AgreeRule}, u karty s víc dohodami {@see AgreeRules}, ověřený podpis mu jde v kontextu.
 */
final readonly class AgreeSignedRule implements AlwaysConfirm, ConcernsCustomer, PersonalInput, RequiresSignature, WithoutArea
{
    private function __construct(public AgreeRule|AgreeRules $rule, public string $approvedMessage) {}

    public static function personalInput(): array
    {
        return ['rule', 'approvedMessage'];
    }

    /** Dohodu (nebo dohody jedné karty) složil modul příkazu ze vstupu téže karty, zprávu souhlasu dá karta; zvenku ji předat nejde. */
    public static function fromApproved(ApprovedCommand $command, AgreeRule|AgreeRules $rule): self
    {
        return new self($rule, $command->signedMessage());
    }

    public function customerId(): ?string
    {
        return $this->rule->customerId();
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return $this->rule->handle($context);
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
