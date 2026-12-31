<?php

use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WriteCustomer\About\MessageJob;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\SaidAgreements;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Vlastní text Báry z rozhovoru s řemeslníkem a dohody na rozsahu zakázky (#2537; scénáře 14, 15 a 23 přílohy ADR 0051).
 * Zpráva „napiš Novákové“ žádný záznam nenese: může se týkat kterékoli její otevřené zakázky. O úkonu rozhodují dohody
 * jednou, nad celým úkonem (`OwnTextAgreement`).
 *
 * | Zpráva | Dohody | Co se stane |
 * |---|---|---|
 * | bez zakázky (14) | zprávy „dej vědět“ (firma), na zakázce Koupelna nepiš | jedna karta výjimky: znění, zakázka s dohodou a že to není jisté; „ano“ pustí jen tuhle zprávu, dohoda platí dál |
 * | zrušení termínu bez konkrétního termínu, i po „ano“ ke zprávě | totéž | karta nevznikne, termíny zůstanou |
 * | s `job_id` jiné její zakázky | totéž | karta se zněním, dohodou i s její zakázkou a se zakázkou zprávy („U zakázky Koupelna jsme si řekli: … Píšu o zakázce Kuchyň.“): zakázku Bára jen navrhuje, potvrdí ji řemeslník |
 * | s `job_id` zakázky | žádná dohoda na jiné zakázce | odejde |
 * | s `job_id` zakázky se zákazem | totéž | karta se zeptá, jestli má odejít jen tahle jedna, a řekne zakázku |
 * | s `job_id` zakázky jiného zákazníka | totéž | chyba volání, nic neodejde |
 * | bez zakázky, o Koupelně i s `job_id` jiné zakázky (15) | zprávy „dej vědět“ (firma), na zakázce Koupelna „zeptej se“ | karta se zněním a důvodem; u navržené zakázky i s ní |
 * | s `job_id` zakázky, se kterou jsou dohody mírnější než bez ní | zákaz u Novákové a povolení na Kuchyni; „zeptej se“ firmy a „jednej sama“ na Kuchyni | karta se zněním, důvodem a zakázkou; po schválení odejde s potvrzenou zakázkou |
 * | karta výjimky, potom zákaz na další zakázce, potom schválení | zákaz na Koupelně, pak na Kuchyni | nic neodejde, karta řekne i ten a zeptá se znovu |
 * | karta zprávy bez zakázky, potom zákaz na Koupelně, potom schválení | „zeptej se“ na Koupelně | nic neodejde: schválení rozhoduje nad týmž úkonem jako nástroj |
 * | s `job_id` zakázky zákazníka, za kterého příjemce píše | Nováková je kontaktní osobou jeho zakázky | odejde se zakázkou |
 * | příjemkyně je zákaznice a zároveň kontaktní osoba zákazníka s „zeptej se“ | „zeptej se“ u toho zákazníka | karta (samostatnost se ptá na všechny lidi úkonu) |
 */

uses(CleanDatabase::class);

const OWN_JOB_SCOPE_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky, ať to pan Hájek může nacenit.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    $this->default = Rules::messagesDefault($this->scene->company);
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    $this->bathroom = Jobs::create($this->scene->company, $this->novakova['person'], 'Koupelna');
    $this->kitchen = Jobs::create($this->scene->company, $this->novakova['person'], 'Kuchyň');
    foreach ([$this->bathroom, $this->kitchen, $this->scene->jobId] as $job) {
        BlindFake::knows($job, 'zakázku by Bára našla přes search_records; hledání tu test nehraje');
    }
    $this->write = fn (?string $job, string $id = 'call_write'): Closure => WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => OWN_JOB_SCOPE_TEXT, 'job_id' => $job], $id);
    $this->bodies = fn (): array => array_map(fn ($message) => $message->body, WriteCustomerScene::sent($this->scene));
    $this->approvals = fn (): array => array_values(array_filter(Outbound::proposals($this->scene->company), fn (Proposal $card) => $card->type === 'approval'));
    // Řemeslník kartu schválí a exekutor ji provede; vrátí kartu po provedení.
    $this->approve = function (Proposal $card): Proposal {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
        WriteCustomerScene::drain();

        return Proposals::load($this->scene->company, $card->id);
    };
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

