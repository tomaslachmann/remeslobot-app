<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Outcome;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/** Myslící tahy nad srážkou dvou zákazníků (#352): návrh řešení modelem, karty a odpovědi řemeslníka. */
final class CollisionTurns
{
    /** Myslící tah nad místností `$room`, ve kterém model navrhne řešení se vstupem `$input`; vrátí výsledek volání. */
    public static function resolve(Company $company, string $room, array $input): string
    {
        return self::call($company, $room, ProposeCollisionResolutionTool::NAME, $input);
    }

    /** Myslící tah nad místností `$room`, ve kterém model zavolá nástroj `$tool` se vstupem `$input`; vrátí výsledek volání. */
    public static function call(Company $company, string $room, string $tool, array $input): string
    {
        return self::calls($company, $room, [[$tool, $input]])[0];
    }

    /**
     * Jeden myslící tah nad místností `$room`, ve kterém model postupně zavolá nástroje `[$tool, $input]`; vrátí výsledky
     * volání v pořadí. Tah začne v „teď“ testu ({@see Turns::startAt()}): složka se skládá k začátku tahu a s hodinami
     * databáze by sporné termíny byly v minulosti a `collides_with` by v ní chybělo (slepý fake, #1675).
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     * @return list<string>
     */
    public static function calls(Company $company, string $room, array $calls): array
    {
        CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
        $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_resolve_{$i}"), $calls, array_keys($calls));
        $model = FakeModel::swap([...$replies, ReplyTurns::silent()]);
        Turns::startAt(CarbonImmutable::now());
        try {
            Turns::run($company, $room, AssistantMode::Watcher);
        } finally {
            Turns::repairInserts();
        }

        return array_column(ReplyTurns::results($model), 0);
    }

    /** @return list<Proposal> karty řešení srážky firmy od nejstarší */
    public static function cards(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(Proposal::query()->where('type', 'question')
            ->where('payload->kind', CollisionResolutionContent::NAME)->orderBy('created_at')->get()->all()));
    }

    /** Odpověď řemeslníka na kartu a doběhnutý log (exekutor, podněty). */
    public static function answer(Appointments $scene, Proposal $card, array $answer): void
    {
        expect(Proposals::answer($scene->company, $scene->workerId, $card->id, $answer)->outcome)->toBe(Outcome::Ok);
        Turns::drainEvents();
    }

    /** @return list<string> kroky příkazu karty */
    public static function steps(Proposal $card): array
    {
        $command = $card->payload['command'];

        return $command['type'] === ChainCommand::NAME ? array_column($command['input']['steps'], 'type') : [$command['type']];
    }
}
