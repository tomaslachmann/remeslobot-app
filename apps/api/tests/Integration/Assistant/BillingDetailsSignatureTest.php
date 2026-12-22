<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\ProposeBillingDetails\ProposeBillingDetailsTool;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Podpis podle obsahu karty fakturačních údajů zákazníka (#1572), zakladatel 25. 11. 2026: „Face ID při změně IČO“.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník IČO nemá a karta ho zapisuje | karta s podpisem; bez podpisu `signature_required`, s podpisem se zapíše |
 * | karta IČO mění, i spolu s adresou, nebo ho maže | totéž |
 * | karta nahrazuje IČO jiným | text karty řekne „staré → nové“ |
 * | karta mění jen adresu, název nebo DIČ | bez podpisu, stačí souhlas |
 * | karta posílá stejné IČO (i s mezerami, bez úvodní nuly) a mění něco jiného | bez podpisu |
 * | neplatné IČO | karta nevznikne |
 * | „jo, zapiš to“ u karty se změnou IČO | nic se nezapíše, telefon se zeptá na Face ID; po podpisu se zapíše |
 * | „jo, zapiš to“ u karty bez změny IČO | zapíše se větou |
 * | karta jen s adresou a IČO se mezitím změnilo | konflikt, novější IČO zůstane |
 * | zápis IČO mimo podepsanou kartu (parťák i s povolenou oblastí, příkaz za řemeslníka, systém firmy) | `signature_required` |
 * | člověk jiné firmy | karta nevznikne, jeho údaje se nezmění |
 */

uses(CleanDatabase::class);

const SIGNED_ICO = '08812349';

const OTHER_ICO = '27074358';

const SIGNED_ADDRESS = ['street' => 'Krátká', 'building_number' => '3', 'city' => 'Brno', 'postal_code' => '60200', 'country' => 'CZ'];

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    // Konzumenti běží i uvnitř tahu (čekání na výsledek karty): bez fake fronty by zpráva řemeslníka pustila tah v tahu.
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->novak = People::create($this->company, 'Jan Novák', '+420602111222');
    Turns::drainEvents();
    // Dosavadní údaje zákazníka: název, adresa v Praze a dané IČO.
    $this->stored = function (?string $ico): void {
        $version = People::load($this->company, $this->novak)['person']->version;
        CompanyActions::run($this->company, SetPersonBillingDetails::withoutSignature($this->novak, 'Novák stavby', new BusinessAddress('Dlouhá', '12', 'Praha', '11000', 'CZ'), $ico, null, $version));
        Turns::drainEvents();
    };
    $this->propose = function (array $input): void {
        TradesmanTurns::ask($this->scene, 'Zapiš Novákovi fakturační údaje.', [Reply::withToolCall(ProposeBillingDetailsTool::NAME, ['name' => 'Jan Novák', ...$input], id: 'call_billing'), Reply::withText('Mám to zapsat?')]);
        Turns::drainEvents();
    };
    $this->cards = fn (): array => CompanyContext::run($this->company->id, fn () => Proposal::query()->whereRaw("payload->'command'->>'type' = ?", [SetPersonBillingDetailsCommand::NAME])->get()->all());
    $this->approve = function () {
        $result = Proposals::answer($this->company, $this->scene->workerId, ($this->cards)()[0]->id, ['decision' => 'approve']);
        Turns::drainEvents();

        return $result;
    };
    $this->approveSigned = function () {
        $result = Proposals::approveSigned($this->company, $this->scene->workerId, ($this->cards)()[0]->id);
        Turns::drainEvents();

        return $result;
    };
    $this->sayYes = function (): array {
        $answer = ['proposal_id' => ($this->cards)()[0]->id, 'said' => 'Jo, zapiš to', 'answer' => ['decision' => 'approve']];

        return SentenceAnswers::turn($this, $this->scene, 'Jo, zapiš to.', Reply::withToolCall(AnswerCardTool::NAME, $answer, id: 'call_answer'));
    };
    $this->ico = fn (): ?string => People::load($this->company, $this->novak)['person']->ico;
    // Zápisy za řemeslníka; dosavadní údaje zapsal systém.
    $this->writes = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('actor_kind', 'tradesman')
        ->whereIn('command_type', [SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class])->get(['command_type', 'outcome'])->map(fn (object $row) => [$row->command_type, $row->outcome])->all());
});