// Zakladatel 30. 12. 2026: „Scénář 14 schvaluji jako jednu kartu s jednorázovým souhlasem“.
it('scénář 14: zprávu bez zakázky zákaz na jedné z otevřených zakázek dá na jednu kartu výjimky; „ano“ pustí jen ji, „ne“ nic', function (string $decision, array $sent) {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    $nothing = ($this->bodies)();
    [$card] = $cards = ($this->approvals)();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => $decision]);
    WriteCustomerScene::drain();
    $after = ($this->bodies)();
    TradesmanTurns::ask($this->scene, 'Ozvi se jí ještě kvůli barvě.', [($this->write)(null, 'call_next'), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();

    expect($nothing)->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($card->payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Mám poslat jen tuhle jednu zprávu? U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ Nevím jistě, jestli se zpráva týká právě jí.')
        // Podle `released` ukáže telefon „Poslat tuhle“ a „Neposílat“.
        ->and($card->payload['command']['input']['reply'])->toMatchArray(['text' => OWN_JOB_SCOPE_TEXT, 'released' => true])->not->toHaveKey('job_id')
        ->and($after)->toBe($sent)
        // Dohoda platí dál: další zpráva se ptá znovu.
        ->and(($this->bodies)())->toBe($sent)
        ->and(($this->approvals)())->toHaveCount(2);
})->with(['poslat' => ['approve', [OWN_JOB_SCOPE_TEXT]], 'neposílat' => ['decline', []]]);

it('scénář 14: zákazy na víc zakázkách řekne jedna karta všechny a „ano“ je pro tu zprávu pustí', function () {
    foreach ([$this->bathroom, $this->kitchen] as $job) {
        Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]));
    }

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();

    expect($card->payload['text'])->toContain(' U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“')->toContain(' U zakázky Kuchyň jsme si řekli: „Sama nezahajuj zprávy.“')->toEndWith(OwnTextCardNote::UNCERTAIN[1])
        ->and(($this->approve)($card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT]);
});

it('zákaz u zákazníka a na jedné z jeho zakázek: karta řekne oba, každý po svém', function () {
    DB::connection('pgsql_owner')->table('persons')->where('id', $this->novakova['person'])->update(['gender' => 'female']);
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->novakova['person'], Rules::COMPOSED, ['forbids' => true]));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();

    expect($card->payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Podle naší dohody „Sama nezahajuj zprávy.“ jí sama nepíšu. Mám poslat jen tuhle jednu zprávu? U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ Nevím jistě, jestli se zpráva týká právě jí.')
        ->and(ReplyTurns::results($model)[0][0])->toContain(sprintf(CustomerCard::BAN, '„Sama nezahajuj zprávy.“'))
        ->and(($this->approve)($card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT]);
});

it('zákaz, který přibude po kartě výjimky, „ano“ na starou kartu nepustí: nic neodejde a karta se zeptá znovu i s ním', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();
    $options = fn (): AnswerOptions => CompanyContext::run($this->scene->company->id, fn (): AnswerOptions => app(ApprovalType::class)->answerOptions(Proposal::query()->findOrFail($card->id)));
    $answer = fn (array $answer): Result => Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, $answer);
    $before = $options();
    $later = Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->kitchen, Rules::COMPOSED, ['forbids' => true]));

    $refused = $answer(['decision' => 'approve']);
    WriteCustomerScene::drain();
    $nothing = ($this->bodies)();
    $after = $options();

    expect([$before->because, $before->choices[0]])->toBe([null, ['decision' => 'approve', 'send_at' => 'now']])
        ->and($refused->rejectionCode(''))->toBe('rule_crossing_changed')
        ->and($nothing)->toBe([])
        ->and($after->because)->toBe('U zakázky Kuchyň jsme si řekli: „Sama nezahajuj zprávy.“')
        ->and($after->choices[0])->toBe(['decision' => 'approve', 'releases' => [$later], 'send_at' => 'now'])
        ->and($answer(['decision' => 'decline', 'releases' => [$later]])->rejectionCode(''))->toBe('invalid_answer')
        ->and($answer($after->choices[0])->ok())->toBeTrue();
    WriteCustomerScene::drain();
    expect(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT]);
});

