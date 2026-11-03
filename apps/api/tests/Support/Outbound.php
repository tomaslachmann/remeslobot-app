<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\AssistantMode;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Domain\Rooms\Outbound\Settings\SetInitiationWindow;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\SetAssistantMode;
use Tests\Support\Outbound\TestTransport;

/**
 * Harness pro testy odchozích zpráv (#36): zákazník, který napsal daným kanálem, zpráva
 * parťáka přes hranici {@see CustomerOutbox}, čas firmy (Praha) a jeden běh plánovače.
 * Odeslání SMS a e-mailu i přeověření „zaplatil“ jsou moduly registrované jen v testu.
 */
final class Outbound
{
    public static function registerTestModules(): void
    {
        foreach (['sms', 'email'] as $channel) {
            app()->bind("test.transport.{$channel}", fn () => new TestTransport($channel));
            app()->tag(["test.transport.{$channel}"], RoomsServiceProvider::TRANSPORTS);
        }
        app()->tag([PaidRecheck::class], RoomsServiceProvider::RECHECKS);
        TestTransport::reset();
        PaidRecheck::$paid = [];
    }

    /** Vrátí hodiny do skutečného času. */
    public static function resetClock(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    /** Místní čas firmy v Praze (`2026-11-03 20:00`, úterý). */
    public static function at(string $local): CarbonImmutable
    {
        $now = CarbonImmutable::parse($local, 'Europe/Prague');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        return $now;
    }

    /**
     * Zákazník, který napsal kanálem `$channel`; vrátí místnost, jeho zprávu a člověka.
     *
     * @return array{room: string, input: string, person: string}
     */
    public static function customer(Company $company, string $channel = 'storefront', string $phone = '+420731000111'): array
    {
        $person = People::create($company, 'Jan Novák', $phone);
        $message = match ($channel) {
            'storefront' => new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderPersonId: $person),
            'email' => new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderPersonId: $person),
            default => new IncomingMessage($channel, 'telnyx', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: $phone),
        };
        $received = Rooms::receive($company, $message);

        return ['room' => (string) $received->roomId, 'input' => (string) $received->messageId, 'person' => $received->senderPersonId ?? $person];
    }

    /** Zpráva parťáka zákazníkovi přes jedinou hranici odchozích zpráv. */
    public static function send(Company $company, string $roomId, MessageTemplate|ApprovedReply $content, InitiatedBy $initiatedBy, ?string $replyTo = null, ?string $key = null): Result
    {
        return app(CustomerOutbox::class)->send(Actor::assistant($company->id), $roomId, $content, $initiatedBy, $key ?? 'test:'.Str::uuid7(), $replyTo);
    }

    /** Jeden běh plánovače odchozích zpráv v čase firmy `$local`, když je zadaný. */
    public static function dispatch(?string $local = null): void
    {
        if ($local !== null) {
            self::at($local);
        }
        Artisan::call('outbound:dispatch');
    }

    /** Zařazená zpráva z výsledku odeslání. */
    public static function queued(Company $company, Result $result): RoomMessage
    {
        expect($result->ok())->toBeTrue((string) $result->reason);

        return self::message($company, CompanyActions::string($result->data['message_id'] ?? null, 'Zpráva se nezařadila.'));
    }

    public static function message(Company $company, string $messageId): RoomMessage
    {
        return CompanyContext::run($company->id, fn () => RoomMessage::query()->findOrFail($messageId));
    }

    /**
     * @param  array<mixed>  $week
     */
    public static function window(Company $company, array $week): Result
    {
        return CompanyActions::run($company, new SetInitiationWindow($week));
    }

    public static function silent(Company $company, string $personId): void
    {
        CompanyActions::run($company, new SetAssistantMode($personId, AssistantMode::Silent));
    }

    /**
     * Kroky deníku firmy od nejstaršího.
     *
     * @return list<AssistantStep>
     */
    public static function steps(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(AssistantStep::query()->orderBy('created_at')->get()->all()));
    }

    /**
     * Návrhy firmy od nejstaršího.
     *
     * @return list<Proposal>
     */
    public static function proposals(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(Proposal::query()->orderBy('created_at')->get()->all()));
    }
}
