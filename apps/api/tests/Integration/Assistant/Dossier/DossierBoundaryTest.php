<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\MemoryBriefs;
use App\Domain\Company\Membership;
use App\Domain\Events\CueSubject;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Recollections;
use App\Domain\Memories\Recall\Touched;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Memories;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Hranice složky (#225, tabulka testů schválená zakladatelem 5. 11. 2026): firma B proti složce
 * firmy A dostane 404, složka nikdy neobsahuje data jiné firmy a v režimu zákazníka složka není.
 * Paměť ve složce je jen ta, kterou smí slyšet posluchač myšlení (firma).
 */

uses(CleanDatabase::class);

const DOSSIER_SECRET_A = 'Klíč je pod rohožkou u firmy A.';

it('firma B proti složce firmy A dostane 404 u člověka, zakázky i firmy', function () {
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $roomA = Dossiers::room($a->company, $a->customerId);

    foreach ([[CueSubject::ROOM, $roomA], [CueSubject::JOB, $a->jobId], [CueSubject::COMPANY, $a->company->id]] as [$type, $id]) {
        expect(fn () => Dossiers::of($b->company, $type, $id))->toThrow(ModelNotFoundException::class);
    }
});

it('složka nikdy neobsahuje data jiné firmy, ani když obě firmy mají téhož zákazníka', function () {
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    Rooms::sms($a->company, '777123456', DOSSIER_SECRET_A);

    foreach ([[CueSubject::ROOM, Dossiers::room($b->company, $b->customerId)], [CueSubject::JOB, $b->jobId], [CueSubject::COMPANY, $b->company->id]] as [$type, $id]) {
        $text = Dossiers::text($b->company, $type, $id);

        expect($text)->not->toContain(DOSSIER_SECRET_A)
            ->and($text)->not->toContain($a->jobId)
            ->and($text)->not->toContain($a->customerId)
            ->and($text)->not->toContain('Hájek podlahy');
    }
    expect(Dossiers::text($a->company, CueSubject::ROOM, Dossiers::room($a->company, $a->customerId)))->toContain(DOSSIER_SECRET_A);
});

it('myšlení má složku i v anonymní místnosti; před zákazníkem ji hlídá typ `Dossier::for(ThinkingMode …)` a tah zákazníka níž (#1158)', function () {
    $a = Appointments::scene();
    $anonymous = Rooms::receive($a->company, new IncomingMessage('sms', 'test', 'anon', 'Dobrý den, kdo jste?', conversationKey: 'anon'))->roomId;

    foreach ([Dossiers::room($a->company, $a->customerId), $anonymous] as $room) {
        expect(Dossiers::text($a->company, CueSubject::ROOM, $room))->toStartWith('Složka:');
    }
});

it('firma A se vším, co složka umí, nic z toho nepustí do složky firmy B, ani řádky s ID subjektů B', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $roomA = Dossiers::room($a->company, $a->customerId);
    $roomB = Dossiers::room($b->company, $b->customerId);
    Memories::remember($a->company, 'Tajná paměť firmy A.', 'person', $a->customerId);
    // Větu „nikdy nezahajuj“ skládá druh z parametrů (#260 b3): oblast peněz ji dělá v textu složky jedinečnou.
    Rules::agree($a->company, 'never_initiate', 'person', $a->customerId, 'Tajná dohoda firmy A.', ['forbids' => true, 'topic' => 'money']);
    // Dohoda na celou firmu platí pro každý cíl, takže firmu B od ní chrání jen hranice firem (jiný druh, ať ji osobní dohoda nepřebije).
    Rules::agree($a->company, ToneKind::NAME, 'company', null, 'Tajná firemní dohoda firmy A.');
    Proposals::raise($a->company, 'notice', ['text' => 'Tajný návrh firmy A.'], $roomA);
    $appointment = $a->agreed(Appointments::slot('2026-11-11 09:00'));
    foreach ([$roomA, $roomB] as $room) {
        $turn = Turns::finished($a->company, AssistantMode::Watcher, $room);
        app(Steps::class)->record(Actor::system($a->company->id), new RecordStep(StepKind::Discarded, result: ['tool' => 'hold_appointment', 'reason' => 'secret_reason_a'], turnId: $turn), "test:{$turn}");
        DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $a->company->id, 'turn_id' => $turn, 'subject_type' => CueSubject::ROOM,
            'subject_id' => $room, 'kind' => 'silent', 'reason' => 'waiting_for_customer', 'note' => 'Tajná poznámka firmy A.', 'local_date' => '2026-11-09',
        ]);
        // Vyřízená karta firmy A, kterou řemeslník rozhodl (#1178); pod místností B ji drží jen RLS.
        $card = Proposals::id(Proposals::raise($a->company, 'question', ['kind' => 'text', 'text' => 'Tajná otázka firmy A.', 'options' => ['zítra']], $roomA));
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update([
            'subject_id' => $room, 'status' => 'answered', 'answer' => json_encode(['option' => 'Tajná odpověď firmy A.'], JSON_THROW_ON_ERROR),
            'answered_by' => $a->workerId, 'answered_at' => now(), 'outcome' => 'answered', 'settled_at' => now(),
        ]);
    }
    $full = Dossiers::text($a->company, CueSubject::ROOM, $roomA);
    $secrets = ['Tajná paměť firmy A.', 'Sama nezahajuj zprávy o penězích.', 'Tajná firemní dohoda firmy A.', 'Tajný návrh firmy A.', $appointment, 'secret_reason_a', 'Tajná poznámka firmy A.', 'Tajná otázka firmy A.'];
    foreach ($secrets as $secret) {
        expect($full)->toContain($secret);
    }

    foreach ([[CueSubject::ROOM, $roomB], [CueSubject::JOB, $b->jobId], [CueSubject::COMPANY, $b->company->id]] as [$type, $id]) {
        $text = Dossiers::text($b->company, $type, $id);
        $data = Dossiers::of($b->company, $type, $id);

        foreach ([...$secrets, $a->jobId, $a->customerId, 'Hájek podlahy'] as $secret) {
            expect($text)->not->toContain($secret);
        }
        expect($data['what_you_did'])->toBe([])->and($data['what_you_decided'])->toBe([])->and($data['memory'])->toBeEmpty()
            ->and($data['settled_cards'])->toBe([])->and($data['observations'])->toBe([]);
    }
});

