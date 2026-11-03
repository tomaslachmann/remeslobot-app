<?php

use App\Domain\Files\FileObjectStatus;
use Tests\Support\CheckConstraints;

it('stavy objektů v kódu a databázi se shodují', function () {
    expect(CheckConstraints::values('file_objects_status_check'))
        ->toEqualCanonicalizing(array_column(FileObjectStatus::cases(), 'value'));
});