it('navržená zakázka a zákaz na jiné: karta výjimky řekne obě a „ano“ zprávu o té zakázce pustí', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();

    expect($card->payload['text'])->toEndWith('Mám poslat jen tuhle jednu zprávu? U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ Píšu o zakázce Kuchyň.')
        ->and($card->payload['command']['input']['reply'])->toMatchArray(['released' => true, 'job_confirmed' => 'card'])
        ->and(($this->approve)($card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn ($message) => [$message->body, $message->job_id], WriteCustomerScene::sent($this->scene)))->toBe([[OWN_JOB_SCOPE_TEXT, strtolower($this->kitchen)]]);
});

// Kartu za člena může schválit i dohoda; ta zakázku, kterou navrhla Bára, nepotvrdí.
it('zakázku zprávy potvrdí záznam, nebo člen na kartě, která ji řekla; dohoda ne', function (?string $by, ?Consent $consent, bool $confirmed) {
    expect(ReplyRoute::jobConfirmed(['reply' => ['kind' => 'own_text', ...($by === null ? [] : ['job_confirmed' => $by])]], $consent))->toBe($confirmed);
})->with([
    'záznam, bez souhlasu' => ['record', null, true],
    'záznam, dohoda' => ['record', Consent::Agreement, true],
    'karta, člen' => ['card', Consent::Member, true],
    'karta, výjimka člena' => ['card', Consent::MemberException, true],
    'karta, dohoda' => ['card', Consent::Agreement, false],
    'karta, zatím bez souhlasu' => ['card', null, false],
    'karta ji neřekla, člen' => [null, Consent::Member, false],
]);

// Dohoda o dokumentech pouští dokument, ne zprávu proti zákazu: kartu výjimky za řemeslníka neschválí.
it('kartu výjimky se zprávou s dokumentem dohoda o dokumentech neschválí', function (bool $released) {
    $reply = ['kind' => 'own_text', 'text' => OWN_JOB_SCOPE_TEXT, 'claims' => [['kind' => 'paper', 'paper_id' => (string) Str::uuid7(), 'version_id' => (string) Str::uuid7()]], ...($released ? ['released' => true, 'released_rules' => [(string) Str::uuid7()]] : [])];

    expect(app(OwnTextReply::class)->grantedActions($reply))->toHaveCount($released ? 0 : 1);
})->with(['obyčejná karta' => false, 'karta výjimky' => true]);

// Souhlas se zprávou neurčí, kterého termínu se týká úkon, který konkrétní termín potřebuje.
it('zrušení termínu výjimka u zprávy nenahradí: bez konkrétního termínu karta nevznikne a termíny zůstanou', function (Closure $input) {
    $agreed = fn (string $job, string $time): string => (new Appointments($this->scene->company, $this->scene->workerId, $this->novakova['person'], $job))->agreed(Appointments::slot($time));
    $appointments = [$agreed($this->bathroom, '2026-11-11 09:00'), $agreed($this->kitchen, '2026-11-12 09:00')];
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    ($this->approve)(($this->approvals)()[0]);

    $model = TradesmanTurns::ask($this->scene, 'Novákové zruš termín.', [
        Reply::withToolCall(CancelAppointmentTool::NAME, ['said' => 'zruš', 'text' => 'Termín {time:1} rušíme.', ...$input($this)], id: 'call_cancel'),
        Reply::withText('Který termín mám zrušit?'),
    ]);
    WriteCustomerScene::drain();

    expect(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT])
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(($this->approvals)())->toHaveCount(1)
        ->and(array_map(fn (string $id): AppointmentState => $this->scene->load($id)->state, $appointments))->toBe([AppointmentState::Agreed, AppointmentState::Agreed]);
})->with([
    'bez termínu' => [fn (object $test): array => []],
    'místo termínu zakázka' => [fn (object $test): array => ['appointment_id' => $test->bathroom]],
]);

