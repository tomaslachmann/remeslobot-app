<?php

namespace App\Domain\CustomerPortal\Handovers;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Page\PortalHandover;
use App\Domain\CustomerPortal\Pdf\PortalPdf;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Pdf\RenderedHandoverPdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Předávací protokoly v portálu (#1579): zákazník vidí jen podepsané protokoly zakázky svého odkazu, nikdy nepodepsaný
 * (koncept řemeslníka) ani protokol jiné zakázky, i téhož zákazníka, nebo jiné firmy. Odkaz na člověka (#1881)
 * zakázku nemá, takže protokol neukáže žádný. Zakázka i firma jsou jen z odkazu.
 *
 * PDF se za odkaz čte za systém firmy ({@see RenderedHandoverPdf}, `Files::read`), stejně jako PDF dokladu (#278);
 * který soubor smí zákazník dostat, hlídá tahle třída. Hádané ID protokolu jiné zakázky dá totéž co PDF, které ještě
 * není.
 */
final readonly class PortalHandovers implements PortalPdf
{
    public function __construct(private RenderedHandoverPdf $pdf) {}

    /**
     * Podepsané protokoly zakázky `$jobId` od nejstaršího podpisu s hotovým PDF. Volá se v kontextu firmy odkazu.
     *
     * @return list<PortalHandover>
     */
    public static function ofJob(string $jobId, Company $company): array
    {
        $protocols = self::signed($jobId);
        $ids = array_map(fn (HandoverProtocol $protocol): string => $protocol->id, $protocols);
        $rendered = $ids === [] ? [] : DB::table('handover_protocol_renders')->whereIn('protocol_id', $ids)->pluck('protocol_id')->all();

        return array_map(fn (HandoverProtocol $protocol) => PortalHandover::of($protocol, $company, in_array($protocol->id, $rendered, true)), $protocols);
    }

    public function pdf(PortalLink $link, string $id): ?RenderedPdfFile
    {
        $id = strtolower($id);
        $shown = Str::isUuid($id) && CompanyContext::run($link->company_id, fn (): bool => $link->withJob(
            fn (string $jobId): bool => in_array($id, array_map(fn (HandoverProtocol $protocol): string => $protocol->id, self::signed($jobId)), true),
            fn (): bool => false,
        ));

        return $shown ? $this->pdf->read(Actor::system($link->company_id), $id) : null;
    }

    /** @return list<HandoverProtocol> */
    private static function signed(string $jobId): array
    {
        return array_values(HandoverProtocol::query()->where('job_id', $jobId)->whereNotNull('signed_at')->orderBy('signed_at')->orderBy('id')->get()->all());
    }
}
