<?php

namespace App\Domain\Files\Internal\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Files\Events\FileScanned;
use App\Domain\Files\Subjects\FileSubjectTypes;
use LogicException;
use stdClass;

final class ScanEvents
{
    public static function record(ActionContext $context, stdClass $file, string $result): void
    {
        if (! is_string($file->id) || ! is_string($file->object_id) || ! is_string($file->subject_type) || ! is_string($file->subject_id)) {
            throw new LogicException('Záznam souboru nemá platnou identitu.');
        }
        $subject = app(FileSubjectTypes::class)->get($file->subject_type);
        $context->record(FileScanned::class, $file->id, [
            'object_id' => $file->object_id, 'result' => $result, 'job_id' => $subject->jobId($file->subject_id),
        ]);
    }
}
