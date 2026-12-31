<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Room;
use App\Domain\Rules\Authorization\Inform;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/**
 * Harness pro testy nástroje podržení `create_appointment` přes tah zákazníka (#345): vstup
 * nástroje, tah s voláním, výstup volání a fakta z něj a co v datech zůstalo.
 */
final class HoldTurns
{
    /**
     * Vstup nástroje: termín druhu `$kind` v čase `$slot` (nebo částech po sobě) k zakázce `$jobId`
     * (`null` = jediná otevřená zakázka zákazníka, nebo nová poptávka `$title`).
     *
     * @param  TimeRange|list<TimeRange>  $slot
     * @return array<string, mixed>
     */
    public static function input(TimeRange|array $slot, ?string $jobId, ?string $title = null, string $kind = 'survey'): array
    {
        $timezone = Timezone::fromName(Appointments::TIMEZONE);
        $parts = array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), is_array($slot) ? $slot : [$slot]);

        return ['kind' => $kind, 'parts' => $parts, 'job_id' => $jobId, 'title' => $title];
    }

    /**
     * Scéna, jejíž zákazník nemá otevřenou zakázku: zakázku scény uzavře, takže podržení s `job_id: null`
     * založí poptávku (#1188). S otevřenou zakázkou by termín patřil k ní.
     */
    public static function withoutOpenJob(Appointments $scene): Appointments
    {
        Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Lost, 1, CloseReason::CustomerRejected)));

        return $scene;
    }

    /** Místnost zákazníka scény. */
    public static function room(Appointments $scene): string
    {
        return (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    }

    /** Tah zákazníka, ve kterém model zavolá `create_appointment` se vstupem `$input`; vrátí výstup volání. */
    public static function turn(Appointments $scene, array $input): ToolOutcome
    {
        FakeModel::swap([self::call($input), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
        Turns::run($scene->company, self::room($scene));

        return RecordingDecision::output('call_hold');
    }

    /** Odpověď modelu s voláním `create_appointment`. */
    public static function call(array $input, string $id = 'call_hold'): Reply
    {
        return Reply::withToolCall(CreateAppointmentTool::NAME, $input, id: $id);
    }

    /**
     * Druhé volání v témž tahu, jehož vstup závisí na výstupu volání `$after` (`$input` dostane
     * fakta z něj).
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $input
     * @return Closure(): Reply
     */
    public static function retry(Closure $input, ?Closure $before = null, string $after = 'call_hold'): Closure
    {
        return function () use ($input, $before, $after): Reply {
            if ($before !== null) {
                $before();
            }

            return self::call($input(self::facts(RecordingDecision::output($after))), 'call_hold_retry');
        };
    }

    /** Fakta z výstupu nástroje (jeho poslední řádek, JSON). @return array<string, mixed> */
    public static function facts(ToolOutcome $output): array
    {
        $lines = explode("\n", $output->text);

        return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Volné časy z faktů jako lokální začátky. @return list<string> */
    public static function freeSlots(ToolOutcome $output): array
    {
        return array_map(fn (array $slot) => CarbonImmutable::parse($slot['starts_at'])->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'), self::facts($output)['free_slots'] ?? []);
    }

    /** Termíny firmy scény od nejstaršího. @return list<Appointment> */
    public static function appointments(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => array_values(Appointment::query()->orderBy('created_at')->get()->all()));
    }

    /** Zakázky firmy kromě zakázky scény (poptávky z nástroje). @return list<Job> */
    public static function enquiries(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => array_values(Job::query()->whereKeyNot($scene->jobId)->orderBy('created_at')->get()->all()));
    }

    /** Všechny otázky firmy: druh obsahu. @return list<string> */
    public static function questions(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->orderBy('created_at')->get()
            ->map(fn (Proposal $proposal) => $proposal->payload['kind'])->all());
    }

    /** Návrhy firmy kromě otázek, jak je může vidět řemeslník (bez oznámení jen v deníku): druh a text zprávy. @return list<array{string, mixed}> */
    public static function otherProposals(Appointments $scene): array
    {
        return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', '<>', 'question')->where('inform', '<>', Inform::Log)->orderBy('created_at')->get()
            ->map(fn (Proposal $proposal) => [$proposal->type, $proposal->payload['text'] ?? null])->all());
    }

    public static function consumers(): void
    {
        app(EventConsumers::class)->run();
        app(EventConsumers::class)->run();
    }

    /**
     * Souběh, který kontrola před poptávkou nezná: zápis částí termínu narazí na domluvený termín
     * (`exclusion_violation`, akce ho vrátí jako `time_taken`), dokud {@see self::repair()}.
     */
    public static function timeTakenMeanwhile(): void
    {
        DB::connection(Connections::OWNER)->unprepared(<<<'SQL'
            create or replace function test_time_taken() returns trigger language plpgsql as $$
            begin
                raise exception using errcode = 'exclusion_violation', message = 'Čas v testu mezitím dostal jiný termín.';
            end
            $$;
            create trigger test_time_taken before insert on appointment_days for each row execute function test_time_taken();
            SQL);
    }

    public static function repair(): void
    {
        DB::connection(Connections::OWNER)->unprepared('drop trigger if exists test_time_taken on appointment_days; drop function if exists test_time_taken();');
        Turns::repairInserts();
    }
}
