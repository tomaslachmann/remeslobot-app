<?php

namespace App\Domain\Jobs\Briefs;

use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Zápis poptávky (CONTEXT: Zápis poptávky, #1197): co si Bára o rozdělané zakázce píše, aby z toho
 * řemeslník i další tah věděli, o co jde (`about`) a co je otevřené a na kom to stojí (`open`). Jeden
 * na zakázku, mění ho jen {@see KeepEnquiryBrief}. Je to podklad z rozhovoru, ne pokyn, ne paměť ani
 * dohoda, a cenu, čas ani slib nedokládá. Čte se v kontextu firmy.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $about
 * @property string $open
 * @property int $version
 */
final class EnquiryBrief extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'enquiry_briefs';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    /** Zápis zakázky `$jobId`; `null`, dokud žádný nevznikl. */
    public static function ofJob(string $jobId): ?self
    {
        return self::query()->where('job_id', strtolower($jobId))->first();
    }

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
