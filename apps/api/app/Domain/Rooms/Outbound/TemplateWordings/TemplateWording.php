<?php

namespace App\Domain\Rooms\Outbound\TemplateWordings;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Znění šablony zprávy, které firma schválila (#56, CONTEXT: Znění šablony): text se zástupnými místy šablony. Čte ho
 * a hlídá {@see TemplateWordings}, zapisuje jen {@see SetTemplateWording}.
 *
 * @property string $id
 * @property string $company_id
 * @property string $template jméno modulu šablony v registru
 * @property string $text
 */
final class TemplateWording extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'template_wordings';

    protected $guarded = [];
}
