<?php

namespace App\Domain\Quotes;

use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Kořen nabídky. Verze agregátu chrání příkazy; revision_no čísluje podoby obsahu.
 * Vícepráce patří nové nabídce téže zakázky (CONTEXT), ne schválené nabídce.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $state
 * @property int $version
 */
final class Quote extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    public function latestRevision(): QuoteRevision
    {
        return QuoteRevision::query()->where('quote_id', $this->id)->orderByDesc('revision_no')->firstOrFail();
    }

    /** @throws Rejection */
    public static function forChange(string $id, int $expectedVersion): self
    {
        $quote = LockedAggregate::find(self::class, $id);
        AggregateVersion::expect($quote, $expectedVersion);
        if (in_array($quote->state, ['accepted', 'declined', 'expired'], true)) {
            throw new Rejection('quote_closed', 'Uzavřenou nabídku už nelze upravit. Vícepráce patří do nové nabídky.');
        }

        return $quote;
    }
}
