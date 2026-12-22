<?php

namespace App\Domain\Rules\Scopes\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\ScopeType;

/** Jedna zakázka: nejkonkrétnější rozsah. `scope_id` je ID zakázky; zakázka jiné firmy je 404. */
final readonly class JobScopeType implements ErasedWithPerson, ScopeType
{
    public const string NAME = 'job';

    public function name(): string
    {
        return self::NAME;
    }

    public function specificity(): int
    {
        return 4;
    }

    /**
     * K zakázce vymazaného zákazníka dohoda nevznikne (`person_erased`, #296): věta by ho mohla znovu jmenovat. Zámek
     * zákazníka drží do konce transakce zápisu dohody, takže souběžný výmaz počká.
     */
    public function scopeId(?string $scopeId, string $companyId): string
    {
        JobCustomer::refuseErased((string) $scopeId);

        return AggregateLookup::find(Job::class, (string) $scopeId)->id;
    }

    /** Zakázky, jejichž zákazníkem je vymazávaný člověk (zakladatel 22. 12. 2026: „Smazat a pohlídat (Doporučeno)“). */
    public function erasedScopeIds(array $personIds): array
    {
        /** @var list<string> $ids */
        $ids = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return $target->jobId === $scopeId;
    }

    /** Název zakázky a jméno jejího zákazníka. */
    public function label(string $scopeId): string
    {
        $job = Job::query()->with('customer.identifiers')->findOrFail($scopeId);
        $customer = $job->customer?->shownName();

        return "zakázka „{$job->title}“".($customer === null ? '' : " ({$customer})");
    }

    public function customerId(?string $scopeId): ?string
    {
        return $scopeId === null ? null : AggregateLookup::find(Job::class, $scopeId)->customer_person_id;
    }

    public function countsMembers(): bool
    {
        return true;
    }

    /** Literál, ať dohody nezávisí na Šuplíku, který je bude číst (review #1265 kolo 2); musí sedět na `Drawer\Records\Jobs\JobsRecordKind::NAME` (hlídá ScopeLabelsTest). */
    public function recordKind(): string
    {
        return 'jobs';
    }

    public function guide(): string
    {
        return 'jedna zakázka, scope_id je její ID nebo adresa (jobs/…) z výsledku jiného nástroje.';
    }
}
