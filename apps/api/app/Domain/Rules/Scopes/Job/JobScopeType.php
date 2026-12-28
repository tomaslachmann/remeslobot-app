<?php

namespace App\Domain\Rules\Scopes\Job;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\MayBeConcerned;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\ScopeType;
use Illuminate\Support\Str;

/** Jedna zakázka: nejkonkrétnější rozsah. `scope_id` je ID zakázky; zakázka jiné firmy je 404. */
final readonly class JobScopeType implements ErasedWithPerson, MayBeConcerned, ScopeType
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
    public function resolve(string $id): ?Resolved
    {
        $job = Str::isUuid($id) ? Job::query()->find($id) : null;

        return $job === null ? null : new Resolved([new EntityRef(PersonScopeType::NAME, $job->customer_person_id)], true);
    }

    /** Otevřené zakázky lidí, do jejichž rozsahu cíl patří: uzavřené zakázky se zpráva bez určené zakázky netýká. */
    public function concerning(array $scopeIds, RuleTarget $target): array
    {
        return JobCustomer::openAmong($scopeIds, $target->scopesOf(PersonScopeType::NAME));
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
