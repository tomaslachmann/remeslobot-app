<?php

namespace App\Domain\CustomerPortal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\Internal\Actions\IssuePortalLink;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Odkazy do portálu (ADR 0005, 0047). Token je 32 bajtů z CSPRNG v base64url a existuje jen v URL,
 * kterou dostane příjemce: server drží jeho SHA-256, takže z databáze, záznamu příkazu ani logu
 * událostí odkaz nikdo nesloží a vydaný token nejde ukázat znovu (vydá se nový odkaz).
 *
 * Odkaz platí, dokud ho nikdo neodvolal, příjemce je dál zákazníkem nebo kontaktní osobou zakázky
 * a zakázka neskončila před víc než {@see self::VALID_DAYS_AFTER_JOB_END} dny. Neplatný a neznámý
 * token se navenek neliší ({@see open()} vrací `null`).
 */
final readonly class PortalLinks
{
    /** Jak dlouho po konci zakázky odkaz ještě platí (doklady, reklamace). */
    public const int VALID_DAYS_AFTER_JOB_END = 90;

    /** Delší řetězec token není; neotiskuje se ani nehledá. */
    private const int MAX_TOKEN_LENGTH = 64;

    public function __construct(private Actions $actions, private JobStatusPolicy $jobs) {}

    /**
     * Vydá odkaz zakázky pro jejího zákazníka nebo kontaktní osobu a vrátí token do URL. Jinde než
     * v návratové hodnotě token není; volající ho jen vloží do odkazu a nezapisuje. Každé volání
     * je nový odkaz, starší platí dál. Bez idempotenčního klíče: přehrání by vrátilo token, jehož
     * otisk se neuložil.
     *
     * @throws Rejection akce odmítla (třída rizika, člověk mimo zakázku, sloučený člověk)
     */
    public function issue(Actor $actor, string $jobId, string $personId): string
    {
        $token = RandomToken::urlSafe();
        $result = $this->actions->run($actor, new IssuePortalLink((string) Str::uuid7(), $jobId, $personId, self::hash($token)));
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode($result->outcome->value), $result->reason ?? 'Odkaz do portálu se nepodařilo vydat.', $result->data);
        }

        return $token;
    }

    public function revoke(Actor $actor, string $linkId): Result
    {
        return $this->actions->run($actor, new RevokePortalLink($linkId));
    }

    /**
     * Platný odkaz k tokenu z URL, nebo `null` (neznámý, odvolaný, prošlý, příjemce už k zakázce
     * nepatří). Firmu najde úzká funkce jen podle otisku, odkaz i zakázka se čtou pod RLS firmy.
     */
    public function open(string $token): ?PortalLink
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }
        $hash = self::hash($token);
        $companyId = DB::scalar('select public.find_company_id_by_portal_token(?)', [$hash]);
        if (! is_string($companyId)) {
            return null;
        }

        return CompanyContext::run($companyId, function () use ($hash): ?PortalLink {
            $link = PortalLink::query()->where('token_hash', $hash)->whereNull('revoked_at')->first();
            $job = $link === null ? null : Job::query()->find($link->job_id);

            return $link !== null && $job !== null && $this->jobStillOpen($job) && PortalLink::isRecipient($job, $link->person_id) ? $link : null;
        });
    }

    /** Co ukáže stránka portálu k tokenu z URL, nebo `null` pro neplatný odkaz ({@see open()}). */
    public function page(string $token): ?PortalPage
    {
        $link = $this->open($token);

        return $link === null ? null : PortalPage::of($link);
    }

    /**
     * Aktér „zákazník přes odkaz“ pro `Actions::run`: příjemce odkazu pod stropem s rozsahem
     * zákazníka zakázky. Akci, která se týká jiného zákazníka, `Actions::run` odmítne
     * (`outside_ceiling_scope`); pravidla, ceník a data lidí odmítne třída rizika
     * (`forbidden_for_customer`). Zakázku odkazu drží stránky portálu: berou ji z odkazu, nikdy
     * ze vstupu. Volá se v `CompanyContext::run` firmy odkazu.
     *
     * TODO(#35): stránka bere zakázku a agregát jen z odkazu a strop zakázku nehlídá; kontaktní
     * osoba zakázky by přes `Actions::run` dosáhla na jinou zakázku téhož zákazníka.
     */
    public function actor(PortalLink $link): Actor
    {
        $customerId = JobCustomer::of($link->job_id);

        return Actor::customerLink($link->company_id, $link->person_id)->under(VerdictCeiling::gate(Verdict::Execute, $customerId, false));
    }

    /**
     * Zakázka běží, nebo skončila nedávno. Čas konce zakázka nemá: koncový stav se už nemění,
     * takže poslední změna zakázky je konec nebo něco po něm a lhůta se tím nanejvýš prodlouží.
     */
    private function jobStillOpen(Job $job): bool
    {
        return ! $this->jobs->isTerminal($job->status) || $job->updated_at?->gt(now()->subDays(self::VALID_DAYS_AFTER_JOB_END)) === true;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