afterEach(fn () => Turns::repairInserts());

it('karta, která zákazníkovi zapisuje, mění nebo maže IČO, se zapíše až s podpisem', function (?string $before, array $input, ?string $after) {
    ($this->stored)($before);

    ($this->propose)($input);
    $signature = ($this->cards)()[0]->requires_signature;
    $unsigned = ($this->approve)();
    $untouched = [($this->ico)(), ($this->writes)()];
    $signed = ($this->approveSigned)();

    expect($signature)->toBeTrue()
        ->and([$unsigned->outcome, $unsigned->rejectionCode('')])->toBe([Outcome::Rejected, 'signature_required'])
        ->and($untouched)->toBe([$before, []])
        ->and($signed->ok())->toBeTrue()
        ->and(($this->ico)())->toBe($after)
        ->and(($this->writes)())->toBe([[SetSignedPersonBillingDetails::class, 'ok']]);
})->with([
    'nové IČO' => [null, ['billing_name' => 'Novák stavby', 'ico' => SIGNED_ICO], SIGNED_ICO],
    'jiné IČO' => [SIGNED_ICO, ['billing_name' => 'Novák stavby', 'ico' => OTHER_ICO], OTHER_ICO],
    'jiné IČO i adresa' => [SIGNED_ICO, ['billing_name' => 'Novák stavby', 'address' => SIGNED_ADDRESS, 'ico' => OTHER_ICO], OTHER_ICO],
    'smazané IČO' => [SIGNED_ICO, ['billing_name' => 'Novák stavby'], null],
]);

it('karta, která IČO nemění, se zapíše souhlasem bez podpisu', function (?string $ico, array $input, string $column, string $value) {
    ($this->stored)($ico);

    ($this->propose)($input);
    $signature = ($this->cards)()[0]->requires_signature;
    $result = ($this->approve)();

    expect($signature)->toBeFalse()
        ->and($result->ok())->toBeTrue()
        ->and(People::load($this->company, $this->novak)['person']->{$column})->toBe($value)
        ->and(($this->ico)())->toBe($ico)
        ->and(($this->writes)())->toBe([[SetPersonBillingDetails::class, 'ok']]);
})->with([
    'jen adresa, zákazník bez IČO' => [null, ['billing_name' => 'Novák stavby', 'address' => SIGNED_ADDRESS], 'billing_city', 'Brno'],
    'jen adresa, stejné IČO' => [SIGNED_ICO, ['billing_name' => 'Novák stavby', 'address' => SIGNED_ADDRESS, 'ico' => SIGNED_ICO], 'billing_city', 'Brno'],
    'jen název, stejné IČO s mezerami' => [SIGNED_ICO, ['billing_name' => 'Stavby Lipová s.r.o.', 'ico' => '088 12 349'], 'billing_name', 'Stavby Lipová s.r.o.'],
    'jen název, stejné IČO bez úvodní nuly' => [SIGNED_ICO, ['billing_name' => 'Stavby Lipová s.r.o.', 'ico' => '8812349'], 'billing_name', 'Stavby Lipová s.r.o.'],
    'jen DIČ, stejné IČO' => [SIGNED_ICO, ['billing_name' => 'Novák stavby', 'ico' => SIGNED_ICO, 'dic' => 'CZ7801011234'], 'dic', 'CZ7801011234'],
]);

it('karta, která IČO nahrazuje jiným, řekne staré i nové', function () {
    ($this->stored)(SIGNED_ICO);

    ($this->propose)(['billing_name' => 'Novák stavby', 'ico' => OTHER_ICO]);

    expect(($this->cards)()[0]->payload['text'])->toContain('Mění se IČO: '.SIGNED_ICO.' → '.OTHER_ICO.'.');
});

it('neplatné IČO kartu nezaloží a zapsané zůstane', function () {
    ($this->stored)(SIGNED_ICO);

    ($this->propose)(['billing_name' => 'Novák stavby', 'ico' => '27074359']);

    expect(($this->cards)())->toBe([])
        ->and(($this->ico)())->toBe(SIGNED_ICO);
});

