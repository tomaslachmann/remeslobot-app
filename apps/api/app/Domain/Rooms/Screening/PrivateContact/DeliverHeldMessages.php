<?php

namespace App\Domain\Rooms\Screening\PrivateContact;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Person;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Doručí zprávy zadržené z čísel člověka, o kterém řemeslník řekl, že je to zákazník (#238): v pořadí, jak přišly, běžným
 * příjmem ({@see Inbox::receive()}), takže rozhovor, karanténa i tah běží jako u každé jiné zprávy. Pak je smaže. Opakování
 * nic nezdvojí: příjem zprávu pozná podle ID poskytovatele. Fronta nese jen ID, ne číslo ani text.
 */
final class DeliverHeldMessages implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public string $companyId, public string $personId) {}

    public function handle(Inbox $inbox, Actions $actions): void
    {
        /** @var list<object{phone: string, channel: string, provider: string, provider_message_id: string, body: string, conversation_key: string|null}> $held */
        $held = CompanyContext::run($this->companyId, function (): array {
            $person = Person::query()->find($this->personId);

            return $person === null ? [] : Contacts::held()->whereIn('phone', Contacts::numbers($person))->get()->all();
        });
        foreach ($held as $message) {
            $received = $inbox->receive($this->companyId, new IncomingMessage(
                $message->channel, $message->provider, $message->provider_message_id, $message->body,
                senderAddress: $message->phone, conversationKey: $message->conversation_key,
            ));
            if ($received->rejected !== null) {
                throw new RuntimeException("Zadrženou zprávu nejde doručit: {$received->rejected}.");
            }
        }
        foreach (array_unique(array_column($held, 'phone')) as $phone) {
            $actions->run(Actor::system($this->companyId), new ForgetHeldMessages($phone));
        }
    }

    /** Zprávy zůstanou zadržené; log nese jen ID. */
    public function failed(?Throwable $exception = null): void
    {
        Log::critical('Zadržené zprávy nového zákazníka se nepodařilo doručit do rozhovoru.', ['company_id' => $this->companyId, 'person_id' => $this->personId]);
    }
}
