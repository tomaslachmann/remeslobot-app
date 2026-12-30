<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Invoices;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Company\Actions\AddBankAccount;
use App\Domain\Company\Company;
use App\Domain\Evals\Kinds\Turn\Background\BackgroundWork;
use App\Domain\Evals\Kinds\Turn\Fixtures\AnsweredInputs;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\ProposalSeeds;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Conversation\ConversationWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Signing\SeedSigner;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalSignature;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Údaje firmy běhu, bez kterých aplikace fakturu nevystaví: vymyšlené IČO, sídlo a bankovní účet. IČO smí zapsat jen
 * podepsaný souhlas s kartou, proto jdou stejnou cestou jako v aplikaci. Vyřízená karta zůstane jen v historii rozhovoru řemeslníka.
 */
final readonly class SeedCompanyBilling
{
    /** Vymyšlené IČO s platnou kontrolní číslicí a číslo účtu z dokumentace formátu. */
    private const string ICO = '12345679';

    private const string ACCOUNT = '19-2000145399/0800';

    public function __construct(
        private Actions $actions,
        private Proposals $proposals,
        private ProposalSeeds $cards,
        private BackgroundWork $background,
        private SeedSigner $signer,
        private AnsweredInputs $answered,
    ) {}

    /** @throws Rejection */
    public function complete(TurnWorld $world, string $member): void
    {
        $this->signer->during($member, function (Closure $sign) use ($world, $member): void {
            $this->confirmDetails($world, $member, $sign);
            $this->addAccount($world, $member, $sign);
        });
    }

    /**
     * @param  Closure(string): string  $sign
     *
     * @throws Rejection
     */
    private function confirmDetails(TurnWorld $world, string $member, Closure $sign): void
    {
        $company = $this->company($world);
        $input = [
            'expected_version' => $company->version, 'name' => $company->name, 'street' => 'Dlouhá', 'building_number' => '12', 'city' => 'Kolín',
            'postal_code' => '28002', 'country' => 'CZ', 'ico' => self::ICO, 'dic' => null, 'vat_payer' => false, 'registry_entry' => null,
        ];
        $id = $this->cards->raise($world, [
            'type' => 'approval',
            'payload' => ['command' => ['type' => 'set_company_details', 'input' => $input]],
            'room' => null,
        ], $member);
        $hash = $world->read(fn (): string => Proposal::query()->findOrFail($id)->payload_hash);
        $answer = ['decision' => 'approve'];
        $signed = new DeviceSignature($hash, $sign(ProposalSignature::message($world->companyId, $id, $hash, $answer)));
        self::ok($this->proposals->answer(Actor::tradesman($world->companyId, $member), $id, $answer, 'eval:'.Str::uuid7(), $signed));
        $this->background->consume();
        $this->answered->close($world, new ConversationWorldSubject($member), AssistantMode::Tradesman);
        if ($this->company($world)->ico !== self::ICO) {
            throw new RuntimeException('Údaje firmy pro `fixtures.invoices` se po souhlasu s kartou nezapsaly.');
        }
    }

    /** @param  Closure(string): string  $sign */
    private function addAccount(TurnWorld $world, string $member, Closure $sign): void
    {
        $actor = Actor::tradesman($world->companyId, $member);
        $add = AddBankAccount::direct(self::ACCOUNT, true, $this->company($world)->version);
        self::ok($this->actions->run($actor, $add, signature: $sign($add->signedMessage($actor))));
    }

    private function company(TurnWorld $world): Company
    {
        return $world->read(fn (): Company => Company::current());
    }

    private static function ok(Result $result): void
    {
        if (! $result->ok()) {
            throw new RuntimeException("Údaje firmy pro `fixtures.invoices` nešlo zapsat: {$result->reason}");
        }
    }
}
