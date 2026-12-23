<?php

namespace App\Domain\Rooms\HeldMessages;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Contacts;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Doručí zprávy zadržené z čísla, u kterého už firma ví, čí je (#238, {@see HeldNumberKnown}): od nejstarší, běžným
 * příjmem ({@see Inbox::receive()}), takže rozhovor, karanténa i tah běží jako u každé jiné zprávy. Smaže je, až když jsou
 * v rozhovoru všechny. Opakování nic nezdvojí: příjem zprávu pozná podle ID poskytovatele. Fronta nese jen ID jedné ze
 * zadržených zpráv, ne číslo ani text.
 */
final class DeliverHeldMessages implements ShouldQueue
{
    use Queueable;

    /** Za jak dlouho po vyčerpání pokusů začne nová řada (s). */
    private const int RETRY_LATER = 3600;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public string $companyId, public string $heldId) {}

    public function handle(Inbox $inbox, Actions $actions): void
    {
        HeldMessageFailed::guard(function () use ($inbox, $actions): void {
            $held = CompanyContext::run($this->companyId, fn (): array => Contacts::heldWith($this->heldId));
            foreach ($held as $message) {
                $received = $inbox->receive($this->companyId, new IncomingMessage(
                    $message->channel, $message->provider, $message->provider_message_id, $message->body,
                    senderAddress: $message->phone, conversationKey: $message->conversation_key,
                ));
                if ($received->messageId === null) {
                    // Vyřazená filtrem i odmítnutá zpráva v rozhovoru není: smazáním by zmizela beze stopy.
                    throw new RuntimeException('Zadrženou zprávu nejde doručit: '.($received->rejected ?? $received->excludedBy).'.');
                }
            }
            if ($held !== []) {
                $actions->run(Actor::system($this->companyId), new ForgetHeldMessages($held[0]->phone));
            }
        });
    }

    /** Zprávy zůstanou zadržené a zkusí se znovu později, ať zákazník nezmizí po delším výpadku; log nese jen ID. */
    public function failed(?Throwable $exception = null): void
    {
        Log::critical('Zadržené zprávy zákazníka se nepodařilo doručit do rozhovoru, zkusí se znovu.', ['company_id' => $this->companyId, 'held_id' => $this->heldId]);
        dispatch((new self($this->companyId, $this->heldId))->delay(self::RETRY_LATER));
    }
}
