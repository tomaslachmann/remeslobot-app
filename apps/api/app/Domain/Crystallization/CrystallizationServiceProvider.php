<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Sentences\Appointment\AppointmentSentence;
use App\Domain\Crystallization\Sentences\Invoice\InvoiceSentence;
use App\Domain\Crystallization\Sentences\Item\ItemSentence;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Values\AppointmentKind\AppointmentKindValue;
use App\Domain\Crystallization\Values\Clear\ClearValue;
use App\Domain\Crystallization\Values\Day\DayValue;
use App\Domain\Crystallization\Values\FreeItem\FreeItemValue;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Job\JobValue;
use App\Domain\Crystallization\Values\NewJob\NewJobValue;
use App\Domain\Crystallization\Values\NewPerson\NewPersonValue;
use App\Domain\Crystallization\Values\Number\NumberValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\Text\TextValue;
use App\Domain\Crystallization\Values\Time\TimeValue;
use App\Domain\Crystallization\Values\Unit\UnitValue;
use App\Domain\Crystallization\Values\ValueKinds;
use Illuminate\Support\ServiceProvider;

/**
 * Krystalizace (ADR 0042): registry druhů vět a druhů hodnot slotu, stabilizátor slotů nad nimi.
 * Pilot má tři druhy vět: faktura, položka, termín (rozhodnutí zakladatele 2. 11. 2026; položka
 * je dočasně položka ceníku, viz `ItemSentence`);
 * nabídka, zaměření s výměrou a zápisník přibudou po pilotu jako další moduly.
 */
final class CrystallizationServiceProvider extends ServiceProvider
{
    /** Moduly druhů vět se registrují pod tímto tagem. */
    public const string SENTENCE_KINDS = 'crystallization.sentence_kinds';

    /** Moduly druhů hodnot slotu se registrují pod tímto tagem. */
    public const string VALUE_KINDS = 'crystallization.value_kinds';

    public function register(): void
    {
        $this->app->tag([InvoiceSentence::class, ItemSentence::class, AppointmentSentence::class], self::SENTENCE_KINDS);
        $this->app->tag([
            PersonValue::class, NewPersonValue::class, ItemValue::class, FreeItemValue::class,
            NumberValue::class, UnitValue::class, PriceValue::class, TimeValue::class, DayValue::class,
            AppointmentKindValue::class, TextValue::class, ClearValue::class, JobValue::class, NewJobValue::class,
        ], self::VALUE_KINDS);

        SentenceKinds::bind($this->app, self::SENTENCE_KINDS);
        ValueKinds::bind($this->app, self::VALUE_KINDS);
        $this->app->singleton(Stabilizer::class);
    }
}
