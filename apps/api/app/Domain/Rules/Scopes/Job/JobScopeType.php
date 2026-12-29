<?php

namespace App\Domain\Rules\Scopes\Job;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\MayBeConcerned;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\ScopeType;
use Illuminate\Support\Str;

/** Jedna zakázka: nejkonkrétnější rozsah. `scope_id` je ID zakázky; zakázka jiné firmy je 404. */
final readonly class JobScopeType implements ErasedWithPerson, MayBeConcerned, ScopeType
{
    public function name(): string
    {
        return Job::ENTITY;
    }

    public function specificity(): int
    {
        return 4;
    }

    /**
     * K zakázce vymazaného zákazníka dohoda nevznikne (`person_erased`, #296): věta by ho mohla znovu jmenovat. Zámek
     * zákazníka i zakázky drží do konce transakce zápisu dohody, takže souběžný výmaz i převod na jiného zákazníka počká.
     */
    public function scopeId(?string $scopeId, string $companyId): string
    {
        return JobCustomer::shareForText((string) $scopeId)->id;
    }

    /** Zakázky, jejichž zákazníkem je vymazávaný člověk (zakladatel 22. 12. 2026: „Smazat a pohlídat (Doporučeno)“). */
    public function erasedScopeIds(array $personIds): array
    {
        /** @var list<string> $ids */
        $ids = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    /** Zakázka patří ke svému zákazníkovi. */
    public function resolve(array $ids): array
    {
        $resolved = [];
        foreach (Job::query()->whereIn('id', array_filter($ids, Str::isUuid(...)))->get(['id', 'customer_person_id']) as $job) {
            $resolved[$job->id] = new Resolved([new EntityRef(Person::ENTITY, $job->customer_person_id)], true);
        }

        return $resolved;
    }

    /** Otevřené zakázky lidí, do jejichž rozsahu cíl patří: uzavřené zakázky se zpráva bez určené zakázky netýká. */
    public function concerning(array $scopeIds, RuleTarget $target): array
    {
        return JobCustomer::openAmong($scopeIds, $target->scopesOf(Person::ENTITY));
    }

    /** Název zakázky a jméno jejího zákazníka. */
    public function label(string $scopeId): string
    {
        $job = Job::query()->with('customer.identifiers')->findOrFail($scopeId);
        $customer = $job->customer?->shownName();

        return "zakázka „{$job->title}“".($customer === null ? '' : " ({$customer})");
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
