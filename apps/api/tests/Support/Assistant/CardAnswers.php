<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\Room\FollowUp\FollowUpTrigger;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/**
 * Scéna odpovědi na kartu, kterou Bára položila kvůli zákazníkovi (#810 tlačítko, #827 vlastní slova):
 * otázka z `ask_tradesman`, odpověď řemeslníka a opakované doručení události.
 */
final class CardAnswers
{
    public const string QUESTION = 'Odvezeš starou podlahu?';

    public const string OPTION = 'Ano, odvoz můžu zajistit';

    public const string PRICE = 'Ano, odvoz za 500 Kč';

    public const string REPLY = 'Odvoz staré podlahy vám řemeslník zajistí.';

    /**
     * Zákazník napsal a Bára se kvůli němu zeptala řemeslníka; vrátí ID karty.
     *
     * @param  list<string>  $options
     */
    public static function ask(Company $company, string $room, array $options = [self::OPTION, 'Ne', self::PRICE]): string
    {
        FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['question' => self::QUESTION, 'options' => $options, 'topic_kind' => 'other'], id: 'call_ask'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
        Turns::run($company, $room);

        return CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->orderByDesc('created_at')->firstOrFail()->id);
    }

    /**
     * Řemeslník odpoví na kartu a konzumenti událostí doběhnou.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function answer(Appointments $scene, string $card, array $answer): void
    {
        Proposals::answer($scene->company, $scene->workerId, $card, $answer);
        Turns::drainEvents();
    }

    /** @return list<string> texty zpráv řemeslníkovi (oznámení) */
    public static function notices(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()->map(fn (object $row) => json_decode($row->payload, true)['text'])->all());
    }

    /** Místnost bez konkrétního člověka (zpráva z výlohy). */
    public static function anonymousRoom(Company $company): string
    {
        return (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'))->roomId;
    }

    /** Konzument navazujících tahů dostane událost karty znovu (odpověď, nebo vyřízení `proposal.settled`). */
    public static function redeliver(string $companyId, string $card, string $type = 'proposal.answered'): void
    {
        CompanyContext::run($companyId, function () use ($card, $type) {
            $row = DB::table('domain_events')->where('type', $type)->where('aggregate_id', $card)->sole();
            app(FollowUpTrigger::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
        });
    }
}
