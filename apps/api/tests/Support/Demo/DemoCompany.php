<?php

namespace Tests\Support\Demo;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/** Co testy ukázkové firmy (#570) čtou: počty jejích záznamů a odpověď rozhovoru na dnešní den. */
final class DemoCompany
{
    /** @return array<string, int> */
    public static function records(string $company): array
    {
        return CompanyContext::run($company, fn () => [
            'people' => DB::table('persons')->count(),
            'jobs' => DB::table('jobs')->count(),
            'appointments' => DB::table('appointments')->count(),
            'prices' => PriceListItem::query()->where('state', PriceListItemState::Confirmed)->count(),
            'calendar' => CalendarSettings::query()->count(),
            'invocations' => DB::table('action_invocations')->count(),
            'events' => DB::table('domain_events')->count(),
        ]);
    }

    /**
     * Řemeslník se přes API zeptá na dnešek, model zavolá denní přehled a test dostane jeho blok.
     *
     * @return array<string, mixed>
     */
    public static function askAboutDay(TestCase $test, string $company, string $user, string $token, string $date): array
    {
        FakeModel::swap([
            Reply::withToolCall(DayScheduleTool::NAME, ['date' => $date]),
            Reply::withText('Dnes máš zaměření u Novákové.'),
        ]);
        $conversation = "/api/companies/{$company}/conversation";
        $test->withToken($token)->putJson($conversation.'/messages/'.Str::uuid7(), ['text' => 'Co mám dnes?'])->assertOk();
        Assert::assertFalse(app(AssistantTurns::class)->run($company, ConversationTurnSubject::NAME, $user, AssistantMode::Tradesman));

        $day = $test->withToken($token)->getJson($conversation.'/day')->assertOk();

        return collect($day->json('entries'))->firstWhere('kind', 'block')['block'];
    }
}
