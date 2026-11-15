<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Events\CueSubject;
use App\Domain\Memories\MemoryAudience;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Hranice složky (#225, tabulka testů schválená zakladatelem 5. 11. 2026): firma B proti složce
 * firmy A dostane 404, složka nikdy neobsahuje data jiné firmy a v režimu zákazníka složka není.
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

it('složka před zákazníkem není: posluchač zákazník ji nedostane', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);

    expect(fn () => Dossiers::text($a->company, CueSubject::ROOM, $room, MemoryAudience::customer($a->customerId)))
        ->toThrow(LogicException::class, 'před zákazníkem není');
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
