<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Drawer\SummedRecordKind;

/**
 * Součty v Šuplíku v testech (#930): scéna s druhem, který se sčítá, volání `get_total` a `answer_search`, `total_id`
 * z výsledku součtu v promptu (odvozený fake) a čtení toho, co dostal model a kontrola věty.
 */
final class DrawerTotals
{
    /**
     * Řemeslník, který je vlastník, a zákazníci scény, kteří dluží; nástroje už vidí druh s mírou.
     *
     * @return array{scene: Appointments, customers: list<Appointments>, visits: list<string>}
     */
    public static function scene(): array
    {
        $scene = RecordTools::scene();
        SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
        app()->forgetInstance(TurnTools::class);

        return $scene;
    }

    public static function getCall(string $id = 'call_total'): Reply
    {
        return Reply::withToolCall(GetTotalTool::NAME, ['kind' => SummedRecordKind::NAME, 'measure' => SummedRecordKind::OWED], id: $id);
    }

    /**
     * @param  list<mixed>  $refs
     * @param  list<string>  $totals
     */
    public static function answer(string $text, array $refs = [], array $totals = [], string $id = 'call_answer'): Reply
    {
        return Reply::withToolCall(AnswerSearchTool::NAME, ['text' => $text, 'refs' => $refs, 'totals' => $totals], id: $id);
    }

    /**
     * Adresy (`druh/uuid`) a `total_id`, které test zná z přípravy, oznámí slepému fake s důvodem z testu: u adresy
     * jen UUID, protože to fake hlídá.
     */
    public static function known(string $reason, string ...$ids): void
    {
        foreach ($ids as $id) {
            BlindFake::knows(str_contains($id, '/') ? explode('/', $id)[1] : $id, $reason);
        }
    }

    /** `total_id` z výsledku `get_total`, který model v tahu dostal; bez něj test spadne. */
    public static function totalIdIn(Prompt $prompt): string
    {
        foreach ($prompt->messages as $message) {
            foreach ($message->content as $block) {
                $text = $block instanceof ToolResult ? $block->content : ($block instanceof Text ? $block->text : '');
                $result = json_decode(explode("\n\n", $text)[0], true);
                if (is_array($result) && ($result['source'] ?? null) === GetTotalTool::NAME && is_string($result['body']['total_id'] ?? null)) {
                    return $result['body']['total_id'];
                }
            }
        }

        throw new RuntimeException('V promptu není výsledek get_total s total_id.');
    }

    /** `total_id` součtu „kolik lidé dluží“ za vlastníka scény, jak ho dostane `get_total`. */
    public static function owedId(Appointments $scene, array $filters = []): string
    {
        return CompanyContext::run($scene->company->id, fn () => app(RecordKinds::class)->total(SummedRecordKind::NAME, SummedRecordKind::OWED, $filters, Actor::assistantFor($scene->company->id, $scene->workerId)))->id();
    }

    /** ID člověka scény podle jména. */
    public static function personId(Appointments $scene, string $name): string
    {
        return (string) CompanyContext::run($scene->company->id, fn () => DB::table('persons')->where('display_name', $name)->value('id'));
    }

    /** @return list<array{text: string, error: bool}> výsledky nástrojů tahu, jak je model dostal; kontrolní volání nástroje nemá */
    public static function toolResults(FakeModel $model): array
    {
        $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== SearchAnswerCheck::NAME));

        return array_map(function (Prompt $prompt): array {
            $result = array_last($prompt->messages)->content[0];
            $cut = strpos($result->content, "\n\nV tomto tahu");

            return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
        }, array_slice($turn, 1));
    }

    /** @return list<Prompt> volání kontroly věty hledání v tahu */
    public static function checks(FakeModel $model): array
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === SearchAnswerCheck::NAME));
    }

    /** @return array<string, mixed> data, která kontrola dostala k posouzení */
    public static function checkSubject(Prompt $check): array
    {
        $message = ReplyTurns::firstMessage($check);

        return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
    }
}
