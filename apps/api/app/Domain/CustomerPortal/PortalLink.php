<?php

namespace App\Domain\CustomerPortal;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Odkaz do portálu (CONTEXT: Odkaz do portálu, ADR 0047): osobní odkaz pro jednoho příjemce. Patří jedné zakázce
 * (příjemce je její zákazník nebo kontaktní osoba), nebo bez zakázky přímo příjemci (#1881, ADR 0002: faktura na
 * člověka). Komu odkaz patří, rozhoduje jen tahle třída ({@see self::customerId()}, {@see self::stillValid()},
 * {@see self::scope()}, {@see self::issuedDocuments()}, {@see self::keepAssigned()}); kroky a stránka se větví jen
 * přes {@see self::withJob()}.
 * Token z URL tu není, jen jeho SHA-256, a ten model nevydává ven (`$hidden`).
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $job_id zakázka odkazu; `null` = odkaz na člověka
 * @property string $person_id
 * @property string $token_hash
 * @property Carbon|null $revoked_at
 */
final class PortalLink extends Model
{
    use BelongsToCompany, HasUuids;

    /** Zámek odkazů na člověka: vydání odkazu a přiřazení jeho dokladu k zakázce jdou za sebou (review #1928). */
    private const string PERSON_LOCK = 'portal_link_person';