it('paměť podle posluchače myšlení: o penězích do složky nejde', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $owner = (string) CompanyContext::run($a->company->id, fn () => Membership::eldestOwner($a->company->id));
    Memories::remember($a->company, 'Má psa, zvonit dvakrát.', 'person', $a->customerId);
    Memories::remember($a->company, 'Za minulou zakázku dluží 5 000 Kč.', 'person', $a->customerId, aboutMoney: true);
    // Kontrola dat: vlastník by peníze slyšel, takže chybějí kvůli posluchači, ne kvůli zápisu.
    $heardByOwner = (string) CompanyContext::run($a->company->id, fn () => app(MemoryBriefs::class)->of($a->company->id, app(Recollections::class)->about(
        MemoryAudience::member($owner), CarbonImmutable::now(), [new Touched(MemorySubject::Person, $a->customerId)],
    )));

    $memory = Dossiers::of($a->company, CueSubject::ROOM, $room)['memory'];

    expect($heardByOwner)->toContain('dluží 5 000 Kč')
        ->and($memory)->toContain('Má psa, zvonit dvakrát.')
        ->and($memory)->not->toContain('dluží 5 000 Kč');
});

it('tah v režimu zákazníka složku v kontextu nemá', function () {
    Turns::registerTestModules();
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $model = FakeModel::swap([Reply::withText('Hned se na to podívám.'), ReplyTurns::forcedFails()]);

    Turns::run($a->company, $room);

    expect($model->prompts())->not->toBeEmpty();
    foreach ($model->prompts() as $prompt) {
        expect(print_r($prompt, true))->not->toContain('Složka:');
    }
});