it('souhlas větou s kartou, která mění IČO, počká na podpis v telefonu', function () {
    ($this->stored)(SIGNED_ICO);
    ($this->propose)(['billing_name' => 'Novák stavby', 'ico' => OTHER_ICO]);

    $results = ($this->sayYes)();

    expect($results)->toBe([[AnswerCardTool::SIGNATURE_REQUESTED, false]])
        ->and([($this->ico)(), ($this->writes)()])->toBe([SIGNED_ICO, []])
        ->and(($this->approveSigned)()->ok())->toBeTrue()
        ->and(($this->ico)())->toBe(OTHER_ICO);
});

it('souhlas větou s kartou, která IČO nemění, údaje zapíše bez podpisu', function () {
    ($this->stored)(SIGNED_ICO);
    ($this->propose)(['billing_name' => 'Novák stavby', 'address' => SIGNED_ADDRESS, 'ico' => SIGNED_ICO]);

    ($this->sayYes)();

    expect(($this->writes)())->toBe([[SetPersonBillingDetails::class, 'ok']])
        ->and(People::load($this->company, $this->novak)['person']->billing_city)->toBe('Brno');
});

it('karta jen s adresou nevrátí IČO, které se mezitím změnilo', function () {
    ($this->stored)(SIGNED_ICO);
    ($this->propose)(['billing_name' => 'Novák stavby', 'address' => SIGNED_ADDRESS, 'ico' => SIGNED_ICO]);
    ($this->stored)(OTHER_ICO);

    ($this->approve)();

    expect(($this->ico)())->toBe(OTHER_ICO)
        ->and(($this->cards)()[0]->outcome?->value)->not->toBe('approved');
});

it('mimo podepsanou kartu IČO nezmění parťák, nepodepsaný příkaz za řemeslníka ani systém; adresu ano', function (Closure $actor) {
    ($this->stored)(SIGNED_ICO);
    $version = People::load($this->company, $this->novak)['person']->version;
    // Aktér dřív než `Actions`: povolená oblast se musí nainstalovat, než se sestaví politika rizika.
    $acting = $actor($this->company->id, $this->scene->workerId, $this->novak);
    $write = fn (?string $ico, string $key) => app(Actions::class)->run($acting, new SetPersonBillingDetails($this->novak, 'Novák stavby', new BusinessAddress(...array_values(SIGNED_ADDRESS)), $ico, null, $version), $key);

    $codes = [$write(OTHER_ICO, 'other')->rejectionCode(''), $write(null, 'none')->rejectionCode('')];
    $untouched = ($this->ico)();
    $same = $write(SIGNED_ICO, 'same');

    expect($codes)->toBe(['signature_required', 'signature_required'])
        ->and($untouched)->toBe(SIGNED_ICO)
        ->and($same->ok())->toBeTrue();
})->with([
    'parťák s povolenou oblastí' => [function (string $company, string $user, string $person): Actor {
        GrantedAreas::install(true);

        return GateCeiling::under(Actor::assistantFor($company, $user), SetPersonBillingDetails::class, $person);
    }],
    'příkaz za řemeslníka bez podpisu' => [fn (string $company, string $user) => Actor::tradesman($company, $user)->under(VerdictCeiling::explicit())],
    'systém firmy' => [fn (string $company) => Actor::system($company)],
]);

it('karta firmy A na člověka firmy B nevznikne a jeho IČO se nezmění', function () {
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Jana Horáková', '+420777555444');
    $version = People::load($other, $foreign)['person']->version;
    $input = SetPersonBillingDetailsCommand::input($foreign, $version, BillingDetails::told('Horáková s.r.o.', null, SIGNED_ICO, null));

    $result = Proposals::raise($this->company, 'approval', ['command' => ['type' => SetPersonBillingDetailsCommand::NAME, 'input' => $input]], Proposals::room($this->company));

    expect([$result->outcome, $result->rejectionCode('')])->toBe([Outcome::Rejected, 'invalid_payload'])
        ->and(($this->cards)())->toBe([])
        ->and(People::load($other, $foreign)['person']->ico)->toBeNull();
});
