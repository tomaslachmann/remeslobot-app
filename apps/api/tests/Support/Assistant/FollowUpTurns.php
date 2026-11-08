<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Rooms;

/** Scéna navazujícího tahu (#731): zákazník, předání, zavření řemeslníkem a job tahu s fake modelem. */
final class FollowUpTurns
{
    public const string DISCOUNT = 'Řekni mu, že slevu dám, pošlu mu nabídku.';

    public const string PLAIN = 'Řekni mu, že si to projdu a ozvu se.';

    public const string ASKED = 'Dostanu slevu?';

    /** Zákazník napsal a Bára si nevěděla rady: šablona předání a otázka řemeslníkovi; vrátí ID předání. */
    public static function handoff(Company $company, string $room): string
    {
        FakeModel::swap([Reply::withText('Tohle nevím.')]);
        Turns::run($company, $room);

        return CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->orderByDesc('created_at')->firstOrFail()->id);
    }

    public static function room(Company $company, string $phone = '+420602111222'): string
    {
        return (string) Rooms::sms($company, $phone, self::ASKED)->roomId;
    }

    /** Řemeslník v rozhovoru odpoví a Bára předání zavře; události projdou konzumenty. Vrátí výsledek nástroje. */
    public static function close(Appointments $scene, string $handoff, string $said = self::DISCOUNT, bool $tell = true): string
    {
        $model = TradesmanTurns::ask($scene, $said, [Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => $said, 'tell_customer' => $tell], id: 'call_close'), Reply::withText('Hotovo.')]);
        app(EventConsumers::class)->run();

        return explode("\n\n", ReplyTurns::results($model)[0][0])[0];
    }

    public static function job(): RunFollowUpTurn
    {
        return Queue::pushed(RunFollowUpTurn::class)->sole();
    }

    public static function assertNoJob(): void
    {
        Queue::assertNotPushed(RunFollowUpTurn::class);
    }

    /** @param  list<Reply>  $replies */
    public static function run(RunFollowUpTurn $job, array $replies): FakeModel
    {
        $model = FakeModel::swap($replies);
        app()->call([$job, 'handle']);

        return $model;
    }

    public static function turnPrompt(FakeModel $model): Prompt
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    }

    /** @return list<object> navazující tahy firmy */
    public static function turns(Company $company): array
    {
        return array_values(array_filter(Turns::all($company), fn (object $turn) => $turn->trigger === 'proposal'));
    }

    /** @return list<string> texty odchozích zpráv místnosti */
    public static function outbound(Company $company, string $room): array
    {
        return array_column(Turns::outbound($company, $room), 'body');
    }

    /** @return list<object> karty schválení firmy */
    public static function cards(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
    }
}