it('zprávu se zakázkou pošle Bára sama, když na žádné jiné zakázce zákazníka přísnější dohoda není', function () {
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    expect(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT])
        ->and(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'))->toBe([]);
});

it('zprávu o zakázce se zákazem zákaz drží a jeho puštění se ptá karta, která tu zakázku řekne; job_id zakázky jiného zákazníka je chyba volání', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    DB::connection('pgsql_owner')->table('persons')->where('id', $this->novakova['person'])->update(['gender' => 'female']);

    $foreign = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové.', [($this->write)($this->scene->jobId, 'call_foreign'), Reply::withText('Nešlo to.')]);
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli koupelně.', [($this->write)($this->bathroom), Reply::withText('Podle dohody jí o koupelně sama nepíšu. Mám poslat jen tuhle?')]);
    WriteCustomerScene::drain();
    $nothing = ($this->bodies)();
    $cards = ($this->approvals)();

    expect(ReplyTurns::results($foreign))->toBe([[MessageJob::OTHER, true]])
        ->and($nothing)->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Podle naší dohody „Sama nezahajuj zprávy.“ jí sama nepíšu. Mám poslat jen tuhle jednu zprávu? Zakázka: Koupelna.')
        ->and(($this->approve)($cards[0])->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT]);
});

it('scénář 15: „zeptej se“ na jedné z otevřených zakázek dá zprávu na kartu s důvodem, ať je bez zakázky, o ní, nebo o jiné zakázce, kterou navrhla Bára', function (?string $job, string $note) {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->bathroom, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)($job === null ? null : $this->{$job}), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    $approvals = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(($this->bodies)())->toBe([])
        ->and($approvals)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($approvals[0]))->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf($note, '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'));
})->with([
    'bez zakázky' => [null, sprintf(SaidAgreements::OF_JOB, 'Koupelna', '%s')],
    'o zakázce s „zeptej se“: Bára ji jen navrhuje' => ['bathroom', SaidAgreements::ASKED.sprintf(OwnTextCardNote::JOB, 'Koupelna')],
    // Dohoda patří Koupelně, zpráva je o Kuchyni; karta řekne obě zakázky.
    'o jiné zakázce: Bára ji jen navrhuje' => ['kitchen', sprintf(SaidAgreements::OF_JOB, 'Koupelna', '%s').sprintf(OwnTextCardNote::ABOUT, 'Kuchyň')],
]);

// Zakladatel 27. 12. 2026: „Říct obě zakázky (Recommended)“: dohodu zakázky zprávy a dohodu jiné zakázky karta nesmíchá.
it('karta s potvrzením zakázky řekne zvlášť dohodu zakázky zprávy a dohody jiných zakázek s jejich názvem', function () {
    $terrace = Jobs::create($this->scene->company, $this->novakova['person'], 'Terasa');
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->kitchen, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $terrace, Rules::COMPOSED, ['forbids' => true]));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Připravila jsem ti ji k potvrzení.')]);
    WriteCustomerScene::drain();

    [$card] = ($this->approvals)();
    expect($card->payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Mám poslat jen tuhle jednu zprávu?'
        .' U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ U zakázky Terasa jsme si řekli: „Sama nezahajuj zprávy.“ Píšu o zakázce Kuchyň.');
});

// Schválení karty skládá týž úkon jako nástroj, takže zprávu bez zakázky
// zastaví i zákaz, který mezitím přibyl na některé otevřené zakázce zákazníka.
it('schválení karty se zprávou bez zakázky nic nepustí, když mezitím přibyl zákaz na jedné z otevřených zakázek', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->bathroom, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $approved = ($this->approve)($card);

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->bodies)())->toBe([]);
});

