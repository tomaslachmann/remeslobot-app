<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\PriceList\Actions\ConfirmPriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Json\CanonicalJson;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Ceník se skutečným klíčem zařízení (#275), nic z ověření se nepředstírá: podpis platí jen pro
 * položku, verzi a cenu, které řemeslník viděl, a souhlas s návrhem nejde přenést jinam.
 */

// Exekutor návrhu je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->company = Companies::two()[0];
    $this->user = PriceList::member($this->company);
    $this->actor = Actor::tradesman($this->company->id, $this->user);
    $this->key = DeviceKey::registeredFor($this->user);
});

function signedConfirm(mixed $test, string $id, int $version = 1): Result
{
    $action = ConfirmPriceListItem::direct($id, $version);

    return app(Actions::class)->run($test->actor, $action, signature: $test->key->sign($action->signedMessage($test->actor)));
}

function changeOf(string $id, int $version, int $price): ChangePriceListItemPrice
{
    return ChangePriceListItemPrice::direct($id, $version, $price, PriceListItemOrigin::Manual);
}

it('člen firmy se skutečným klíčem položku potvrdí a změní cenu', function () {
    $id = PriceList::item($this->company);

    expect(signedConfirm($this, $id)->outcome)->toBe(Outcome::Ok);

    $change = changeOf($id, 2, 38000);
    $result = app(Actions::class)->run($this->actor, $change, signature: $this->key->sign($change->signedMessage($this->actor)));

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and(PriceList::load($this->company, $id))->state->toBe(PriceListItemState::Confirmed)->unit_price->toBe(38000);
});

it('podpis jiné ceny, jiné položky nebo starší verze neplatí', function (Closure $signed) {
    $id = PriceList::item($this->company);
    $other = PriceList::item($this->company, 'Stěrka');
    signedConfirm($this, $id);
    signedConfirm($this, $other);
    $signature = $this->key->sign($signed($id, $other)->signedMessage($this->actor));

    $result = app(Actions::class)->run($this->actor, changeOf($id, 2, 38000), signature: $signature);

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::load($this->company, $id)->unit_price)->toBe(35000);
})->with([
    'jiná cena' => [fn (string $id) => changeOf($id, 2, 1)],
    'jiná položka' => [fn (string $id, string $other) => changeOf($other, 2, 38000)],
    'starší verze' => [fn (string $id) => changeOf($id, 1, 38000)],
    'potvrzení místo změny' => [fn (string $id) => ConfirmPriceListItem::direct($id, 2)],
]);

it('klíč odhlášeného zařízení ceník nezmění', function () {
    $id = PriceList::item($this->company);
    $action = ConfirmPriceListItem::direct($id, 1);
    $signature = $this->key->sign($action->signedMessage($this->actor));
    $this->key->revoke($this->user);

    expect(app(Actions::class)->run($this->actor, $action, signature: $signature)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::load($this->company, $id)->state)->toBe(PriceListItemState::Unconfirmed);
});

it('člověk mimo firmu neprojde ani s platným klíčem svého zařízení', function () {
    $id = PriceList::item($this->company);
    $outsider = Proposals::tradesman(Companies::two()[1]);
    $key = DeviceKey::registeredFor($outsider);
    $actor = Actor::tradesman($this->company->id, $outsider);
    $action = ConfirmPriceListItem::direct($id, 1);

    $result = app(Actions::class)->run($actor, $action, signature: $key->sign($action->signedMessage($actor)));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('not_a_member')
        ->and(PriceList::load($this->company, $id)->state)->toBe(PriceListItemState::Unconfirmed);
});

