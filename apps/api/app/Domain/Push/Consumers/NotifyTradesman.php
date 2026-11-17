<?php

namespace App\Domain\Push\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Push\SendPush;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Nový návrh pro řemeslníka (`proposal.raised`) otevře okno firmy a po jeho konci pošle job {@see SendPush}.
 * Další návrhy v okně jen přibudou do téhož jobu, takže tři věci naráz zabzučí jednou. Okno drží klíč
 * v cache: zmizí, když job začne, a po výpadku sám vyprší. Odeslání je účinek mimo databázi, proto job po
 * commitu; návrh z rozhovoru uživatele s Bárou push nespouští (právě je v aplikaci).
 */
final readonly class NotifyTradesman implements Consumer
{
    /** Cache klíč otevřeného okna firmy; hodnota je vznik prvního návrhu v okně. */
    public static function windowKey(string $companyId): string
    {
        return 'push:window:'.$companyId;
    }

    /** Rezerva klíče okna navíc k jeho délce (s). */
    private const int SLACK = 15;

    /**
     * Otevřené okno firmy: událost, která ho otevřela, a vznik jeho prvního návrhu; `null` = okno není.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function opened(string $companyId): ?array
    {
        $value = Cache::get(self::windowKey($companyId));
        $parts = is_string($value) ? explode('|', $value, 2) : [];

        return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
    }

    public function __construct(private ProposalSubjects $subjects) {}

    public function name(): string
    {
        return 'push.notify_tradesman';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalRaised::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        if ($proposal === null || ! in_array($proposal->status, ProposalStatus::open(), true)
            || in_array($proposal->subject_type, $this->subjects->ownedBySubjectUser(), true)) {
            return;
        }
        $window = max(0, config()->integer('push.window_seconds'));
        $since = ($proposal->created_at ?? $event->occurredAt)->toIso8601ZuluString('microsecond');
        $key = self::windowKey($event->companyId);
        // Klíč žije jen o chvíli déle než okno: když job nevznikne (pád po commitu kurzoru), okno brzy vyprší.
        $ttl = $window + self::SLACK;
        // Hodnota nese událost, která okno otevřela: její zpracování po výjimce okno otevře znovu (job po
        // neprovedeném commitu nevznikl), zpracování jiné události do otevřeného okna jen přibude.
        if (! Cache::add($key, $event->id.'|'.$since, $ttl)) {
            [$opener, $openedSince] = self::opened($event->companyId) ?? [null, null];
            if ($opener !== $event->id) {
                // Návrh se starším vznikem (událost zpracovaná později) posune začátek okna, ať se do oznámení započítá.
                if ($opener !== null && $openedSince !== null && $since < $openedSince) {
                    Cache::put($key, $opener.'|'.$since, $ttl);
                }

                return;
            }
            $since = (string) $openedSince;
        }
        try {
            dispatch((new SendPush($event->companyId, $since))->delay($window))->afterCommit();
        } catch (Throwable $e) {
            Cache::forget($key);

            throw $e;
        }
    }
}
