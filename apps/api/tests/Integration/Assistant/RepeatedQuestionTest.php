<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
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
const REFINED_QUESTION = 'Odvezeš starý kotel Junkers, asi 20 let?';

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

/** Nejnovější otázka firmy se zněním `$text`. */
function questionWith(Company $company, string $text): Proposal
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->where('payload->text', $text)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
}

function groupedApproval(string $room): RaiseProposal
{
    return new RaiseProposal('approval', RoomSubject::NAME, $room, ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]], (string) Str::uuid7(), groupKey: 'reply-novak', about: About::card());
}

function grouped(string $room, string $groupKey): RaiseProposal
{
    return new RaiseProposal('question', RoomSubject::NAME, $room, ['kind' => 'text', 'text' => REPEATED_QUESTION], (string) Str::uuid7(), groupKey: $groupKey, about: About::card());
}

it('čeká otázka k Novákovi a model chce tutéž znovu: odmítnuto s důvodem ve výsledku nástroje, jiná otázka projde', function () {
    $a = Companies::create('Hájek instalatérství');
    novakTurn($a, 'Odvezete starý kotel?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_first'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);

    $model = novakTurn($a, 'A můžu platit kartou?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_again'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Můžu platit kartou?'], id: 'call_card'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    $results = ReplyTurns::results($model);

    expect(askedTexts($a))->toBe([REPEATED_QUESTION, 'Můžu platit kartou?'])
        ->and($results[0][1])->toBeTrue()
        ->and($results[0][0])->toStartWith(sprintf(TurnQuestion::ALREADY_PENDING, questionWith($a, REPEATED_QUESTION)->id).TurnQuestion::WAITING_FOR_HINT)
        ->and($results[1][1])->toBeFalse()
        ->and($results[1][0])->toContain(AskTradesmanTool::ASKED);
});

it('nahrazení přes replaces: nástupce Y nese klíč svého znění, takže znovu odmítne Y, ne nahrazenou X', function () {
    $a = Companies::create('Hájek instalatérství');
    novakTurn($a, 'Odvezete starý kotel?', [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_x'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    novakTurn($a, 'Je to Junkers, asi 20 let.', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REFINED_QUESTION, 'replaces' => questionWith($a, REPEATED_QUESTION)->id], id: 'call_y'),
        Reply::withText('Doplnila jsem to.'),
        ReplyTurns::forcedFails(),
    ]);

    $model = novakTurn($a, 'Odvezete ho tedy?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REFINED_QUESTION], id: 'call_y_again'),
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_x_again'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    $results = ReplyTurns::results($model);

    expect(askedTexts($a))->toBe([REPEATED_QUESTION, REFINED_QUESTION, REPEATED_QUESTION])
        ->and($results[0][0])->toStartWith(sprintf(TurnQuestion::ALREADY_PENDING, questionWith($a, REFINED_QUESTION)->id).TurnQuestion::WAITING_FOR_HINT)
        ->and($results[0][1])->toBeTrue()
        ->and($results[1][1])->toBeFalse();
});

it('tutéž otázku k jinému subjektu pojistka nezastaví', function () {
    $a = Companies::create('Hájek instalatérství');
    novakTurn($a, 'Odvezete starý kotel?', [Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_novak'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    $room = (string) Rooms::sms($a, '+420602111222', 'Odvezete i můj kotel?')->roomId;
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => REPEATED_QUESTION], id: 'call_other'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($a, $room);

    expect(askedTexts($a))->toBe([REPEATED_QUESTION, REPEATED_QUESTION]);
});

it('akce RaiseProposal: pod klíčem skupiny čeká nejvýš jedna otázka; po odpovědi jde položit znovu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $first = Proposals::id(Proposals::send($a, grouped($room, 'boiler')));

    $again = Proposals::send($a, grouped($room, 'boiler'));
    $answered = Proposals::answer($a, Proposals::tradesman($a), $first, ['text' => 'Odvezu.']);
    $afterAnswer = Proposals::send($a, grouped($room, 'boiler'));
    $otherKey = Proposals::send($a, grouped($room, 'boiler-removal'));

    expect($again->rejectionCode('none'))->toBe(RaiseProposal::ALREADY_PENDING)
        ->and($again->data['pending_proposal_id'] ?? null)->toBe($first)
        ->and([$answered->ok(), $afterAnswer->ok(), $otherKey->ok()])->toBe([true, true, true]);
});

it('akce RaiseProposal: schválení s nabídkou zrušení pod klíčem dál čeká; po zrušení jde navrhnout znovu', function () {
    // Klíč dnes vyplní jen otázka (TurnQuestion); karty propose_* (i karta faktury, #1160) místo klíče nahrazují čekající
    // kartu téhož příkazu (CommandCards). Pravidlo akce a indexu ale platí pro každý otevřený stav. Do cancel_offered se dostane jen schválení, proto tudy.
    Proposals::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $first = Proposals::id(Proposals::send($a, groupedApproval($room)));
    $this->travel(25)->hours();
    Proposals::followUp();
    $offered = Proposals::load($a, $first)->status;

    $cancelOffered = Proposals::send($a, groupedApproval($room));
    $cancelled = app(DomainProposals::class)->confirmCancel(Actor::tradesman($a->id, Proposals::tradesman($a)), $first, (string) Str::uuid7());
    $afterCancel = Proposals::send($a, groupedApproval($room));

    expect($offered)->toBe(ProposalStatus::CancelOffered)
        ->and($cancelOffered->rejectionCode('none'))->toBe(RaiseProposal::ALREADY_PENDING)
        ->and([$cancelled->ok(), $afterCancel->ok()])->toBe([true, true]);
});

it('návrh bez klíče skupiny pojistka nehlídá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);

    expect([Proposals::question($a, $room) !== '', Proposals::question($a, $room) !== ''])->toBe([true, true])
        ->and(CompanyContext::run($a->id, fn () => Proposal::query()->count()))->toBe(2);
});

/** Vloží kopii řádku návrhu `$id` mimo akci (jako souběžný zápis). */
function copyProposalRow(string $id): void
{
    $row = (array) DB::connection(Connections::OWNER)->table('proposals')->where('id', $id)->first();
    DB::connection(Connections::OWNER)->table('proposals')->insert([...$row, 'id' => (string) Str::uuid7(), 'idempotency_key' => (string) Str::uuid7()]);
}

it('částečný unikátní index drží jeden čekající návrh pod klíčem i mimo akci (souběh)', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $first = Proposals::id(Proposals::send($a, grouped($room, 'boiler')));

    expect(fn () => copyProposalRow($first))->toThrow(UniqueConstraintViolationException::class);
});

it('částečný unikátní index drží pod klíčem i návrh s nabídkou zrušení (cancel_offered)', function () {
    Proposals::registerTestModules();
    $a = Companies::create('Hájek instalatérství');
    $first = Proposals::id(Proposals::send($a, groupedApproval(Proposals::room($a))));
    $this->travel(25)->hours();
    Proposals::followUp();

    expect(Proposals::load($a, $first)->status)->toBe(ProposalStatus::CancelOffered)
        ->and(fn () => copyProposalRow($first))->toThrow(UniqueConstraintViolationException::class);
});
