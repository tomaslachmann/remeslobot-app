<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile\PublicProfileClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Users\Actions\RenameUser;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Tvrzení `public_profile` přes šev tahu s fake modelem (#624): model vybere údaj, hodnotu dá kód
 * z profilu řemeslníka firmy tahu a dostane ji kontrolní volání. Text píše Bára, kód do něj nic
 * nepřidá. Zakladatel: „Veřejná vizitka + vlastní nástroje (Recommended)“, „Jméno ze vzájemného
 * kontextu (Recommended)“. Otázku „Kdo ke mně přijede?“ modelem vyzkouší až #586.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/** Firma s vlastníkem; jméno, obor a region zapíše stejnými akcemi jako aplikace. */
function publicProfileCompany(string $company, ?string $owner = 'Josef Novák', ?string $trade = 'podlahy', ?string $region = 'Praha'): Company
{
    $created = Companies::create($company);
    $user = Companies::user();
    Companies::addMember($created, $user);
    if ($owner === null) {
        DB::connection(Connections::OWNER)->table('users')->where('id', $user->id)->update(['name' => '']);
    } else {
        expect(app(Actions::class)->run(Actor::user($user->id), new RenameUser($owner))->ok())->toBeTrue();
    }
    $version = CompanyContext::run($created->id, fn () => Company::current()->version);
    expect(app(Actions::class)->run(Actor::tradesman($created->id, $user->id), new SetTradeAndRegion($trade, $region, $version))->ok())->toBeTrue();

    return $created;
}

it('kontrola dostane údaj z profilu a odejde přesně text Báry', function (string $field, string $value) {
    $company = publicProfileCompany('Hájek');
    $room = ReplyTurns::room($company);
    $text = 'Jasně, to je přesně naše práce.';
    $model = FakeModel::swap([ReplyTurns::call($text, [['kind' => 'public_profile', 'field' => $field]]), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toBe([['kind' => 'public_profile', 'field' => $field, 'value' => $value]])
        ->and(Turns::outbound($company, $room))->toBe([['channel' => 'sms', 'body' => $text]])
        ->and(Turns::handoffs($company))->toBe([]);
})->with([
    'jméno' => ['tradesman_name', 'Josef Novák'],
    'obor' => ['trade', 'podlahy'],
    'region' => ['region', 'Praha'],
]);

it('jméno je totéž, které Bára vidí v místnosti, člen firmy ho nenahradí', function () {
    $company = publicProfileCompany('Hájek');
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    expect(app(Actions::class)->run(Actor::user($member->id), new RenameUser('Karel Člen'))->ok())->toBeTrue();
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([
        ReplyTurns::call('Přijede pan Novák.', [['kind' => 'public_profile', 'field' => 'tradesman_name']]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect($model->prompts()[0]->system)->toContain('"company_owner_name": "Josef Novák"')
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0]['value'])->toBe('Josef Novák');
});

it('údaj, který firma nemá, oporu nedá: chyba bez kontrolního volání a opravený pokus odejde', function (?string $owner, ?string $trade, ?string $region, string $field) {
    $company = publicProfileCompany('Hájek', $owner, $trade, $region);
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([
        ReplyTurns::call('Tohle neodejde.', [['kind' => 'public_profile', 'field' => $field]]),
        ReplyTurns::call('Na co přesně se ptáte?', [], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Na co přesně se ptáte?']);
})->with([
    'bez jména' => [null, 'podlahy', 'Praha', 'tradesman_name'],
    'bez oboru' => ['Josef Novák', null, 'Praha', 'trade'],
    'bez regionu' => ['Josef Novák', 'podlahy', null, 'region'],
]);

it('údaj mimo profil oporu nedá a hodnotu ani firmu z tvrzení kód nepoužije', function (array $claim, ?array $support) {
    $company = publicProfileCompany('Hájek');
    $other = publicProfileCompany('Malíři', 'Eva Jiná', 'malování', 'Brno');
    $claim = [...$claim, 'company_id' => $other->id];

    expect(CompanyContext::run($company->id, fn () => (new PublicProfileClaim)->support($claim, new ScriptContent([], [], [], [], []))))->toBe($support);
})->with([
    'telefon' => [['field' => 'phone'], null],
    'adresa' => [['field' => 'address'], null],
    'plátce DPH' => [['field' => 'vat_payer'], null],
    'bez údaje' => [[], null],
    'podstrčená hodnota' => [['field' => 'trade', 'value' => 'cokoli'], ['field' => 'trade', 'value' => 'podlahy']],
]);

it('údaj je jen opora: místo {claim:n} se nedoplní a chybou se dozví Bára', function () {
    $company = publicProfileCompany('Hájek');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([
        ReplyTurns::call('Přijede {claim:1}.', [['kind' => 'public_profile', 'field' => 'tradesman_name']]),
        ReplyTurns::call('Přijede pan Novák.', [['kind' => 'public_profile', 'field' => 'tradesman_name']], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toContain('se do textu nedoplňuje')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Přijede pan Novák.']);
});

it('izolace firem: tah firmy B ověřuje jen proti firmě B', function () {
    $a = publicProfileCompany('Hájek', 'Josef Novák', 'podlahy', 'Praha');
    $b = publicProfileCompany('Malíři', 'Eva Jiná', 'malování', 'Brno');
    $room = ReplyTurns::room($b);
    $model = FakeModel::swap([
        ReplyTurns::call('Malujeme v Brně.', [
            ['kind' => 'public_profile', 'field' => 'tradesman_name'],
            ['kind' => 'public_profile', 'field' => 'trade'],
            ['kind' => 'public_profile', 'field' => 'region'],
        ]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($b, $room);
    $sent = json_encode(ReplyTurns::checkCalls($model)[0]->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect(array_column(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), 'value'))->toBe(['Eva Jiná', 'malování', 'Brno'])
        ->and($sent)->not->toContain('Josef Novák')->not->toContain('podlahy')->not->toContain('Praha');
});

it('izolace firem: údaj firmy A nezaplní chybějící údaj firmy B', function () {
    publicProfileCompany('Hájek', 'Josef Novák', 'podlahy', 'Praha');
    $b = publicProfileCompany('Malíři', 'Eva Jiná', null, null);
    $room = ReplyTurns::room($b);
    $model = FakeModel::swap([
        ReplyTurns::call('Děláme podlahy.', [['kind' => 'public_profile', 'field' => 'trade']]),
        ReplyTurns::call('Na co přesně se ptáte?', [], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($b, $room);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_column(Turns::outbound($b, $room), 'body'))->toBe(['Na co přesně se ptáte?']);
});

it('mimo kontext firmy se profil nečte a tvrzení spadne, místo aby tiše nic nenašlo', function () {
    (new PublicProfileClaim)->support(['field' => 'trade'], new ScriptContent([], [], [], [], []));
})->throws(LogicException::class);

it('nástroj nabízí druh mezi tvrzeními a model vybírá jen ze tří údajů', function () {
    $schema = json_decode(app(ReplyCustomerTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $kinds = $schema['properties']['claims']['items']['anyOf'];
    $profile = array_values(array_filter($kinds, fn (array $kind) => $kind['properties']['kind']['enum'] === ['public_profile']));

    expect($profile)->toHaveCount(1)
        ->and($profile[0]['required'])->toBe(['kind', 'field'])
        ->and($profile[0]['additionalProperties'])->toBeFalse()
        ->and($profile[0]['properties']['field']['enum'])->toBe(['tradesman_name', 'trade', 'region']);
});
