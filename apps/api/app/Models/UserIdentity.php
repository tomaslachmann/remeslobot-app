<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToUser;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Ověřený identifikátor nebo neověřený kontakt ve vlastnictví uživatele. */
final class UserIdentity extends Model
{
    use BelongsToUser, HasUuids;

    protected $guarded = [];
}
