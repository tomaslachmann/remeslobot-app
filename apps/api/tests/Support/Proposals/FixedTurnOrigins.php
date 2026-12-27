<?php

namespace Tests\Support\Proposals;

use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;

/**
 * Tah návrhu v testu: každému tahu dovolí zadaný původ a každý je, nebo není tah rozhovoru se
 * zákazníkem (návrhy v testu nemají skutečný tah).
 */
final readonly class FixedTurnOrigins implements TurnOrigins
{
    public function __construct(private ?InitiatedBy $origin, private bool $customer = false) {}

    /**
     * Doménové singletony se zapomenou a sestaví znovu s touto implementací: start aplikace je
     * mohl sestavit s původní (kontrola katalogu nástrojů sestaví nástroje i s jejich závislostmi,
     * třeba `TurnTools` → … → `DeferredCommands` → `CustomerReplyCommand`). Bez výčtu, takže další
     * singleton na cestě k `TurnOrigins` test nerozbije (review #379 L3). Testovací náhrady
     * (`app()->instance()` s třídou mimo `App\`) zůstanou.
     */
    public static function allow(?InitiatedBy $origin, bool $customer = false): void
    {
        $app = app();
        $app->instance(TurnOrigins::class, new self($origin, $customer));

        foreach (array_keys($app->getBindings()) as $abstract) {
            $domainSingleton = $abstract !== TurnOrigins::class && str_starts_with($abstract, 'App\\Domain\\') && $app->isShared($abstract) && $app->resolved($abstract);
            if ($domainSingleton && str_starts_with($app->make($abstract)::class, 'App\\')) {
                $app->forgetInstance($abstract);
            }
        }
    }

    public function allowed(string $turnId): ?InitiatedBy
    {
        return $this->origin;
    }

    public function fromCustomer(string $turnId): bool
    {
        return $this->customer;
    }

    public function customersAmong(array $turnIds): array
    {
        return $this->customer ? array_map(strtolower(...), $turnIds) : [];
    }

    public function fromThinking(string $turnId): bool
    {
        return false;
    }

    public function thinkingAmong(array $turnIds): array
    {
        return [];
    }

    public function conversationOwner(string $turnId): ?string
    {
        return null;
    }

    public function jobOf(string $turnId): ?string
    {
        return null;
    }

    public function outcomeGoesToDecider(string $turnId): bool
    {
        return false;
    }
}
