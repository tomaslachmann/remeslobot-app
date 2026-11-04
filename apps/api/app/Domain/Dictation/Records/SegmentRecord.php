<?php

namespace App\Domain\Dictation\Records;

use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Finální segment přepisu diktátu (CONTEXT: Segment přepisu) v pořadí, v jakém ho server poprvé
 * dostal. Po zápisu se nemění: segment, který server zná, další okno nepřepíše.
 *
 * @property string $id
 * @property string $company_id
 * @property string $dictation_id
 * @property int $seq
 * @property string $segment_id
 * @property int $position
 * @property string $content
 * @property int $start_ms
 * @property int $end_ms
 */
final class SegmentRecord extends Model
{
    use BelongsToCompany, HasUuids;

    public const ?string UPDATED_AT = null;

    protected $table = 'dictation_segments';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    public function segment(): TranscriptSegment
    {
        return new TranscriptSegment($this->segment_id, $this->content);
    }

    protected function casts(): array
    {
        return ['seq' => 'integer', 'position' => 'integer', 'start_ms' => 'integer', 'end_ms' => 'integer'];
    }
}