// Zakázku navrhla Bára; odemkla by povolení, které bez ní neplatí, tak ji potvrzuje řemeslník.
it('zprávu se zakázkou, se kterou jsou dohody mírnější než bez ní, potvrdí řemeslník na kartě a po schválení odejde s tou zakázkou', function (Closure $agree, string $reason) {
    $agree($this);

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Připravila jsem ti ji k potvrzení.')]);
    WriteCustomerScene::drain();
    $nothing = ($this->bodies)();
    $cards = ($this->approvals)();
    $approved = ($this->approve)($cards[0]);

    expect($nothing)->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf(SaidAgreements::ASKED, "„{$reason}“").sprintf(OwnTextCardNote::JOB, 'Kuchyň'))
        ->and($approved->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn ($message) => [$message->body, $message->job_id], WriteCustomerScene::sent($this->scene)))->toBe([[OWN_JOB_SCOPE_TEXT, strtolower($this->kitchen)]]);
})->with([
    'zákaz u zákaznice, povolení psát o Kuchyni' => [function (object $test): void {
        Rules::id(Rules::agree($test->scene->company, 'never_initiate', 'person', $test->novakova['person'], Rules::COMPOSED, ['forbids' => true]));
        Rules::id(Rules::agree($test->scene->company, 'never_initiate', 'job', $test->kitchen, Rules::COMPOSED, ['forbids' => false]));
    }, 'Sama nezahajuj zprávy.'],
    // Ani povolení, u kterého řemeslník řekl „jednej sama“ i proti té dohodě, zakázku od modelu nepotvrdí (#2470).
    '„zeptej se“ u zákaznice, „ve všem jednej sama“ o Kuchyni s vyřešeným střetem' => [function (object $test): void {
        $ask = Rules::id(Rules::agree($test->scene->company, 'autonomy', 'person', $test->novakova['person'], Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
        Rules::written($test->scene->company, 'autonomy', 'job', $test->kitchen, ['level' => 'act'], settles: [$ask]);
    }, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.'],
    '„zeptej se“ firmy, „jednej sama“ o Kuchyni' => [function (object $test): void {
        Rules::id(Rules::agree($test->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $test->default));
        Rules::id(Rules::agree($test->scene->company, 'autonomy', 'job', $test->kitchen, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));
    }, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.'],
]);

// Zakázka zprávy patří někomu z lidí zprávy, ne jen příjemci (#137).
it('zprávu kontaktní osobě o zakázce zákazníka, za kterého píše, nástroj přijme a odejde s tou zakázkou', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();

    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli té podlaze.', [($this->write)($this->scene->jobId), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_map(fn ($message) => [$message->body, $message->job_id], WriteCustomerScene::sent($this->scene)))->toBe([[OWN_JOB_SCOPE_TEXT, strtolower($this->scene->jobId)]]);
});

// Zakladatel 27. 12. 2026: „Karta, jako u zákazů (Recommended)“: samostatnost se ptá na všechny lidi
// úkonu, tedy i na zákazníka, za kterého příjemkyně píše; dřív rozhodovala jen dohoda příjemce a zákazníka místnosti.
it('zpráva zákaznici, která je i kontaktní osobou zákazníka s „zeptej se“, jde na kartu', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();

    $cards = ($this->approvals)();
    expect(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?');
});

// Povolení musí pokrýt všechny lidi úkonu: dohoda jen u příjemkyně zprávu nepustí, když píše i za zákazníka bez dohody.
it('povolení jen u příjemkyně, která píše i za jiného zákazníka, zprávu samo nepustí: jde na kartu', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    expect(CompanyActions::run($this->scene->company, new EndRule($this->default), actor: Rules::tradesman($this->scene->company))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->novakova['person'], Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();

    $cards = ($this->approvals)();
    expect(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?');
});

// Schválení karty rozhoduje nad lidmi zprávy jako nástroj: fronta by zákaz zákazníka, za kterého příjemkyně píše, neviděla.
it('schválení karty nic nepustí, když mezitím přibyl zákaz u zákazníka, za kterého příjemkyně píše', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]));

    $approved = ($this->approve)($card);

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->bodies)())->toBe([]);
});
