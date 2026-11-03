<?php

namespace App\Domain\Files;

use App\Domain\Actions\Rejection;

/** Odmítnutí souborové operace se stabilním kódem bez obsahu souboru. */
final class FileRejected extends Rejection
{
    public const string UNKNOWN_RETENTION = 'unknown_retention_class';

    public const string RETENTION_UNDECIDED = 'retention_undecided';

    public const string INVALID_CONTENT = 'invalid_file_content';

    public const string TOO_LARGE = 'file_too_large';

    public const string INFECTED = 'file_infected';

    public const string DELETION_PENDING = 'file_deletion_pending';

    public const string INVALID_SCAN = 'invalid_scan';

    public const string FILE_ATTACHED = 'file_attached';
}
