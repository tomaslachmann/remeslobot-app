<?php

namespace App\Domain\Assistant\Tools\JobDocuments;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Jobs\Job;

/**
 * Vystavený doklad zakázky z volání nástroje řemeslníka: zakázka z `job_id` ve firmě tahu a z kandidátů ten s číslem
 * `document_number`, nebo jediný, když číslo chybí. Sdílí ho zápis platby a dobropis (review #1441 S1). Které doklady
 * jsou kandidáti (k úhradě, faktury) a co z toho říct modelu, rozhoduje nástroj. Volá se ve firmě tahu.
 */
final class JobDocumentChoice
{
    /** ID zakázky z `job_id`, když ve firmě tahu je; jinak `null`. */
    public static function job(ToolCall $call): ?string
    {
        $jobId = JobPerson::jobId($call);

        return $jobId !== null && Job::query()->whereKey($jobId)->exists() ? $jobId : null;
    }

    /**
     * Vystavené doklady zakázky v pořadí vystavení, jen typu `$type`, když je dán.
     *
     * @return list<Document>
     */
    public static function issued(string $jobId, ?string $type = null): array
    {
        $query = Document::query()->where('job_id', $jobId)->where('state', Document::ISSUED);
        if ($type !== null) {
            $query->where('doc_type', $type);
        }

        return array_values($query->orderBy('issued_at')->orderBy('number')->get()->all());
    }

    /**
     * Z kandidátů doklad s číslem `$number`, nebo jediný kandidát, když číslo chybí; jinak `null`. Bez čísla se pak
     * nástroj zeptá, který doklad; s číslem, které mezi kandidáty není ({@see named()}), řekne, že takový není.
     *
     * @param  list<Document>  $candidates
     */
    public static function pick(array $candidates, mixed $number): ?Document
    {
        if (! self::named($number)) {
            return count($candidates) === 1 ? $candidates[0] : null;
        }
        foreach ($candidates as $document) {
            if (IssuedPayment::of($document)->documentNumber === $number) {
                return $document;
            }
        }

        return null;
    }

    /** Poslal model číslo dokladu? */
    public static function named(mixed $number): bool
    {
        return $number !== null && $number !== '';
    }
}
