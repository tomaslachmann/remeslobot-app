<?php

namespace App\Http\Controllers\Portal;

use App\Domain\Company\Company;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Jobs\Job;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Response;

/**
 * Portál zákazníka (CONTEXT: Portál, ADR 0047): stránka zakázky z osobního odkazu. Zakázku bere
 * jen z odkazu, nikdy ze vstupu. Neplatný odkaz (neznámý, odvolaný, prošlý, zkrácený) dá vždy
 * stejnou stránku s výzvou napsat řemeslníkovi a neřekne, proč neplatí.
 *
 * Token je v URL, proto žádná odpověď nesmí do cache, nepředává adresu dál (`Referrer-Policy`),
 * není k indexování a stránky nenačítají nic z cizích domén. Trasa běží bez skupiny `web`:
 * portál nemá relaci ani cookie, platnost odkazu se ověřuje při každém požadavku.
 */
final readonly class PortalController
{
    public function __construct(private PortalLinks $links) {}

    public function show(string $token): Response
    {
        $link = $this->links->open($token);
        if ($link === null) {
            return self::page('portal.invalid', [], 404);
        }
        $job = CompanyContext::run($link->company_id, fn () => self::job($link));
        $profile = $job === null ? null : PublicStorefront::find($job['slug']);
        if ($job === null || $profile === null) {
            return self::page('portal.invalid', [], 404);
        }

        return self::page('portal.page', ['profile' => $profile, 'slug' => $job['slug'], 'title' => $job['title']]);
    }

    /** @return array{slug: string, title: string}|null zakázka odkazu a adresa výlohy její firmy */
    private static function job(PortalLink $link): ?array
    {
        $job = Job::query()->find($link->job_id);
        $company = Company::query()->find($link->company_id);

        return $job === null || $company === null ? null : ['slug' => $company->slug, 'title' => $job->title];
    }

    /** @param  array<string, mixed>  $data */
    private static function page(string $view, array $data, int $status = 200): Response
    {
        return response()->view($view, $data, $status)->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
