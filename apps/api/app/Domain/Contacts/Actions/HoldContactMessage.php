<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Zadrží zprávu z čísla, které má člen jen v kontaktech telefonu (#238, zakladatel 23. 12. 2026): čeká mimo místnosti,
 * dokud řemeslník neřekne, jestli je to zákazník. Opakované doručení téže zprávy nic nepřidá (`held_id` je `null`).
 * Číslo a text drží jen řádek, který po odpovědi zmizí; vstup příkazu se proto hned vyprázdní.
 */
final readonly class HoldContactMessage implements Action, CustomerNever, ForgettableInput, FreeForUser
{
    /** @param  string  $phone  číslo odesílatele v E.164 */
    public function __construct(
        public string $phone,
        public string $channel,
        public string $provider,
        public string $providerMessageId,
        public string $body,
        public ?string $conversationKey,
    ) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new LogicException('Zprávu zadržuje jen příjem zpráv.');
        }
        Contacts::lock();
        $id = (string) Str::uuid7();
        $held = DB::table('contact_held_messages')->insertOrIgnore([
            'id' => $id,
            'company_id' => $context->companyId(),
            'phone' => $this->phone,
            'channel' => $this->channel,
            'provider' => $this->provider,
            'provider_message_id' => $this->providerMessageId,
            'body' => $this->body,
            'conversation_key' => $this->conversationKey,
        ]) > 0;
        InvocationInput::clear($context, $context->invocationId, self::class);

        return ['held_id' => $held ? $id : null];
    }
}
