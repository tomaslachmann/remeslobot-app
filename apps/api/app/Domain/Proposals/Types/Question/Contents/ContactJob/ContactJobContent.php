<?php

namespace App\Domain\Proposals\Types\Question\Contents\ContactJob;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ContactJob\ContactJobCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\OptionsOnly;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * Napsala kontaktní osoba souběžných zakázek víc zákazníků a neví se, které se zpráva týká (#137, zakladatel 30. 12. 2026:
 * „pokud jsou ty zakazky nejak soubezne, tak se zepta“). Možnosti jsou názvy zakázek a {@see self::NONE}; odpověď zprávy
 * přesune k zákazníkovi vybrané zakázky, nebo je nechá, kde jsou ({@see ContactJobCommand}). Jinou odpověď karta nebere
 * ({@see OptionsOnly}), ať zpráva nezůstane viset.
 *
 * - `text`: znění karty pro řemeslníka i se slovy kontaktní osoby;
 * - `question`: totéž bez jejích slov. Jen to dostane model ({@see self::payloadForModel()}) a oznámení na telefonu: zprávu
 *   smí model číst až po karanténě (ADR 0041) a karta na ni nečeká;
 * - `message_id`, `contact_person_id`, `jobs`: o které zprávě, osobě, zakázkách a zákaznících karta je. Podle nich ji najde
 *   výmaz kteréhokoli z nich.
 */
final readonly class ContactJobContent extends QuestionContentModule implements AnsweredBySentence, OptionsOnly, PayloadForModel
{
    public const string NAME = 'contact_job';

    public const string NONE = 'O nic z toho nejde';

    public function name(): string
    {
        return self::NAME;
    }

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'text' => PayloadSchema::TEXT,
            'question' => PayloadSchema::TEXT,
            'message_id' => PayloadSchema::ID,
            'contact_person_id' => PayloadSchema::ID,
            'jobs' => PayloadSchema::listOf(self::job()),
        ]);
    }

    /** @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false} */
    private static function job(): array
    {
        return PayloadSchema::object(['job_id' => PayloadSchema::ID, 'customer_id' => PayloadSchema::ID, 'label' => PayloadSchema::TEXT]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::text($payload, 'text', $code);
        PayloadFields::text($payload, 'question', $code);
        PayloadFields::id($payload, 'message_id', $code);
        PayloadFields::id($payload, 'contact_person_id', $code);
        $jobs = $payload['jobs'];
        if (! is_array($jobs) || ! array_is_list($jobs) || $jobs === []) {
            throw new Rejection($code, 'Otázka na zakázku potřebuje seznam zakázek.');
        }
        foreach ($jobs as $job) {
            /** @var array<string, mixed> $job */
            $job = is_array($job) ? $job : [];
            PayloadSchema::only($job, self::job(), $code);
            PayloadFields::id($job, 'job_id', $code);
            PayloadFields::id($job, 'customer_id', $code);
            PayloadFields::text($job, 'label', $code);
        }
        $options = $this->options($payload);
        if (count(array_unique($options)) !== count($options)) {
            throw new Rejection($code, 'Zakázky v otázce se musí lišit názvem.');
        }
    }

    public function options(array $payload): array
    {
        return [...array_keys(self::jobIds($payload)), self::NONE];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $option = $answer['option'] ?? null;

        return is_string($option) ? new CommandCall(ContactJobCommand::NAME, ['job_id' => self::jobIds($payload)[$option] ?? null]) : null;
    }

    /** Kartu zakládá příjem zprávy, řemeslník o ní z rozhovoru neví: přijde mu i na telefon. */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    public function spokenQuestion(array $payload): ?string
    {
        $question = $payload['question'] ?? null;

        return is_string($question) ? $question : null;
    }

    public function payloadForModel(array $payload): array
    {
        return array_diff_key($payload, ['text' => true]);
    }

    /**
     * Zakázky karty podle popisku tlačítka; vyprázdněná karta žádné nemá.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private static function jobIds(array $payload): array
    {
        /** @var list<array{job_id: string, customer_id: string, label: string}> $jobs validate() hlídá tvar */
        $jobs = $payload['jobs'] ?? [];

        return array_column($jobs, 'job_id', 'label');
    }
}
