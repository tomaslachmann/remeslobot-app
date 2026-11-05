<?php

namespace App\Domain\Dictation;

use App\Domain\Crystallization\Block;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Diktát řemeslníka (CONTEXT: Diktát) a blok, který z něj živě vzniká (ADR 0042). Kořen agregátu:
 * okna a segmenty k němu patří a mění se jen akcemi modulu. Blok drží mezi okny jako data
 * ({@see Block::toArray()}).
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property CarbonImmutable $started_at
 * @property int $last_seq
 * @property int $live_windows
 * @property int $seen_segments
 * @property array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>} $block
 * @property list<array<string, mixed>> $corrections otevřené opravy se dvěma a více sloty (`OpenCorrection::toArray()`)
 * @property string|null $remainder
 * @property list<array<string, mixed>>|null $questions
 * @property CarbonImmutable|null $finished_at
 */
final class Dictation extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'dictations';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    /** Kdo diktát `$id` firmy `$companyId` začal (za něj parťák v tahu diktátu jedná). */
    public static function ownerOf(string $companyId, string $id): string
    {
        return CompanyContext::run($companyId, fn () => self::query()->whereKey($id)->firstOrFail()->user_id);
    }

    public function block(): Block
    {
        return Block::fromArray($this->block);
    }

    /** @return list<OpenCorrection> */
    public function openCorrections(): array
    {
        /** @var list<array{slots: non-empty-list<string>, segment_id: string, from: int, to: int, quote: string|null, options: list<array{slot: string, value: array<string, mixed>|null, cleared: bool}>}> $corrections */
        $corrections = $this->corrections;

        return array_map(OpenCorrection::fromArray(...), $corrections);
    }

    public function finished(): bool
    {
        return $this->finished_at !== null;
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'last_seq' => 'integer',
            'live_windows' => 'integer',
            'seen_segments' => 'integer',
            'block' => 'array',
            'corrections' => 'array',
            'questions' => 'array',
        ];
    }
}
