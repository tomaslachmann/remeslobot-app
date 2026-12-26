<?php

namespace App\Domain\Dictation\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\Dictation\Actions\AnswerQuestion;
use App\Domain\Dictation\Actions\AppendSegments;
use App\Domain\Dictation\Actions\FinishDictation;
use App\Domain\Dictation\Actions\RecordWindow;
use App\Domain\Dictation\Dictation;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro diktáty (#1570, ADR 0040): ze vstupů příkazů diktátu, který nese jeho ID, zmizí text segmentů,
 * blok, opravy, otázky a odpovědi. Diktát jeho ID nese, když ho má blok, otevřená oprava nebo otázka (komu, zakázka
 * člověka, nabídnutá možnost); text se nečte (ADR 0041). Diktát, který člověka jen jmenoval slovy, se nepozná a zůstane.
 *
 * TODO(#1570): text uložený u diktátu (`dictations`, `dictation_windows`, `dictation_segments`) a vstupy diktátů bez ID
 * člověka výmaz zatím nechává; jestli je mazat za celou firmu, čeká na rozhodnutí. Režim diktátu má zaniknout (#1555).
 */
final readonly class DictationsErasureStep implements ErasureStep
{
    /** @var list<class-string<PersonalInput>> */
    private const array COMMANDS = [AppendSegments::class, RecordWindow::class, FinishDictation::class, AnswerQuestion::class];

    /** Diktát, jehož blok, opravy nebo otázky mají kdekoli uvnitř `person_id` některého z lidí. */
    private const string NAMES_PERSON = "exists (select 1 from jsonb_path_query(jsonb_build_array(block, corrections, questions), '$.**.person_id') as named(id)
        where lower(named.id #>> '{}') = any(cast(? as text[])))";

    public function name(): string
    {
        return 'dictations';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        // Zámek řádku drží i zápis do diktátu: souběžný doběhne a jeho vstup se rediguje taky.
        /** @var list<string> $dictationIds */
        $dictationIds = Dictation::query()->whereRaw(self::NAMES_PERSON, ['{'.implode(',', array_map(strtolower(...), $personIds)).'}'])
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
        foreach (self::COMMANDS as $command) {
            InvocationInput::redact($context, $command, ['dictationId' => $dictationIds]);
        }
    }
}
