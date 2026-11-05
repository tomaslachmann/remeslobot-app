<?php

namespace App\Http\Requests\Dictation;

use App\Domain\Dictation\Windows\IncomingSegment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Okno diktátu od gateway (#108): pořadí okna `seq` (od 1) a všechny finální segmenty diktátu
 * až po toto okno, v pořadí řeči. Segment, který server už má (podle `segment_id`), přeskočí,
 * takže zahozené zastaralé okno nic neztratí: jeho segmenty přijdou znovu s dalším oknem.
 */
final class DictationWindowRequest extends FormRequest
{
    /** Nejvíc segmentů v jednom okně (celý diktát). */
    public const int MAX_SEGMENTS = 2000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'seq' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'segments' => ['required', 'array', 'min:1', 'max:'.self::MAX_SEGMENTS],
            'segments.*' => ['required', 'array:segment_id,text,start_ms,end_ms'],
            'segments.*.segment_id' => ['required', 'string', 'max:128', 'distinct'],
            'segments.*.text' => ['required', 'string', 'max:2000'],
            'segments.*.start_ms' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'segments.*.end_ms' => ['required', 'integer', 'gte:segments.*.start_ms', 'max:2147483647'],
        ];
    }

    /**
     * `seq` tu je pořadí okna, ne viděného záznamu rozhovoru (výchozí jméno v `lang/cs/validation.php`).
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['seq' => 'pořadí okna'];
    }

    public function seq(): int
    {
        return $this->integer('seq');
    }

    /** @return list<IncomingSegment> */
    public function segments(): array
    {
        /** @var list<array{segment_id: string, text: string, start_ms: int, end_ms: int}> $segments */
        $segments = $this->validated('segments');

        return array_map(fn (array $segment) => new IncomingSegment($segment['segment_id'], $segment['text'], (int) $segment['start_ms'], (int) $segment['end_ms']), $segments);
    }
}
