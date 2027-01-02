<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * #856: oznámení ze skutečného tahu `waiting_for` odkazuje na poslední zprávu tahu, takže výpis
 * řekne, kdo se znovu ozval a co napsal.
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo('2026-11-09 08:00:00'));

/** Otázka z doběhlého tahu, na kterou zákazník čeká; vrátí její ID. Tah neposouvá kurzor, zpráva dál čeká na tah. */
function waitingQuestionIn(Company $company, string $room): string
{
    $turn = Turns::finished($company, AssistantMode::Customer, $room, trigger: TurnFollowUps::TRIGGER);

    return Proposals::id(Proposals::send($company, new RaiseProposal('question', RoomSubject::NAME, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], (string) Str::uuid7(), turnId: $turn, toolCallId: 'call_seed', about: About::card())));
}

/** Oznámení ve výpisu návrhů pro aplikaci (jen informuje, mezi čekající věci nepatří, #1822). */
function listedCustomerBackNotice(Company $company): OpenProposal
{
    /** @var list<OpenProposal> $open */
    $open = CompanyContext::run($company->id, fn () => app(DomainProposals::class)->waiting(listing: Listing::Everything));

    return collect($open)->firstOrFail(fn (OpenProposal $listed) => $listed->proposal->type === NoticeType::NAME);
}

it('oznámení z tahu nese poslední zprávu tahu a jméno zákazníka', function () {
    $company = Companies::create('Hájek instalatérství');
    People::create($company, 'Jana Horáková', '+420777123456');
    $room = (string) Rooms::sms($company, '+420777123456', 'Odvezete starý kotel?')->roomId;
    $waiting = waitingQuestionIn($company, $room);
    Rooms::sms($company, '+420777123456', 'Tak co?');
    $last = Rooms::sms($company, '+420777123456', 'Prosím Vás, ozve se mi někdo?');
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]), Reply::withText('Čekám.'), ReplyTurns::forcedFails()]);

    Turns::run($company, $room);

    $notice = listedCustomerBackNotice($company);
    expect($notice->proposal->payload)->toBe(['text' => TurnQuestion::CUSTOMER_BACK, NoticeType::CUSTOMER_INPUT => $last->messageId])
        ->and($notice->customerMessage?->customer)->toBe('Jana Horáková')
        ->and($notice->customerMessage?->text)->toBe('Prosím Vás, ozve se mi někdo?')
        ->and($notice->roomId)->toBe($room);
});

it('druhé oznámení o návratu zákazníka do 24 hodin nevznikne, po 24 hodinách ano', function () {
    $company = Companies::create('Hájek instalatérství');
    People::create($company, 'Jana Horáková', '+420777123456');
    $room = (string) Rooms::sms($company, '+420777123456', 'Odvezete starý kotel?')->roomId;
    $waiting = waitingQuestionIn($company, $room);
    $again = function (string $text) use ($company, $room, $waiting): int {
        Rooms::sms($company, '+420777123456', $text);
        FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]), Reply::withText('Čekám.'), ReplyTurns::forcedFails()]);
        Turns::run($company, $room);

        return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', NoticeType::NAME)->where('payload->text', TurnQuestion::CUSTOMER_BACK)->count());
    };

    $first = $again('Ozve se mi někdo?');
    $this->travel(23)->hours();
    $withinDay = $again('Haló?');
    $this->travel(2)->hours();
    $afterDay = $again('Pořád nikdo?');

    expect([$first, $withinDay, $afterDay])->toBe([1, 1, 2]);
});