it('parťák s povolenou oblastí změnu ceny ani potvrzení neprovede, ani s platným podpisem', function () {
    GrantedAreas::install(true);
    $unconfirmed = PriceList::item($this->company, 'Lišta');
    $id = PriceList::item($this->company, 'Stěrka');
    signedConfirm($this, $id);
    $assistant = Actor::assistantFor($this->company->id, $this->user);
    $run = function (RequiresSignature $action) use ($assistant) {
        $decision = app(RiskPolicy::class)->decide($assistant, $action::class);
        expect($decision->verdict)->toBe(Verdict::ExecuteAndNotify);

        return app(Actions::class)->run(
            $assistant->under(VerdictCeiling::gate($decision->verdict, null, $decision->granted)),
            $action,
            signature: $this->key->sign($action->signedMessage($this->actor)),
        );
    };

    expect($run(changeOf($id, 2, 38000))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($run(ConfirmPriceListItem::direct($unconfirmed, 1))->outcome)->toBe(Outcome::RejectedSignature)
        ->and(PriceList::load($this->company, $id)->unit_price)->toBe(35000)
        ->and(PriceList::load($this->company, $unconfirmed)->state)->toBe(PriceListItemState::Unconfirmed);
});

describe('návrh', function () {
    beforeEach(function () {
        $this->itemId = PriceList::item($this->company);
        $this->otherId = PriceList::item($this->company, 'Stěrka', 18000);
        signedConfirm($this, $this->itemId);
        signedConfirm($this, $this->otherId);
        $this->input = ['item_id' => $this->itemId, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'dictation'];
        $this->approval = Proposals::approval($this->company, Proposals::room($this->company), ['type' => 'change_price_list_item_price', 'input' => $this->input], text: null);
        $this->hash = Proposals::load($this->company, $this->approval)->payload_hash;
        $this->message = ProposalSignature::message($this->company->id, $this->approval, $this->hash, ['decision' => 'approve']);
        $this->signature = $this->key->sign($this->message);
    });

    it('člen podepíše souhlas a exekutor stejným podpisem změní cenu', function () {
        $answer = Proposals::answer($this->company, $this->user, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $this->signature));
        app(EventConsumers::class)->run();

        expect($answer->ok())->toBeTrue()
            ->and(PriceList::load($this->company, $this->itemId)->unit_price)->toBe(38000)
            ->and(Proposals::load($this->company, $this->approval)->outcome)->toBe(SettlementOutcome::Approved);
    });

    it('podpis souhlasu neplatí pro přímou změnu ani pro jinou položku a cenu', function () {
        $results = [
            app(Actions::class)->run($this->actor, changeOf($this->itemId, 2, 38000), signature: $this->signature),
            app(Actions::class)->run($this->actor, changeOf($this->otherId, 2, 1), signature: $this->signature),
        ];

        expect(array_map(fn (Result $result) => $result->outcome, $results))->each->toBe(Outcome::RejectedSignature)
            ->and(PriceList::load($this->company, $this->itemId)->unit_price)->toBe(35000)
            ->and(PriceList::load($this->company, $this->otherId)->unit_price)->toBe(18000);
    });

    it('otisk návrhu pokrývá celý vstup příkazu: uložený vstup je ten z karty a otisk je z kanonického JSON obsahu', function () {
        $proposal = Proposals::load($this->company, $this->approval);

        expect($proposal->payload['command']['input'])->toEqual($this->input)
            ->and($proposal->payload_hash)->toBe(hash('sha256', CanonicalJson::encode($proposal->payload)));
    });

    it('změna pole vstupu dá jiný otisk, takže pod podpis nejde podstrčit jiný příkaz', function (string $field, mixed $value) {
        $payload = Proposals::load($this->company, $this->approval)->payload;
        $payload['command']['input'][$field] = $value;

        expect(hash('sha256', CanonicalJson::encode($payload)))->not->toBe($this->hash);
    })->with([
        'sazba DPH' => ['vat_code', 'standard'],
        'verze' => ['expected_version', 2],
        'položka' => ['item_id', '019a0000-0000-7000-8000-000000000001'],
    ]);

    it('akce ze schváleného příkazu nese vstup i zprávu téhož souhlasu', function () {
        $command = new ApprovedCommand($this->company->id, $this->user, $this->approval, $this->hash, new SubjectRef('room', (string) Str::uuid7()), $this->input, ['decision' => 'approve'], 'klic');

        expect(ChangePriceListItemPrice::fromApproved($command))
            ->itemId->toBe($this->itemId)
            ->expectedVersion->toBe(2)
            ->unitPrice->toBe(38000)
            ->origin->toBe(PriceListItemOrigin::Dictation)
            ->and(ChangePriceListItemPrice::fromApproved($command)->signedMessage($this->actor))->toBe($this->message);
    });
});

