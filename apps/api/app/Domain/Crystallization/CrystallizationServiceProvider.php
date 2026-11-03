<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Sentences\SentenceKinds;
use Illuminate\Support\ServiceProvider;

/** Krystalizace (ADR 0042): registr modulů druhů vět a stabilizátor slotů nad ním. */
final class CrystallizationServiceProvider extends ServiceProvider
{
    /** Moduly druhů vět se registrují pod tímto tagem. */
    public const string SENTENCE_KINDS = 'crystallization.sentence_kinds';

    public function register(): void
    {
        // TODO(#267): zaregistrovat pilotní moduly Invoice, Item a Appointment pod SENTENCE_KINDS.
        SentenceKinds::bind($this->app, self::SENTENCE_KINDS);
        $this->app->singleton(Stabilizer::class);
    }
}
