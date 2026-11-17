<?php

namespace Tests\Support\Dictation;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Diktáty s nejasnou opravou přes API a co po nich zůstane v databázi. Test má v `token`
 * a `company` vlastníka firmy.
 */
final class DictationCorrections
{
    public const array NOVAK = ['kind' => 'new_person', 'said' => 'Novák'];

    public const array DVORAK = ['kind' => 'new_person', 'said' => 'Dvořák'];

    public const array LATER_TIME = ['kind' => 'time', 'day' => '2027-03-10', 'time' => '15:00'];

    /**
     * Změna druhu termínu na zaměření, jak ji model dá z „zaměření u Nováka“. Bez druhu by se hotový
     * termín ptal „Zaměření, nebo práce?“ (#1147) a otázky oprav by nebyly samy.
     */
    public const array SURVEY = ['slot' => 'kind', 'value' => ['kind' => 'appointment_kind', 'value' => 'survey']];

    /** Segmenty diktátu, ve kterém `who` ztuhne po druhém okně a oprava přijde ve třetím. */
    private const array FROZEN_TEXTS = ['zaměření u Nováka', 'koupelna', 'ne, u Dvořáka'];

    /** Segmenty diktátu, ve kterém je nejasná oprava hned v druhém okně, dokud `who` neztuhl. */
    private const array CANDIDATE_TEXTS = ['zaměření u Nováka', 'ne, u Dvořáka', 'u Dvořáka', 'koupelna'];

    /**
     * Oprava se sloty `$slots`, bez dalších argumentů v segmentu `s3` nad „u Dvořáka“.
     *
     * @param  list<string>  $slots
     * @return array{slots: list<string>, segment_id: string, from: int, to: int}
     */
    public static function at(array $slots, int $from = 4, int $to = 13, string $segment = 's3'): array
    {
        return ['slots' => $slots, 'segment_id' => $segment, 'from' => $from, 'to' => $to];
    }

    /**
     * Diktát se třemi okny: Router s `who`, okno beze změny (`who` ztuhne) a třetí okno z `$third`;
     * pak konec s odpovědí finálního průchodu `$final`. Vrátí otázky po domluvení.
     *
     * @param  array<string, mixed>  $third
     * @param  array<string, mixed>  $final
     * @return list<array<string, mixed>>
     */
    public static function questions(TestCase $test, array $third, array $final = []): array
    {
        FakeModel::swap([
            DictationReplies::router('appointment', self::NOVAK),
            DictationReplies::appointment(self::surveyed([])),
            DictationReplies::appointment($third),
            DictationReplies::appointment($final),
        ]);
        $id = DictationApi::started($test, $test->token, $test->company);
        foreach ([1, 2, 3] as $seq) {
            DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice(self::FROZEN_TEXTS, 0, $seq))->assertJsonPath('outcome', 'processed');
        }

