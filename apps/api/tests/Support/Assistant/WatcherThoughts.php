<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/** Myslící tah nad místností zákazníka scény termínu (#231): podnět, jedno volání nástroje a pak mlčení; i tah nad zakázkou. */
final class WatcherThoughts
{
    public static function room(Appointments $scene): string
    {
        return (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    }

    /** Podnět nad místností bez události, když test nejde o to, z čeho podnět vznikl. */
    public static function cue(Appointments $scene): void
    {
        $company = $scene->company;
        CompanyActions::run($company, new RecordCue('room', self::room($scene), CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    }

    /** Tah Hlídače nad místností, ve kterém model udělá `$call` a pak mlčí; vrátí model. */
    public static function think(Appointments $scene, Reply $call): FakeModel
    {
        $model = FakeModel::swap([$call, ReplyTurns::silent()]);
        Turns::run($scene->company, self::room($scene), AssistantMode::Watcher);

        return $model;
    }

    /**
     * Tah Hlídače nad zakázkou `$jobId` (výchozí je zakázka scény) z podnětu `event` s odpověďmi `$replies`; vrátí model.
     *
     * @param  list<Reply>  $replies
     */
    public static function job(Appointments $scene, array $replies, ?string $jobId = null): FakeModel
    {
        $jobId ??= $scene->jobId;
        CompanyActions::run($scene->company, new RecordCue('job', $jobId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $scene->company->timezone->localDate(now())));
        $model = FakeModel::swap($replies);
        app(AssistantTurns::class)->run($scene->company->id, 'job', $jobId, AssistantMode::Watcher);

        return $model;
    }
}
