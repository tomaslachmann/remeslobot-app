<?php

namespace App\Domain\Proposals\PersonErasure\References\Documents;

use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doklady člověka (jeho zakázek i vystavené přímo jemu) a platby k nim: karty platby, dobropisu a znovuposlání dokladu
 * nesou `document_id`, storno platby `payment_id`. Doklady samy výmaz nemění (účetní doklad zůstává, ADR 0040).
 */
final readonly class DocumentReference implements CardReference
{
    public function name(): string
    {
        return 'document';
    }

    public function idsOfPersons(array $personIds): array
    {
        $documents = Document::query()->where(fn (Builder $theirs) => $theirs->whereIn('person_id', $personIds)
            ->orWhereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id')))->orderBy('id')->pluck('id')->all();
        $payments = DB::table('payment_allocations')->whereIn('document_id', $documents)->orderBy('payment_id')->distinct()->pluck('payment_id')->all();

        /** @var list<string> */
        return [...$documents, ...$payments];
    }
}