        return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk()->json('questions');
    }

    /** Nejasná oprava `[who, about]` nad „u Dvořáka“ v `s2`, jak ji vrátí druhé okno. */
    public static function ambiguous(bool $proposal = false): Reply
    {
        return DictationReplies::appointment([
            'changes' => [self::SURVEY, ...($proposal ? [['slot' => 'who', 'value' => self::DVORAK]] : [])],
            'corrections' => [self::at(['who', 'about'], segment: 's2')],
        ]);
    }

    /**
     * Diktát, kde první okno je Router s `who`, další okna dostanou odpovědi `$replies` a konec poslední
     * z nich. Vrátí stav `who` po každém okně a odpověď konce.
     *
     * @param  list<Reply>  $replies
     * @return array{list<string>, TestResponse<Response>}
     */
    public static function windows(TestCase $test, array $replies): array
    {
        FakeModel::swap([DictationReplies::router('appointment', self::NOVAK), ...$replies]);
        $id = DictationApi::started($test, $test->token, $test->company);
        $states = [];
        foreach (range(1, count($replies)) as $seq) {
            $slots = DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice(self::CANDIDATE_TEXTS, 0, $seq))->assertOk()->json('slots');
            $states[] = collect($slots)->firstWhere('slot', 'who')['state'];
        }

        return [$states, DictationApi::finish($test, $test->token, $test->company, $id)];
    }

    /**
     * Termín: první okno Router, druhé `$second`, třetí `$third` a konec `$final`. Vrátí odpověď konce.
     *
     * @param  array<string, mixed>  $second
     * @param  array<string, mixed>  $third
     * @param  list<string>  $texts
     * @param  array<string, mixed>  $final
     * @return TestResponse<Response>
     */
    public static function dictation(TestCase $test, array $second, array $third, array $texts, array $final = []): TestResponse
    {
        FakeModel::swap([DictationReplies::router('appointment', self::NOVAK), DictationReplies::appointment(self::surveyed($second)), DictationReplies::appointment($third), DictationReplies::appointment($final)]);
        $id = DictationApi::started($test, $test->token, $test->company);
        foreach ([1, 2, 3] as $seq) {
            DictationApi::window($test, $test->token, $test->company, $id, $seq, array_slice($texts, 0, $seq))->assertJsonPath('outcome', 'processed');
        }

        return DictationApi::finish($test, $test->token, $test->company, $id)->assertOk();
    }

    /**
     * Odpověď modelu `$output` doplněná o změnu druhu na zaměření ({@see self::SURVEY}).
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private static function surveyed(array $output): array
    {
        return [...$output, 'changes' => [self::SURVEY, ...($output['changes'] ?? [])]];
    }

    /**
     * Termín se dvěma nejasnými opravami se stejnými sloty `[who, about]` v různých segmentech: nad
     * „u Dvořáka“ v `s3` (navrhla `who` Dvořák) a nad „koupelna“ v `s2`. Dvě otázky se liší jen úsekem
     * opravy. Vrátí odpověď konce.
     *
     * @return TestResponse<Response>
     */
    public static function inTwoSegments(TestCase $test): TestResponse
    {
        return self::dictation($test, [], [
            'changes' => [['slot' => 'who', 'value' => self::DVORAK]],
            'corrections' => [self::at(['who', 'about']), self::at(['who', 'about'], 0, 8, 's2')],
        ], self::FROZEN_TEXTS);
    }

    /** @return list<array<string, mixed>> otázky uložené u diktátu */
    public static function storedQuestions(string $company): array
    {
        return CompanyContext::run($company, fn () => json_decode((string) DB::table('dictations')->value('questions'), true));
    }

    /**
     * @param  TestResponse<Response>  $finished
     * @return array<string, mixed>
     */
    public static function who(TestResponse $finished): array
    {
        return collect($finished->assertOk()->json('slots'))->firstWhere('slot', 'who');
    }

    /**
     * @param  TestResponse<Response>  $finished
     * @return array<string, mixed>|null
     */
    public static function value(TestResponse $finished, string $slot): ?array
    {
        return collect($finished->json('slots'))->firstWhere('slot', $slot)['value'] ?? null;
    }

    /** @return list<string> důvody zahozených položek tahů diktátu */
    public static function discards(string $company, string $slot): array
    {
        return CompanyContext::run($company, fn () => DB::connection(Connections::LOG)->table('assistant_turn_steps')->where('kind', 'discard')->where('slot', $slot)->orderBy('created_at')->orderBy('seq')->pluck('discard_reason')->all(), Connections::LOG);
    }

    /** @return array<string, mixed> slot uložený v bloku diktátu */
    public static function storedSlot(string $company, string $slot): array
    {
        $block = CompanyContext::run($company, fn () => json_decode((string) DB::table('dictations')->value('block'), true));

        return collect($block['slots'])->firstWhere('slot', $slot);
    }

    /** @return list<array<string, mixed>> otevřené opravy uložené u diktátu */
    public static function stored(string $company): array
    {
        return CompanyContext::run($company, fn () => json_decode((string) DB::table('dictations')->value('corrections'), true));
    }
}
