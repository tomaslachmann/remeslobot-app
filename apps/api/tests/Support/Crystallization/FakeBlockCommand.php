<?php

namespace Tests\Support\Crystallization;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use RuntimeException;
use Tests\Support\Actions\ReturnData;

/**
 * Odložený příkaz testovacího druhu věty ({@see FakeSentenceKind}), registrovaný jen v testu:
 * vezme jakýkoli vstup z hotového bloku a po souhlasu si zapamatuje, s čím se provedl.
 * S {@see self::$failOn} vyhodí výjimku to ověření vstupu v pořadí (od 1), které je v něm (pád
 * požadavku při založení návrhu).
 */
final class FakeBlockCommand implements DeferredCommand
{
    public const string NAME = 'fake_block';

    /** @var list<array<string, mixed>> vstupy provedených příkazů */
    public static array $executed = [];

    public static ?int $failOn = null;

    private static int $validated = 0;

    public static function reset(): void
    {
        self::$executed = [];
        self::$failOn = null;
        self::$validated = 0;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        if (++self::$validated === self::$failOn) {
            throw new RuntimeException('Založení návrhu spadlo.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        self::$executed[] = $command->input;

        return app(Actions::class)->run($actor, new ReturnData, $command->idempotencyKey);
    }
}
