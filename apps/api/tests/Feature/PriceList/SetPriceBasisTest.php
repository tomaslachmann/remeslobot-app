<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetPriceBasis;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\SetPriceBasis\SetPriceBasisCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Základ cen v ceníku (#526, story #524 UC-9) přes šev akcí a modul příkazu karty. Základ je jeden na firmu, mění ho
 * vlastník souhlasem s Face ID; čísla v ceníku se nemění. Podpis je falešný, skutečný klíč ověřuje
 * `PriceListDeviceSignatureTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | plátce, bez DPH → s DPH a zpět, s podpisem | základ se změní, verze firmy +1, událost `company.price_basis_changed`; ceny položek beze změny |
 * | neplátce / základ, který už platí / neznámý základ | odmítnuto, beze změny |
 * | bez podpisu, s neplatným podpisem, parťák bez podpisu | odmítnutý podpis |
 * | zastaralá verze firmy | konflikt |
 * | člen bez role vlastníka, zákazník | odmítnuto |
 * | karta | text „Brát ceny v ceníku jako ceny s DPH? …“; nevznikne u neplátce, beze změny ani se zastaralou verzí |
 * | karta „Uložit do ceníku“ se starou větou založená až po změně základu | nevznikne (věta nesedí se vstupem, review #2113 L2) |
 * | koncept faktury s náhledem, pak změna základu | starý souhlas s vystavením neprojde, koncept zůstane (otisk náhledu) |
 */

beforeEach(function () {
    PriceList::acceptSignatures();
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    PriceList::vatPayer($this->company, true);
    $this->version = fn (): int => Companies::find($this->company->id)->version;
    $this->set = fn (string $basis, ?int $version = null, ?string $signature = PriceList::SIGNED, ?Actor $actor = null): Result => PriceList::run(
        $this->company,
        SetPriceBasis::direct($basis, $version ?? ($this->version)()),
        $signature,
        $actor ?? Actor::tradesman($this->company->id, $this->owner->id),
    );
    $this->basis = fn (): string => Companies::find($this->company->id)->price_basis;
});

it('plátci změní základ na ceny s DPH a zpět; ceny položek zůstanou', function () {
    $item = CompanyActions::string(PriceList::add($this->company, vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
    PriceList::confirm($this->company, $item);
    $before = ($this->version)();

    $gross = ($this->set)('gross');
    $net = ($this->set)('net');

    expect($gross->ok())->toBeTrue()
        ->and($gross->data)->toEqual(['price_basis' => 'gross', 'version' => $before + 1])
        ->and($net->data)->toEqual(['price_basis' => 'net', 'version' => $before + 2])
        ->and(($this->basis)())->toBe('net')
        ->and(PriceList::load($this->company, $item))->unit_price->toBe(35000)->version->toBe(2)
        ->and(CompanyActions::events($this->company, 'company.price_basis_changed'))->toEqual([
            ['type' => 'company.price_basis_changed', 'aggregate_id' => $this->company->id, 'payload' => ['price_basis' => 'gross', 'version' => $before + 1]],
            ['type' => 'company.price_basis_changed', 'aggregate_id' => $this->company->id, 'payload' => ['price_basis' => 'net', 'version' => $before + 2]],
        ]);
});

it('neplátce, základ beze změny ani neznámý základ nezmění', function (bool $payer, string $basis, string $code) {
    PriceList::vatPayer($this->company, $payer);
    $before = ($this->version)();

    expect(($this->set)($basis))->outcome->toBe(Outcome::Rejected)->data->toMatchArray(['code' => $code])
        ->and(($this->basis)())->toBe('net')
        ->and(($this->version)())->toBe($before)
        ->and(CompanyActions::events($this->company, 'company.price_basis_changed'))->toBe([]);
})->with([
    'neplátce' => [false, 'gross', SetPriceBasis::NOT_PAYER],
    'beze změny' => [true, 'net', SetPriceBasis::UNCHANGED],
    'neznámý základ' => [true, 'brutto', 'invalid_price_basis'],
]);

it('bez platného podpisu neprojde, ani za parťáka; zastaralá verze je konflikt', function () {
    $assistant = Actor::assistantFor($this->company->id, $this->owner->id);

    expect(($this->set)('gross', signature: null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(($this->set)('gross', signature: 'forged')->outcome)->toBe(Outcome::RejectedSignature)
        ->and(($this->set)('gross', signature: null, actor: $assistant)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(($this->set)('gross', ($this->version)() - 1)->outcome)->toBe(Outcome::Conflict)
        ->and(($this->basis)())->toBe('net');
});

it('člen bez role vlastníka ani zákazník základ nezmění', function () {
    $member = Actor::tradesman($this->company->id, PriceList::member($this->company));

    expect(($this->set)('gross', actor: $member)->data['code'])->toBe('owner_required')
        ->and(($this->set)('gross', actor: Actor::assistant($this->company->id))->data['code'])->toBe('forbidden_for_customer')
        ->and(($this->basis)())->toBe('net');
});

it('podpis se váže na firmu, základ a verzi', function () {
    $actor = Actor::tradesman('0194F1D2-7C1E-7A3B-9C4D-5E6F7A8B9C0D', '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e');

    expect(SetPriceBasis::direct('gross', 4)->signedMessage($actor))
        ->toBe('{"action":"set_price_basis","company_id":"0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d","expected_version":4,"price_basis":"gross"}')
        ->and(AcceptSignatures::$messages)->toBe([]);
});

describe('karta', function () {
    beforeEach(function () {
        $this->command = app(SetPriceBasisCommand::class);
        $this->subject = new SubjectRef('conversation', $this->owner->id);
        $this->input = fn (string $basis, ?int $version = null): array => ['price_basis' => $basis, 'expected_version' => $version ?? ($this->version)()];
        $this->check = fn (array $input): ?string => CompanyContext::run($this->company->id, function () use ($input): ?string {
            try {
                $this->command->validate($input, $this->subject);
            } catch (Rejection $rejection) {
                return $rejection->reasonCode;
            }

            return null;
        });
    });

    it('říká, jak se budou ceny brát, s podpisem', function () {
        expect($this->command->text(($this->input)('gross', 1)))->toBe('Brát ceny v ceníku jako ceny s DPH? Čísla zůstanou stejná, DPH se k nim už nepřipočítá.')
            ->and($this->command->text(($this->input)('net', 1)))->toBe('Brát ceny v ceníku jako ceny bez DPH? Čísla zůstanou stejná a DPH se k nim připočítá.')
            ->and($this->command->text(['price_basis' => 'brutto']))->toBeNull()
            ->and($this->command->requiresSignature())->toBeTrue()
            ->and(($this->check)(($this->input)('gross')))->toBeNull();
    });

    it('nevznikne u neplátce, beze změny, se zastaralou verzí ani s cizím vstupem', function (Closure $input, bool $payer, string $code) {
        PriceList::vatPayer($this->company, $payer);

        expect(($this->check)($input->call($this)))->toBe($code);
    })->with([
        'neplátce' => [fn (): array => ($this->input)('gross'), false, SetPriceBasis::NOT_PAYER],
        'beze změny' => [fn (): array => ($this->input)('net'), true, SetPriceBasis::UNCHANGED],
        'zastaralá verze' => [fn (): array => ($this->input)('gross', ($this->version)() - 1), true, 'stale_version'],
        'pole navíc' => [fn (): array => [...($this->input)('gross'), 'item_id' => 'x'], true, 'invalid_payload'],
        'základ není text' => [fn (): array => ['price_basis' => 1, 'expected_version' => ($this->version)()], true, 'invalid_payload'],
    ]);
});

describe('po změně základu', function () {
    beforeEach(function () {
        // Potvrzená nebo nepotvrzená položka plátce se sazbou; vrátí její ID.
        $this->item = function (mixed $company, string $name, bool $confirmed = false): string {
            $id = CompanyActions::string(PriceList::add($company, $name, vatCode: 'standard')->data['item_id'] ?? null, 'Položka nevznikla.');
            if ($confirmed) {
                PriceList::confirm($company, $id);
            }

            return $id;
        };
    });

    it('karta „Uložit do ceníku“ se starou větou po změně základu nevznikne, s novou ano', function () {
        $input = PriceList::confirmCommand(($this->item)($this->company, 'Lišty'))['input'];
        $old = CompanyContext::run($this->company->id, fn (): ?string => app(ConfirmPriceListItemCommand::class)->text($input));

        ($this->set)('gross');
        $stale = Proposals::raise($this->company, 'approval', ['text' => (string) $old, 'command' => ['type' => ConfirmPriceListItemCommand::NAME, 'input' => $input]], Proposals::room($this->company), requiresSignature: true);
        $fresh = Proposals::raise($this->company, 'approval', ['command' => ['type' => ConfirmPriceListItemCommand::NAME, 'input' => $input]], Proposals::room($this->company), requiresSignature: true);

        expect($old)->toBe('Uložit do ceníku „Lišty“ za 350 Kč/m² bez DPH, DPH 21 %?')
            ->and($stale->outcome)->toBe(Outcome::Rejected)
            ->and($fresh->ok())->toBeTrue()
            ->and(Proposals::load($this->company, Proposals::id($fresh))->payload['text'])->toBe('Uložit do ceníku „Lišty“ za 350 Kč/m² včetně DPH 21 %?');
    });

    it('koncept faktury: starý souhlas s vystavením po změně základu neprojde a koncept zůstane', function () {
        $vinyl = ($this->item)($this->company, 'Pokládka vinylu', confirmed: true);
        $draft = Issuing::draft($this->company, [Issuing::listedRow($vinyl, vatCode: 'standard')]);
        $seen = Issuing::preview($this->company, $draft);

        ($this->set)('gross');
        $result = Issuing::run($this->company, Issuing::input($this->company, $draft, $seen->totals->payable, $seen->digest()));

        expect($result->outcome)->toBe(Outcome::Rejected)
            ->and(DocumentDrafts::load($this->company, $draft)->state)->toBe(Document::DRAFT)
            ->and(Issuing::preview($this->company, $draft)->totals->payable)->toBeLessThan($seen->totals->payable);
    });
});
