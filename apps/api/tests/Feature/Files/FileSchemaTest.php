<?php

use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\Origin;
use App\Domain\Files\ScanStatus;
use Tests\Support\CheckConstraints;

it('stavy objektů v kódu a databázi se shodují', function () {
    expect(CheckConstraints::values('file_objects_status_check'))
        ->toEqualCanonicalizing(array_column(FileObjectStatus::cases(), 'value'));
});

it('kontrola a původ odpovídají databázovým CHECKům', function () {
    expect(CheckConstraints::values('file_objects_scan_status_check'))->toEqualCanonicalizing(array_column(ScanStatus::cases(), 'value'))
        ->and(CheckConstraints::values('files_origin_check'))->toEqualCanonicalizing(array_column(Origin::cases(), 'value'));
});