    protected $table = 'portal_links';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['revoked_at' => 'immutable_datetime'];
    }

    /** Je člověk příjemcem odkazů zakázky: její zákazník, nebo její kontaktní osoba? */
    public static function isRecipient(Job $job, string $personId): bool
    {
        return $job->involves($personId);
    }

    /**
     * Jediné místo, kde se odkaz větví podle toho, komu patří: `$onJob` se zakázkou odkazu, u odkazu na člověka
     * (bez zakázky, #1881) `$withoutJob`. Kroky a stránka portálu jiné větvení nemají.
     *
     * @template T
     *
     * @param  Closure(string): T  $onJob
     * @param  Closure(): T  $withoutJob
     * @return T
     */
    public function withJob(Closure $onJob, Closure $withoutJob): mixed
    {
        return $this->job_id === null ? $withoutJob() : $onJob($this->job_id);
    }

    /** Zákazník odkazu: zákazník zakázky, u odkazu na člověka příjemce sám. Volá se v kontextu firmy. */
    public function customerId(): string
    {
        return $this->withJob(fn (string $jobId): string => JobCustomer::of($jobId), fn (): string => $this->person_id);
    }

    /**
     * Platí odkaz dál? Odkaz zakázky, dokud zakázka existuje, běží podle `$jobOpen` a příjemce k ní patří. Odkaz na
     * člověka, dokud ho nikdo neodvolá (rozhodnutí orchestrátora 11. 12. 2026, #1881); odvolání hlídá volající.
     * Volá se v kontextu firmy.
     *
     * @param  Closure(Job): bool  $jobOpen
     */
    public function stillValid(Closure $jobOpen): bool
    {
        return $this->withJob(function (string $jobId) use ($jobOpen): bool {
            $job = Job::query()->find($jobId);

            return $job !== null && $jobOpen($job) && self::isRecipient($job, $this->person_id);
        }, fn (): bool => true);
    }

    /**
     * Platný odkaz, který vydání tohoto (neuloženého) odkazu použije místo nového, nebo `null`. Odkaz na člověka je na
     * firmu jeden: neodvolaný odkaz na téhož člověka bez zakázky, nejstarší (rozhodnutí orchestrátora 11. 12. 2026, review
     * #1917; jinak by s každou fakturou přibyl další věčný odkaz na všechny jeho faktury). Odkaz zakázky se vydává vždy
     * nový. U odkazu na člověka bere zámek člověka do konce transakce, ať vydání nejde souběžně s
     * {@see self::keepAssigned()} (jinak by nový odkaz přiřazený doklad nenesl). Volá se v kontextu firmy v transakci.
     */
    public function liveTwin(): ?self
    {
        return $this->withJob(fn (): ?self => null, function (): ?self {
            self::lockPerson($this->person_id);

            return self::query()->whereNull('job_id')->where('person_id', $this->person_id)->whereNull('revoked_at')->oldest()->orderBy('id')->first();
        });
    }

    /**
     * Strop aktéra z odkazu: odkaz zakázky jen na svou zakázku ({@see VerdictCeiling::onJob()}), odkaz na člověka
     * nepustí žádnou akci zakázky ({@see VerdictCeiling::withoutJob()}, fail-closed, ADR 0047).
     */
    public function scope(VerdictCeiling $ceiling): VerdictCeiling
    {
        return $this->withJob(fn (string $jobId): VerdictCeiling => $ceiling->onJob($jobId), fn (): VerdictCeiling => $ceiling->withoutJob());
    }

    /**
     * Vystavené doklady, které stránka odkazu ukazuje, od nejstaršího: doklady zakázky odkazu, u odkazu na člověka
     * jeho doklady bez zakázky (#1881) a doklady, které ukazoval před přiřazením k zakázce ({@see self::keepAssigned()},
     * #1918); jiné doklady té zakázky ne. Při sloučení lidí přejdou odkaz i doklady na výsledného (#1882). Volá se
     * v kontextu firmy.
     *
     * @return list<Document>
     */
    public function issuedDocuments(): array
    {
        return $this->withJob(fn (string $jobId): array => DocumentBilling::issuedForJobs([$jobId]), fn (): array => DocumentBilling::issuedForPerson($this->person_id, $this->keptDocuments()));
    }

    /**
     * Doklady `$documentIds` člověka `$personId` se právě přiřazují k zakázce: každý jeho neodvolaný odkaz na člověka si
     * je zapamatuje a ukazuje je dál, i PDF a „otevřel“ (#1918, zakladatel 11. 12. 2026: „Odkaz ji ukazuje dál
     * (Doporučeno)“). Odkaz vydaný až po přiřazení je neukáže, ten doklad nikdy nenesl. Volá se uvnitř akce přiřazení.
     *
     * @param  list<string>  $documentIds
     */
    public static function keepAssigned(string $personId, array $documentIds): void
    {
        self::lockPerson($personId);
        $links = self::query()->whereNull('job_id')->where('person_id', $personId)->whereNull('revoked_at')->get(['id', 'company_id']);
        $rows = [];
        foreach ($links as $link) {
            foreach ($documentIds as $documentId) {
                $rows[] = ['id' => (string) Str::uuid7(), 'company_id' => $link->company_id, 'portal_link_id' => $link->id, 'document_id' => $documentId, 'created_at' => now()];
            }
        }
        DB::table('portal_link_documents')->insert($rows);
    }

    /**
     * Doklady, které si odkaz zapamatoval při přiřazení k zakázce ({@see self::keepAssigned()}), a opravné doklady
     * k nim, i vystavené až po přiřazení (rozhodnutí orchestrátora 11. 12. 2026, review #1928: zbytek k úhradě
     * faktury je počítá, tak je zákazník musí vidět); jiné doklady zakázky ne. Jen dokud je příjemce dál zákazníkem
     * té zakázky: změna zákazníka zakázky je z odkazu vezme (fail-closed).
     *
     * @return Builder<Document>
     */
    private function keptDocuments(): Builder
    {
        $kept = DB::table('portal_link_documents')->where('portal_link_id', $this->id)->select('document_id');

        return CustomerDocuments::of(Document::query()->where(fn (Builder $documents) => $documents
            ->whereIn('id', $kept)->orWhereIn('original_document_id', $kept)), $this->person_id);
    }

    /** Zámek odkazů na člověka `$personId` do konce transakce ({@see self::PERSON_LOCK}). */
    private static function lockPerson(string $personId): void
    {
        TransactionLock::acquire(self::PERSON_LOCK, CompanyContext::active().':'.strtolower($personId));
    }
}
