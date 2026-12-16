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
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Page\PortalPage;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Odkazy do portálu (ADR 0005, 0047). Token je 32 bajtů z CSPRNG v base64url a existuje jen v URL,
 * kterou dostane příjemce: server drží jeho SHA-256, takže z databáze, záznamu příkazu ani logu
 * událostí odkaz nikdo nesloží a vydaný token nejde ukázat znovu (vydá se nový odkaz).
 *
 * Odkaz zakázky platí, dokud ho nikdo neodvolal, příjemce je dál zákazníkem nebo kontaktní osobou zakázky
 * a zakázka neskončila před víc než {@see self::VALID_DAYS_AFTER_JOB_END} dny; odkaz na člověka, dokud ho nikdo
 * neodvolal ({@see PortalLink::stillValid()}). Neplatný a neznámý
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

    /**
     * Vydá odkaz zakázky `$jobId` pro jejího zákazníka nebo kontaktní osobu, nebo s `$jobId` `null` odkaz na člověka
     * `$personId` bez zakázky (#1907, dodatek ADR 0047), jehož token se odvodí z ID odkazu klíčem odkazů
     * ({@see DerivedLinkTokens}; #277), a vrátí ID odkazu. Pro zprávu, která odkaz nese jako záznam
     * a adresu složí až při odeslání ({@see self::messageUrl()}): token není v návratové hodnotě, databázi ani záznamu
     * příkazu, server drží jen jeho otisk jako u náhodného odkazu. ID odkazu je z firmy a klíče `$idempotencyKey`,
     * takže opakování i souběh pod týmž klíčem mají týž vstup a vrátí týž odkaz, i po odmítnutí. Má-li člověk platný
     * odkaz na sebe, vrátí se jeho ID a nový nevznikne ({@see PortalLink::liveTwin()}).
     *
     * @throws Rejection akce odmítla (třída rizika, člověk mimo zakázku, sloučený člověk)
     */
    public function issueLinked(Actor $actor, ?string $jobId, string $personId, string $idempotencyKey): string
    {
        $linkId = Uuid::uuid5(Uuid::NAMESPACE_URL, "remeslobot:portal-link:{$actor->companyId}:{$idempotencyKey}")->toString();
        $result = $this->actions->run($actor, new IssuePortalLink($linkId, $jobId, $personId, self::hash(DerivedLinkTokens::current($linkId))), $idempotencyKey);
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode($result->outcome->value), $result->reason ?? 'Odkaz do portálu se nepodařilo vydat.', $result->data);
        }

        return is_string($result->data['link_id'] ?? null) ? $result->data['link_id'] : $linkId;
    }

    /**
     * Adresa odkazu `$linkId` vydaného {@see self::issueLinked()} pro zprávu místnosti `$roomId` firmy `$companyId`,
     * nebo `null`, když by zákazník dostal mrtvý nebo cizí odkaz: odkaz neplatí nebo ho nesloží žádný platný klíč
     * ({@see self::url()}), nebo patří jinému člověku než zákazníkovi místnosti. Skládá ji jen odeslání zprávy
     * a výloha; nezapisuje se.
     */
    public function messageUrl(string $companyId, string $linkId, string $roomId): ?string
    {
        return $this->composed($companyId, $linkId, fn (PortalLink $link): bool => RoomCustomer::roomIdOfPerson($link->person_id) === $roomId);
    }

    /**
     * Adresa odkazu `$linkId` vydaného {@see self::issueLinked()} ve firmě `$companyId` bez ohledu na místnost (odkaz,
     * který řemeslník pošle zákazníkovi sám, #2047), nebo `null`: odkaz neplatí ({@see self::open()}: odvolaný, prošlý,
     * příjemce už k zakázce nepatří), patří jiné firmě, nebo ho nesloží žádný platný klíč (otisk z doby vydání).
     * Nezapisuje se.
     */
    public function url(string $companyId, string $linkId): ?string
    {
        return $this->composed($companyId, $linkId, fn (): bool => true);
    }

    /**
     * Adresa platného odkazu `$linkId` firmy `$companyId`, který projde `$deliverable`, jinak `null` (jedna definice
     * pro {@see self::messageUrl()} i {@see self::url()}).
     *
     * @param  Closure(PortalLink): bool  $deliverable
     */
    private function composed(string $companyId, string $linkId, Closure $deliverable): ?string
    {
        // Pod RLS firmy: odkaz jiné firmy tu není vidět.
        return CompanyContext::run($companyId, function () use ($linkId, $deliverable): ?string {
            foreach (DerivedLinkTokens::of($linkId) as $token) {
                $link = $this->valid(self::hash($token));
                if ($link !== null && $link->id === strtolower($linkId)) {
                    return $deliverable($link) ? route('portal.show', ['token' => $token]) : null;
                }
            }

            return null;
        });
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

        return CompanyContext::run($companyId, fn (): ?PortalLink => $this->valid($hash));
    }

    /** Platný odkaz s otiskem tokenu `$hash` ve firmě z kontextu volajícího ({@see self::open()}), nebo `null`. */
    private function valid(string $hash): ?PortalLink
    {
        $link = PortalLink::query()->where('token_hash', $hash)->whereNull('revoked_at')->first();
        // Hledání podle otisku tokenu, ne tokenu; porovnání v konstantním čase je pojistka navíc.
        $link = $link !== null && hash_equals($link->token_hash, $hash) ? $link : null;

        return $link !== null && $link->stillValid(fn (Job $job): bool => $this->jobStillOpen($job)) ? $link : null;
    }

    /** Co ukáže stránka portálu k tokenu z URL, nebo `null` pro neplatný odkaz ({@see open()}). */
    public function page(string $token): ?PortalPage
    {
        $link = $this->open($token);

        return $link === null ? null : PortalPage::of($link);
    }

    /**
     * Aktér „zákazník přes odkaz“ pro `Actions::run`: příjemce odkazu pod stropem s rozsahem
     * zákazníka a zakázky odkazu ({@see VerdictCeiling::onJob()}, {@see PortalLink::scope()}). Akci jiné
     * zakázky, i téhož zákazníka, a akci, která zakázku nedeklaruje, `Actions::run` odmítne
     * (`outside_ceiling_scope`); pravidla, ceník a data lidí odmítne třída rizika (`forbidden_for_customer`).
     * Odkaz na člověka zakázku nemá: strop nepustí žádnou akci zakázky ({@see VerdictCeiling::withoutJob()},
     * fail-closed), stránka kroky zakázky (termín, nabídka) nenabízí a kroky samy nic nenajdou (#1881). Zakázku odkazu berou stránky portálu z odkazu, nikdy ze
     * vstupu. Volá se v `CompanyContext::run` firmy odkazu.
     */
    public function actor(PortalLink $link): Actor
    {
        return Actor::customerLink($link->company_id, $link->person_id)->under($link->scope(VerdictCeiling::gate(Verdict::Execute, $link->customerId(), false)));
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
