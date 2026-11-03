<?php

namespace App\Domain\Files\Internal;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Firemní metadata souboru, bez přímého přístupu k obsahu. */
final class FileRecord extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'files';

    protected $guarded = ['*'];
}
