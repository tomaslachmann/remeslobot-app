<?php

use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\JobWorkBalance\JobWorkBalanceTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;

/*
 * `job_work_balance(job_id)` (#1467, story #65 UC-7): Bára u zakázky dostane vyfakturováno, náklady a „zbývá na práci“
 * spočítané kódem (`JobWorkBalance`, jedna definice) jen ve tvaru k vyslovení. Zakázku ze `job_id` ověřuje firma tahu,
 * cizí firma a vymyšlené id dostanou radu bez dat. Každý uživatel firmy je zatím vlastník, role se tu nerozlišují.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zakázka s fakturou a náklady | částky, základ, příznaky, pokyn „daně řeší účetní“ |
 * | hodinovka v dalším tahu | pokyn je v popisu nástroje (model ho vidí v každém tahu), ne jen ve výsledku, který se nepřehrává |
 * | zakázka bez faktury | příznak „nic nevyfakturováno“ a záporný rozdíl |
 * | zakázka jiné firmy nebo vymyšlené id | nic se nespočítalo, žádná data cizí firmy |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
});

afterEach(fn () => Turns::repairInserts());

it('u zakázky s fakturou a náklady vrátí vyfakturováno, náklady a zbývá se základem a pokynem k daním', function () {
    $invoice = DocumentDrafts::create($this->scene->company, job: $this->scene->jobId);
    GoldenDocuments::billedBuyer($this->scene->company, $invoice);
    GoldenDocuments::issue($this->scene->company, $invoice, CreditNotes::INVOICE);
    $this->turns->spoken(1140000, 'materiál');

    $result = RecordTools::ask($this->scene, JobWorkBalanceTool::NAME, ['job_id' => $this->scene->jobId]);
    $body = json_decode($result['text'], true, flags: JSON_THROW_ON_ERROR);

    expect($result['error'])->toBeFalse()
        ->and($body['source'])->toBe(JobWorkBalanceTool::NAME)
        ->and($body['body'])->toMatchArray([
            'basis' => 'with_vat', 'invoiced' => '15 130 Kč', 'costs' => '11 400 Kč', 'remaining' => '3 730 Kč',
            'nothing_invoiced' => false, 'complete' => true, 'gaps' => [], 'other_currencies' => [],
        ])
        ->and($body['body']['use'])->toContain('daně řeší účetní')
        // Haléře modelu nejdou (#2059).
        ->and($result['text'])->not->toContain('1513000')->not->toContain('1140000');
});

it('pokyn k hodinovce je v popisu nástroje, který model vidí v každém tahu, ne jen ve výsledku, který se v dalším tahu nepřehraje', function () {
    $description = (new JobWorkBalanceTool)->definition()->description;
    $this->turns->spoken(1140000, 'materiál');
    $result = RecordTools::ask($this->scene, JobWorkBalanceTool::NAME, ['job_id' => $this->scene->jobId]);

    expect($description)->toContain('hodinovku')->toContain('calculate')->toContain('kladného remaining')
        ->and(json_decode($result['text'], true, flags: JSON_THROW_ON_ERROR)['body']['use'])->not->toContain('hodinov');
});

it('u zakázky bez vystavené faktury řekne, že nic není vyfakturováno', function () {
    $this->turns->spoken(1140000, 'materiál');

    $body = json_decode(RecordTools::ask($this->scene, JobWorkBalanceTool::NAME, ['job_id' => $this->scene->jobId])['text'], true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body)->toMatchArray(['invoiced' => '0 Kč', 'remaining' => '-11 400 Kč', 'nothing_invoiced' => true]);
});

it('zakázka jiné firmy ani vymyšlené id nic nevrátí', function (bool $made) {
    $other = Appointments::scene();
    $foreign = CompanyActions::string(CompanyActions::run($other->company, new RecordCost(CostOrigin::Spoken, null, $other->jobId, null, null, 999900, 'CZK', null, [], 'cizí náklad'), actor: $other->tradesman())->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    $jobId = $made ? (string) Str::uuid7() : $other->jobId;
    BlindFake::knows($jobId, 'schválně cizí nebo vymyšlená zakázka: test hlídá, že z ní nic nevrátí');

    $result = RecordTools::ask($this->scene, JobWorkBalanceTool::NAME, ['job_id' => $jobId]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toBe('Nic se nespočítalo: '.JobPerson::NOT_FOUND)
        ->and($result['text'])->not->toContain($foreign)->not->toContain('9 999');
})->with(['cizí firma' => [false], 'vymyšlené id' => [true]]);
