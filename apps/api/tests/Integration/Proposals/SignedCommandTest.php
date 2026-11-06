<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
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
