<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Odložený peněžní příkaz se skutečným podpisem (#275): řemeslník podepíše souhlas, exekutor z logu
 * spustí příkaz za něj a vnitřní akce ověří tentýž uložený podpis klíčem zařízení. Sleva a dobropis
 * tudy jdou i po povolení oblasti: Bára navrhne, řemeslník podepíše.
 */

// Exekutor je konzument logu: vidí jen commitnuté události, proto bez obalující transakce.
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->company = Companies::two()[0];
    $this->user = Proposals::tradesman($this->company);
    $this->key = DeviceKey::registeredFor($this->user);
    $this->approval = Proposals::approval($this->company, Proposals::room($this->company), ['type' => 'test_money', 'input' => []]);
    $this->hash = Proposals::load($this->company, $this->approval)->payload_hash;
    $this->signature = $this->key->sign(ProposalSignature::message($this->company->id, $this->approval, $this->hash, ['decision' => 'approve']));
});

function signedCommandInvocation(mixed $test): object
{
    return CompanyContext::run($test->company->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$test->approval}:command")->first());
}

it('vnitřní akce příkazu ověří tentýž podpis souhlasu a provede se za řemeslníka', function () {
    GrantedAreas::install(true);

    $answer = Proposals::answer($this->company, $this->user, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $this->signature));
    app(EventConsumers::class)->run();

    expect($answer->ok())->toBeTrue()
        ->and(signedCommandInvocation($this))->outcome->toBe('ok')->actor_kind->toBe('tradesman')->actor_id->toBe($this->user);
});

it('zařízení odhlášené mezi souhlasem a provedením příkaz neprovede', function () {
    Proposals::answer($this->company, $this->user, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $this->signature));
    $this->key->revoke($this->user);

    app(EventConsumers::class)->run();

    expect(signedCommandInvocation($this))->outcome->toBe('rejected_signature');
});

/*
 * Příkaz s podpisem běží jen za toho, kdo souhlasil (#1633, review S2): podpis patří jeho zařízení. Modul, který by
 * vrátil jiného uživatele nebo řemeslníka jiné firmy, exekutor nepustí a nic se neprovede.
 */
it('podepsaný příkaz za jiného uživatele nebo za řemeslníka jiné firmy exekutor nepustí', function (Closure $other) {
    Exceptions::fake();
    [$otherUser, $otherCompany] = [Companies::user()->id, Companies::create('Dvořák elektro')->id];
    $actor = fn (ApprovedCommand $command): Actor => $other($command, $otherUser, $otherCompany);
    $executed = new ArrayObject;
    $module = new class($actor, $executed) implements DeferredCommand
    {
        public function __construct(private Closure $actor, private ArrayObject $executed) {}

        public function name(): string
        {
            return 'test_other_signer';
        }

        public function validate(array $input, SubjectRef $subject): void {}

        public function requiresSignature(): bool
        {
            return true;
        }

        public function actor(ApprovedCommand $command): Actor
        {
            return ($this->actor)($command);
        }

        public function execute(Actor $actor, ApprovedCommand $command): Result
        {
            $this->executed->append($actor);

            return new Result(Outcome::Ok, null);
        }
    };
    app()->bind('test.test_other_signer', fn () => $module);
    app()->tag(['test.test_other_signer'], ProposalsServiceProvider::COMMANDS);
    foreach ([ProposalTypes::class, DeferredCommands::class] as $registry) {
        app()->forgetInstance($registry);
    }
    $approval = Proposals::approval($this->company, Proposals::room($this->company), ['type' => 'test_other_signer', 'input' => []]);
    $hash = Proposals::load($this->company, $approval)->payload_hash;
    $signature = $this->key->sign(ProposalSignature::message($this->company->id, $approval, $hash, ['decision' => 'approve']));

    Proposals::answer($this->company, $this->user, $approval, ['decision' => 'approve'], new DeviceSignature($hash, $signature));
    app(EventConsumers::class)->run();

    expect($executed->getArrayCopy())->toBe([])
        ->and(Proposals::load($this->company, $approval)->settled_at)->toBeNull()
        ->and(array_map(fn (Throwable $e) => $e->getPrevious()?->getMessage(), Exceptions::reported()))
        ->toBe(['Příkaz test_other_signer vyžaduje podpis, musí běžet za toho, kdo souhlasil.']);
})->with([
    'jiný uživatel' => [fn (ApprovedCommand $command, string $otherUser) => Actor::user($otherUser)],
    'řemeslník jiné firmy' => [fn (ApprovedCommand $command, string $otherUser, string $otherCompany) => Actor::tradesman($otherCompany, $command->approvedBy)],
]);
