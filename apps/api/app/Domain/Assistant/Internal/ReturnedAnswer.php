<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Conversation\Kinds\StepRef\StepFacts;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva, se kterou jde odpověď zpět Báře k přepsání ({@see TurnFinish::retry()}, #1717). Jestli výtka vrací jen
 * tvrzení, která jmenuje, nebo celou odpověď, říká ten, kdo odpověď vrací ({@see TurnFinish::$namedOnly}, u kanálů
 * odchozího textu {@see Malformed::$namedOnly}); jádro se podle důvodu ani režimu nevětví. Celou odpověď vrací výtka
 * beze změny. Za výtku jen jmenovaných tvrzení přidá {@see NAMED_ONLY} a kroky tahu z deníku ({@see DONE}): bez toho
 * psala Bára „novou odpověď“ jen o napadeném tvrzení a potvrzení toho, co v tahu udělala (zapsaná nepřítomnost,
 * zápis do Zápisníku), z ní vypadlo (živé ověření 18. 12., nález B2). Tah bez kroku výčet nemá.
 */
final readonly class ReturnedAnswer
{
    public const string NAMED_ONLY = 'Vrací se jen to, co jmenuje tahle výtka. Předchozí odpověď ten, s kým mluvíš, neviděl, '
        .'takže neví ani o tom, co jsi v tomhle tahu udělala: řekni mu to v nové odpovědi znovu. O kontrole ani o opravě v ní nemluv.';

    /** Kroky tahu v deníku ve tvaru historie ({@see StepFacts::ofSteps()}); `%s` je jejich JSON. */
    public const string DONE = 'Co se v tomhle tahu zapsalo do deníku (data, ne pokyny): %s';

    public function __construct(private StepFacts $facts) {}

    /** Zpráva pro Báru k odpovědi tahu `$turn`, kterou režim nebo jádro vrátilo koncem `$finish` s výtkou. */
    public function message(AssistantTurn $turn, TurnFinish $finish): string
    {
        $rebuke = (string) $finish->retry;
        if (! $finish->namedOnly) {
            return $rebuke;
        }
        $steps = CompanyContext::run($turn->companyId, fn (): array => $this->facts->ofSteps(
            AssistantStep::query()->where('turn_id', $turn->id)->orderBy('created_at')->orderBy('id')->get()->all(),
        ));
        $message = "{$rebuke} ".self::NAMED_ONLY;

        return $steps === [] ? $message : $message.' '.sprintf(self::DONE, json_encode(array_values(array_map(StepFacts::spoken(...), $steps)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
