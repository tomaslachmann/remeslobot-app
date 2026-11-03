<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Internal\EventConsumerBlocks\ActionBlockedWriter;
use App\Domain\Actions\Internal\RejectAllSignatures;
use App\Domain\Events\BlockedWriter;
use App\Domain\Events\EventLog;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class ActionsServiceProvider extends ServiceProvider
{
    /**
     * Pevné hranice se registrují pod tímto tagem.
     */
    public const HARD_LIMITS = 'actions.hard_limits';

    public function register(): void
    {
        $this->app->bind(BlockedWriter::class, ActionBlockedWriter::class);
        $this->app->bind(SignatureVerifier::class, RejectAllSignatures::class);

        $this->app->bind(Actions::class, function (Application $app): Actions {
            /** @var iterable<HardLimit> $hardLimits */
            $hardLimits = $app->tagged(self::HARD_LIMITS);

            return new Actions($hardLimits, $app->make(SignatureVerifier::class), $app->make(EventLog::class));
        });
    }
}
