<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Co podpis vystavení váže (#48, ADR 0033): skutečný klíč zařízení a skutečné ověření, ne testovací podpis.
 * Řemeslník podepisuje rozpis, který viděl; podpis nad jiným rozpisem, částkou, cenami ceníku, verzí, diktátem,
 * dokladem nebo firmou vystavení neschválí.
 */

it('podpis zařízení váže rozpis, částku, ceny ceníku, verzi, diktát, doklad i firmu', function (Closure $signedInstead) {
    $company = Companies::create('Hájek');
    $user = Proposals::tradesman($company);
    $actor = Actor::tradesman($company->id, $user);
    $key = DeviceKey::registeredFor($user);
    $vinyl = CompanyActions::string(PriceList::add($company)->data['item_id'] ?? null, 'Položka nevznikla.');
    $confirm = ConfirmPriceListItem::direct($vinyl, 1);
    expect(app(Actions::class)->run($actor, $confirm, signature: $key->sign($confirm->signedMessage($actor)))->ok())->toBeTrue();
    $id = DocumentDrafts::create($company);
    $dictation = Issuing::dictation($company, ['r1' => Issuing::listedRow($vinyl)]);
    $action = Issuing::action($company, $id, $dictation);
    /** @var array{IssueDocument, Actor} $signed co zařízení podepsalo místo skutečné akce */
    $signed = $signedInstead($action, $actor, $company);

    $rejected = app(Actions::class)->run($actor, $action, signature: $key->sign($signed[0]->signedMessage($signed[1])));

    expect($rejected->outcome)->toBe(Outcome::RejectedSignature)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0);

    // Podpis nad přesnou zprávou akce projde.
    $issued = app(Actions::class)->run($actor, $action, signature: $key->sign($action->signedMessage($actor)));

    expect($issued->outcome)->toBe(Outcome::Ok)
        ->and(DocumentDrafts::load($company, $id)->number)->toBe(1);
})->with([
    'jiný otisk rozpisu' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, $a->dictationId, $a->listPrices, $a->payable, hash('sha256', 'jiný rozpis')), $actor]],
    'jiná částka k úhradě' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, $a->dictationId, $a->listPrices, $a->payable + 1, $a->previewDigest), $actor]],
    'jiná cena ceníku' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, $a->dictationId, [[...$a->listPrices[0], 'unit_price' => 38000]], $a->payable, $a->previewDigest), $actor]],
    'jiná položka ceníku' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, $a->dictationId, [[...$a->listPrices[0], 'item_id' => (string) Str::uuid7()]], $a->payable, $a->previewDigest), $actor]],
    'bez cen ceníku' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, $a->dictationId, [], $a->payable, $a->previewDigest), $actor]],
    'jiná verze konceptu' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion + 1, $a->dictationId, $a->listPrices, $a->payable, $a->previewDigest), $actor]],
    'jiný diktát' => [fn (IssueDocument $a, Actor $actor) => [new IssueDocument($a->documentId, $a->expectedVersion, (string) Str::uuid7(), $a->listPrices, $a->payable, $a->previewDigest), $actor]],
    'jiný doklad' => [fn (IssueDocument $a, Actor $actor, $company) => [new IssueDocument(DocumentDrafts::create($company), $a->expectedVersion, $a->dictationId, $a->listPrices, $a->payable, $a->previewDigest), $actor]],
    'jiná firma' => [fn (IssueDocument $a, Actor $actor) => [$a, Actor::tradesman((string) Str::uuid7(), (string) $actor->id)]],
]);