describe('návrh „Uložit do ceníku?“', function () {
    beforeEach(function () {
        $this->itemId = PriceList::item($this->company);
        $this->input = ['item_id' => $this->itemId, 'expected_version' => 1, 'vat_code' => null];
        $this->approval = Proposals::approval($this->company, Proposals::room($this->company), ['type' => 'confirm_price_list_item', 'input' => $this->input], text: null);
        $this->hash = Proposals::load($this->company, $this->approval)->payload_hash;
        $this->message = ProposalSignature::message($this->company->id, $this->approval, $this->hash, ['decision' => 'approve']);
        $this->signature = $this->key->sign($this->message);
    });

    it('člen podepíše souhlas a exekutor stejným podpisem položku potvrdí', function () {
        Proposals::answer($this->company, $this->user, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $this->signature));
        app(EventConsumers::class)->run();

        expect(PriceList::load($this->company, $this->itemId)->state)->toBe(PriceListItemState::Confirmed)
            ->and(Proposals::load($this->company, $this->approval)->outcome)->toBe(SettlementOutcome::Approved);
    });

    it('sazbu jinou než podepsanou nejde protlačit: zprávu souhlasu nese jen akce ze schváleného příkazu, přímé potvrzení sazbu nemá', function () {
        $direct = ConfirmPriceListItem::direct($this->itemId, 1);

        expect((new ReflectionMethod(ConfirmPriceListItem::class, '__construct'))->isPrivate())->toBeTrue()
            ->and(app(Actions::class)->run($this->actor, $direct, signature: $this->signature)->outcome)->toBe(Outcome::RejectedSignature)
            ->and($direct->signedMessage($this->actor))->not->toContain('vat_code')
            ->and(PriceList::load($this->company, $this->itemId)->state)->toBe(PriceListItemState::Unconfirmed);
    });

    it('otisk návrhu pokrývá celý vstup příkazu: uložený vstup je ten z karty a otisk je z kanonického JSON obsahu', function () {
        $proposal = Proposals::load($this->company, $this->approval);

        expect($proposal->payload['command']['input'])->toEqual($this->input)
            ->and($proposal->payload_hash)->toBe(hash('sha256', CanonicalJson::encode($proposal->payload)));
    });

    it('změna pole vstupu dá jiný otisk, takže pod podpis nejde podstrčit jiný příkaz', function (string $field, mixed $value) {
        $payload = Proposals::load($this->company, $this->approval)->payload;
        $payload['command']['input'][$field] = $value;

        expect(hash('sha256', CanonicalJson::encode($payload)))->not->toBe($this->hash);
    })->with([
        'sazba DPH' => ['vat_code', 'standard'],
        'verze' => ['expected_version', 2],
        'položka' => ['item_id', '019a0000-0000-7000-8000-000000000001'],
    ]);

    it('akce ze schváleného příkazu nese vstup i zprávu téhož souhlasu', function () {
        $command = new ApprovedCommand($this->company->id, $this->user, $this->approval, $this->hash, new SubjectRef('room', (string) Str::uuid7()), $this->input, ['decision' => 'approve'], 'klic');

        expect(ConfirmPriceListItem::fromApproved($command))
            ->itemId->toBe($this->itemId)
            ->expectedVersion->toBe(1)
            ->vatCode->toBeNull()
            ->and(ConfirmPriceListItem::fromApproved($command)->signedMessage($this->actor))->toBe($this->message);
    });
});
