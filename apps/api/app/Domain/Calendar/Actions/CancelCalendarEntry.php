<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Events\CalendarEntryCancelled;
use App\Domain\Calendar\Internal\CalendarRecords;

/**
 * Zruší obsazení nebo nepřítomnost, které řemeslník zapsal větou (#1478). Který druh záznam `$entryId` je, akce
 * nehádá: projde druhy z registru ({@see CalendarEntryKind}) a zruší ho ten, kdo ho má; id cizího člena nebo cizí firmy
 * žádný druh nenajde. Oprava času je zrušení a nový zápis, žádná třetí cesta. Zrušení už zrušeného záznamu je bez chyby
 * a bez druhé události. Nic neposílá ven; zákazník čas po zrušení vidí zase volný.
 */
final readonly class CancelCalendarEntry implements Action, CustomerNever, FreeForUser
{
    /** `outcome` v datech, když žádný druh záznam nezná (cizí nebo smazané id). */
    public const string NOT_FOUND = 'not_found';

    public function __construct(public string $workerUserId, public string $entryId) {}

    /**
     * @throws Rejection `own_calendar_only`
     */
    public function handle(ActionContext $context): array
    {
        CalendarRecords::assertOwnEntry($context, $this->workerUserId, 'own_calendar_only', 'Záznamy v kalendáři ruší člen jen sám sobě.');
        $member = CalendarRecords::activeMember($this->workerUserId);

        /** @var iterable<CalendarEntryKind> $kinds */
        $kinds = app()->tagged(CalendarEntryKind::TAG);
        foreach ($kinds as $kind) {
            $cancelled = $kind->cancel($member->id, $this->entryId);
            if ($cancelled === null) {
                continue;
            }
            $unix = ['starts_unix' => $cancelled['during']->start->getTimestamp(), 'ends_unix' => $cancelled['during']->end->getTimestamp()];
            if ($cancelled['outcome'] === CalendarEntryKind::CANCELLED) {
                $context->record(CalendarEntryCancelled::class, $this->entryId, ['membership_id' => $member->id, 'entry_kind' => $kind->name(), ...$unix]);
            }

            return ['outcome' => $cancelled['outcome'], 'entry_kind' => $kind->name(), ...$unix];
        }

        return ['outcome' => self::NOT_FOUND, 'entry_kind' => null];
    }
}
