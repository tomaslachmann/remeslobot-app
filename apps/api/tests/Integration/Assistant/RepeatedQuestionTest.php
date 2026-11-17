<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tabulka testů #226, řádek „čeká otázka druhu X k Novákovi, fake model chce další otázku druhu X“:
 * opakování téže otázky zastaví kód, ne model. Šev 3 (tah s fake modelem): druhá stejná otázka k témuž
 * subjektu je odmítnutá ve výsledku nástroje s důvodem, jiná otázka projde (#345 Q1). Šev 1 (akce
 * `RaiseProposal`): pod klíčem skupiny smí čekat jen jeden návrh, po vyřízení jde položit znovu.
 */

uses(CleanDatabase::class);

const REPEATED_QUESTION = 'Odvezeš starý kotel?';

/** Tah zákazníka Nováka po jeho zprávě `$text`; vrátí model tahu. */
function novakTurn(Company $company, string $text, array $replies): FakeModel
{
    $room = (string) Rooms::sms($company, '+420777123456', $text)->roomId;
    $model = FakeModel::swap($replies);
    Turns::run($company, $room);

    return $model;
}

/** @return list<string> znění textových otázek firmy od nejstarší */
function askedTexts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Proposal $proposal) => $proposal->payload['text'] ?? null)->all());
}

function grouped(string $room, string $groupKey): RaiseProposal
{
    return new RaiseProposal('question', RoomSubject::NAME, $room, ['kind' => 'text', 'text' => REPEATED_QUESTION], (string) Str::uuid7(), groupKey: $groupKey);
}

it('čeká otázka k Novákovi a model chce tutéž znovu: odmítnuto s důvodem ve výsledku nástroje, jiná otázka projde', function () {
    $a = Companies::create('Hájek instalatérství');
    novakTurn($a, 'Odvezete starý kotel?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => REPEATED_QUESTION], id: 'call_first'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);

    $model = novakTurn($a, 'A můžu platit kartou?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => REPEATED_QUESTION], id: 'call_again'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu platit kartou?'], id: 'call_card'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    $results = ReplyTurns::results($model);

    expect(askedTexts($a))->toBe([REPEATED_QUESTION, 'Můžu platit kartou?'])
        ->and($results[0][1])->toBeTrue()
        ->and($results[0][0])->toContain('Otázku nešlo položit', 'Stejný návrh už na řemeslníka čeká')
        ->and($results[1][1])->toBeFalse()
        ->and($results[1][0])->toContain(AskTradesmanTool::ASKED);
});

it('tutéž otázku k jinému subjektu pojistka nezastaví', function () {
    $a = Companies::create('Hájek instalatérství');
    novakTurn($a, 'Odvezete starý kotel?', [Reply::withToolCall(AskTradesmanTool::NAME, ['question' => REPEATED_QUESTION], id: 'call_novak'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    $room = (string) Rooms::sms($a, '+420602111222', 'Odvezete i můj kotel?')->roomId;
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['question' => REPEATED_QUESTION], id: 'call_other'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(askedTexts($a))->toBe([REPEATED_QUESTION, REPEATED_QUESTION]);
});

it('akce RaiseProposal: pod klíčem skupiny čeká nejvýš jeden návrh, i s nabídkou zrušení; po vyřízení jde položit znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $first = Proposals::id(Proposals::send($a, grouped($room, 'boiler')));

    $again = Proposals::send($a, grouped($room, 'boiler'));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $first)->update(['status' => ProposalStatus::CancelOffered->value, 'cancel_offered_at' => now()]);
    $cancelOffered = Proposals::send($a, grouped($room, 'boiler'));
    $answered = Proposals::answer($a, Proposals::tradesman($a), $first, ['text' => 'Odvezu.']);
    $afterAnswer = Proposals::send($a, grouped($room, 'boiler'));
    $otherKey = Proposals::send($a, grouped($room, 'boiler-removal'));

    expect([$again->rejectionCode('none'), $cancelOffered->rejectionCode('none')])->toBe([RaiseProposal::ALREADY_PENDING, RaiseProposal::ALREADY_PENDING])
        ->and([$answered->ok(), $afterAnswer->ok(), $otherKey->ok()])->toBe([true, true, true]);
});

it('návrh bez klíče skupiny pojistka nehlídá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);

    expect([Proposals::question($a, $room) !== '', Proposals::question($a, $room) !== ''])->toBe([true, true])
        ->and(CompanyContext::run($a->id, fn () => Proposal::query()->count()))->toBe(2);
});

it('částečný unikátní index drží jeden čekající návrh pod klíčem i mimo akci (souběh)', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $first = Proposals::id(Proposals::send($a, grouped($room, 'boiler')));
    $row = (array) DB::connection(Connections::OWNER)->table('proposals')->where('id', $first)->first();

    expect(fn () => DB::connection(Connections::OWNER)->table('proposals')->insert([...$row, 'id' => (string) Str::uuid7(), 'idempotency_key' => (string) Str::uuid7()]))
        ->toThrow(UniqueConstraintViolationException::class);
});
