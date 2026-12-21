<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\CueSubject;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/**
 * Scény a volání pro testy čtecích nástrojů šuplíku `search_records`, `list_records`
 * a `get_record` (#843): firma se třemi Novákovými, druhá firma za hranicí a volání nástroje
 * v tahu řemeslníka nebo rovnou, mimo tah.
 */
final class RecordTools
{
    /** Dobře utvořená adresa člověka, který neexistuje: každé `$n` jiná (různý vstup čtení, #1275). */
    public static function unknownAddress(int $n): string
    {
        return sprintf('people/00000000-0000-7000-8000-%012d', $n);
    }

    /** Vstup, kterým test každý z nástrojů zavolá, když na vstupu nezáleží. */
    public const array INPUTS = [
        SearchRecordsTool::NAME => ['query' => 'kotel'],
        ListRecordsTool::NAME => ['kind' => 'jobs'],
        GetRecordTool::NAME => ['address' => 'jobs/019a0000-0000-7000-8000-000000000001'],
    ];

    /** Zákazník se jménem a zakázkou u řemeslníka scény. */
    public static function customer(Appointments $scene, string $name, string $phone, string $job, ?string $address = null): Appointments
    {
        $person = People::create($scene->company, $name, $phone);

        return new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, $job, $address));
    }

    /**
     * Firma, kde má řemeslník tři Novákovy, každého se zakázkou na kotel z 1. 9. 2026 a jednou
     * zářijovou návštěvou; k tomu zákazníka beze jména se zakázkou bez návštěvy. Dnes je 9. 11. 2026.
     *
     * @return array{scene: Appointments, customers: list<Appointments>, visits: list<string>}
     */
    public static function scene(): array
    {
        test()->travelTo(Appointments::at('2026-09-01 10:00'));
        $scene = Appointments::scene();
        $customers = [
            self::customer($scene, 'Adam Novák', '+420777000001', 'Kotel Dejvice', 'Dejvická 5, Praha'),
            self::customer($scene, 'Bedřich Novák', '+420777000002', 'Kotel Břevnov'),
            self::customer($scene, 'Cyril Novák', '+420777000003', 'Kotel Střešovice'),
        ];
        $visits = array_map(fn (Appointments $customer, string $day) => $customer->agreed(Appointments::slot("{$day} 08:00")), $customers, ['2026-09-07', '2026-09-08', '2026-09-09']);
        test()->travelTo(Appointments::at('2026-11-09 10:00'));

        return ['scene' => $scene, 'customers' => $customers, 'visits' => $visits];
    }

    /**
     * Druhá firma se stejným řemeslníkem, svým Novákem, zakázkou na kotel a jeho návštěvou.
     *
     * @return array{Appointments, string} scéna firmy B a ID návštěvy v ní
     */
    public static function otherCompany(Appointments $a): array
    {
        test()->travelTo(Appointments::at('2026-09-01 10:00'));
        $scene = Appointments::scene(Companies::create('Novák instalace'), '777999888');
        Companies::addMember($scene->company, (new User)->forceFill(['id' => $a->workerId]));
        $b = self::customer(new Appointments($scene->company, $a->workerId, $scene->customerId, $scene->jobId), 'Zdeněk Novák', '+420777000009', 'Kotel Bubeneč');
        $visit = $b->agreed(Appointments::slot('2026-09-10 08:00'));
        test()->travelTo(Appointments::at('2026-11-09 10:00'));

        return [$b, $visit];
    }

    /**
     * Výsledky nástrojů tahu, jak je model dostal, v pořadí volání, bez poznámky o zbývajících voláních a bez věty o čekajícím
     * kroku s id karty ({@see ReplyTurns::withoutCardId()}).
     * Volání kontrol (diktát, odpověď řemeslníkovi) se nepočítají: jejich prompt výsledek nástroje nenese.
     *
     * @return list<array{text: string, error: bool}>
     */
    public static function results(FakeModel $model): array
    {
        return array_map(function (Prompt $prompt): array {
            $result = array_last($prompt->messages)->content[0];
            $cut = strpos($result->content, "\n\nV tomto tahu");

            return ['text' => ReplyTurns::withoutCardId($cut === false ? $result->content : substr($result->content, 0, $cut)), 'error' => $result->isError];
        }, array_slice(array_values(array_filter($model->prompts(), fn (Prompt $prompt): bool => ! in_array($prompt->purpose, [DictatedMessageCheck::NAME, InitiatedMessageCheck::NAME, ConversationAnswerCheck::NAME], true))), 1));
    }

    /**
     * Tah řemeslníka, ve kterém Bára zavolá `$tool` se vstupem `$input`.
     *
     * @param  array<string, mixed>  $input
     * @return array{text: string, error: bool}
     */
    public static function ask(Appointments $scene, string $tool, array $input): array
    {
        return self::results(TradesmanTurns::ask($scene, 'Podívej se mi na to do šuplíku.', [Reply::withToolCall($tool, $input, id: 'call_records'), Reply::withText('Tady to je.')]))[0];
    }

    /** @return array<string, mixed> tělo výsledku z obalu se zdrojem */
    public static function body(string $text): array
    {
        return json_decode($text, true, flags: JSON_THROW_ON_ERROR)['body'];
    }

    /** Běh nástroje mimo tah za `$actor` v režimu `$mode`: volání jde rovnou do nástroje. */
    public static function run(Appointments $scene, AssistantMode $mode, ?Actor $actor = null): ToolRun
    {
        $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, $mode, CueSubject::COMPANY, $scene->company->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

        return new ToolRun($turn, "turn:{$turn->id}:1:0", $actor ?? app(TurnModes::class)->of($mode)->actor($turn));
    }

    /**
     * Výsledek nástroje zavolaného rovnou v běhu `$run`, bez tahu a brány.
     *
     * @param  array<string, mixed>  $input
     */
    public static function call(ToolRun $run, string $tool, array $input): ToolOutcome
    {
        return app(TurnTools::class)->get($tool)->run(new ToolCall('call_direct', $tool, json_encode($input, JSON_THROW_ON_ERROR)), $run);
    }
}
