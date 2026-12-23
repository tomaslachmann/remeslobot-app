<?php

namespace App\Domain\People\Identifiers;

use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Stížnost příjemce u poskytovatele jako na spam (`identifier_complaints`, #1594, #244). Patří adrese ve firmě, ne
 * člověku ani řádku {@see PersonIdentifier}: platí, i když se adresa odebere a přidá znovu, třeba někomu jinému.
 * Na adresu nejvýš jedna, první. Zapisuje ji jen {@see RecordIdentifierComplaint}, nic ji nemaže. Adresu nedrží, jen
 * její otisk ({@see IdentifierFingerprint}), takže výmaz člověka (#296) tu nemá co mazat a blokace platí dál.
 *
 * @property string $id
 * @property string $company_id
 * @property string $fingerprint
 * @property CarbonImmutable $complained_at
 */
final class IdentifierComplaint extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'identifier_complaints';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['complained_at' => 'immutable_datetime'];
    }
}
