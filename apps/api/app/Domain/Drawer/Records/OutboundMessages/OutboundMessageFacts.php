<?php

namespace App\Domain\Drawer\Records\OutboundMessages;

use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\Timezone;

/**
 * Co druh `outbound_messages` o zprávě ví navíc k jejímu řádku: komu patří (pravidlo {@see Addressee}, tedy to samé,
 * podle čeho zpráva odchází) a ke které zakázce. Načítá se naráz pro celou stránku, ne dotazem na každý řádek.
 */
final readonly class OutboundMessageFacts
{
    public function __construct(
        public ?string $personId,
        public ?string $personName,
        public ?string $jobTitle,
        /** Pásmo firmy: čte se jednou za stránku, ne na řádek. */
        public Timezone $timezone,
    ) {}

    /**
     * Fakta zpráv ve firmě z `CompanyContext::run()` (RLS).
     *
     * @param  list<RoomMessage>  $messages
     * @return array<string, self> podle ID zprávy
     */
    public static function load(array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        $company = Company::current();
        $recipients = Addressee::recipients($company->id, array_map(fn (RoomMessage $message) => [$message->room_id, $message->reply_to_id], $messages));
        $people = Person::query()->with('identifiers')->whereIn('id', array_values(array_unique(array_filter(array_map(fn ($recipient) => $recipient->personId, $recipients)))))->get()->keyBy('id');
        $jobs = Job::query()->whereIn('id', array_values(array_unique(array_filter(array_map(fn (RoomMessage $message) => $message->job_id, $messages)))))->pluck('title', 'id');

        $facts = [];
        foreach ($messages as $index => $message) {
            $personId = $recipients[$index]->personId;
            $facts[$message->id] = new self($personId, $personId === null ? null : $people->get($personId)?->shownName(), is_string($title = $jobs->get($message->job_id)) ? $title : null, $company->timezone);
        }

        return $facts;
    }
}
