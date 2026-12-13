<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Files\Files;
use App\Domain\Files\Subjects\Job\JobSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Uložené PDF podepsaného předávacího protokolu pro člena firmy (#1952; vzor `RenderedPdf` dokladu z #1453). Čte se
 * jen hotový render z `handover_protocol_renders` přes {@see Files::read()} jako soubor zakázky protokolu, takže platí
 * jeho hranice: aktivní člen firmy, soubor hotový a zkontrolovaný. Při čtení se nic nerenderuje. Protokol bez
 * hotového renderu (nepodepsaný, PDF se připravuje nebo k ručnímu ověření) i cizí protokol jsou stejně „nenalezeno“.
 */
final readonly class RenderedHandoverPdf
{
    public function __construct(private Files $files) {}

    /**
     * Které z protokolů `$protocolIds` mají hotové PDF (vzor `RenderedPdf::ready()` dokladu). Čte ve firmě z kontextu
     * volajícího.
     *
     * @param  list<string>  $protocolIds
     * @return list<string>
     */
    public static function ready(array $protocolIds): array
    {
        return $protocolIds === [] ? [] : array_values(array_filter(
            DB::table('handover_protocol_renders')->whereIn('protocol_id', $protocolIds)->pluck('protocol_id')->all(),
            is_string(...),
        ));
    }

    /** `null`, když PDF není (zatím) k přečtení. */
    public function read(Actor $reader, string $protocolId): ?RenderedPdfFile
    {
        $company = $reader->companyId;
        $render = $company === null || ! Str::isUuid($protocolId) ? null : CompanyContext::run($company, fn () => DB::table('handover_protocol_renders')
            ->join('handover_protocols', function (JoinClause $join) {
                $join->on('handover_protocols.id', '=', 'handover_protocol_renders.protocol_id')
                    ->on('handover_protocols.company_id', '=', 'handover_protocol_renders.company_id');
            })
            ->where('handover_protocol_renders.protocol_id', $protocolId)
            ->first(['handover_protocol_renders.file_id', 'handover_protocols.job_id']));
        if ($render === null || ! is_string($render->file_id) || ! is_string($render->job_id)) {
            return null;
        }
        try {
            $stream = $this->files->read($reader, $render->file_id, (new JobSubject)->name(), $render->job_id);
        } catch (ModelNotFoundException) {
            return null;
        }

        return new RenderedPdfFile($stream, 'predavaci-protokol-'.strtolower($protocolId).'.pdf');
    }
}
