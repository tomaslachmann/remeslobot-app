<?php

use App\Domain\Documents\Document;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;

uses(CleanDatabase::class);

const DOCUMENTS_MIGRATION = '2026_12_30_000000_create_documents';

it('migrace dokladů se nasadí nad existující firmou a zakázkou bez změny jejich dat', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $before = Jobs::load($company, $job)->toArray();
    // Odstraní jen prázdné nové tabulky (i s pozdějšími migracemi, které na ně staví), pak nasadí tytéž
    // dopředné migrace na naplněný model.
    OwnerMigration::rollbackFrom(DOCUMENTS_MIGRATION);
    OwnerMigration::restore();

    $id = DocumentDrafts::create($company, job: $job);

    expect(Jobs::load($company, $job)->toArray())->toBe($before)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::issue($company, $id))->toBe(1);
});

it('výčty v CHECKech dokladů se shodují s kódem', function () {
    // Položka dokladu má stejné původy jako položka nabídky; zápis položek dokladu přidá #48 část B.
    expect(CheckConstraints::values('documents_state_check'))->toBe(Document::STATES)
        ->and(CheckConstraints::values('document_lines_origin_check'))->toBe(QuoteLine::ORIGINS)
        ->and(CheckConstraints::values('document_lines_unit_check'))->toEqualCanonicalizing(Unit::values());
});
