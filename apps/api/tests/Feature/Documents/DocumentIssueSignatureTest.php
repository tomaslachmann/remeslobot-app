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
 * Řemeslník podepisuje rozpis, který viděl; podpis nad jiným rozpisem, částkou, verzí konceptu, dokladem nebo
 * firmou vystavení neschválí (#1488: obsah jsou položky konceptu, jejich změnu nese verze).
 */

it('podpis zařízení váže rozpis, částku, verzi konceptu, doklad i firmu', function (Closure $signedInstead) {
    $company = Companies::create('Hájek');
    $user = Proposals::tradesman($company);
    $actor = Actor::tradesman($company->id, $user);
    $key = DeviceKey::registeredFor($user);
    $vinyl = CompanyActions::string(PriceList::add($company)->data['item_id'] ?? null, 'Položka nevznikla.');
    $confirm = ConfirmPriceListItem::direct($vinyl, 1);
    expect(app(Actions::class)->run($actor, $confirm, signature: $key->sign($confirm->signedMessage($actor)))->ok())->toBeTrue();
    $id = Issuing::draft($company, [Issuing::listedRow($vinyl)]);
    $action = Issuing::action($company, $id);
    /** @var array{IssueDocument, Actor} $signed co zařízení podepsalo místo skutečné akce */
    $signed = $signedInstead($action, $actor, $company);

    $rejected = app(Actions::class)->run($actor, $action, signature: $key->sign($signed[0]->signedMessage($signed[1])));

    expect($rejected->outcome)->toBe(Outcome::RejectedSignature)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0);

    // Podpis nad přesnou zprávou akce projde.
    $issued = app(Actions::class)->run($actor, $action, signature: $key->sign($action->signedMessage($actor)));

    expect($issued->outcome)->toBe(Outcome::Ok)
        ->and(DocumentDrafts::load($company, $id)->number)->toBe(1);
})->with([
    'jiný otisk rozpisu' => [fn (IssueDocument $a, Actor $actor) => [IssueDocument::direct($a->documentId, $a->expectedVersion, $a->payable, hash('sha256', 'jiný rozpis'), $a->paymentMethod), $actor]],
    'jiná částka k úhradě' => [fn (IssueDocument $a, Actor $actor) => [IssueDocument::direct($a->documentId, $a->expectedVersion, $a->payable + 1, $a->previewDigest, $a->paymentMethod), $actor]],
    'jiná verze konceptu' => [fn (IssueDocument $a, Actor $actor) => [IssueDocument::direct($a->documentId, $a->expectedVersion + 1, $a->payable, $a->previewDigest, $a->paymentMethod), $actor]],
    'jiný doklad' => [fn (IssueDocument $a, Actor $actor, $company) => [IssueDocument::direct(DocumentDrafts::create($company), $a->expectedVersion, $a->payable, $a->previewDigest, $a->paymentMethod), $actor]],
    'jiná firma' => [fn (IssueDocument $a, Actor $actor) => [$a, Actor::tradesman((string) Str::uuid7(), (string) $actor->id)]],
]);
