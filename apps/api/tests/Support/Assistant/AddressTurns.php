<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rooms;

/** Scéna pro testy `save_job_address`: místnost zákazníka, tah s voláními nástroje a pohled na výsledek. */
final class AddressTurns
{
    public const string PHONE = '+420777123456';

    public const string TEXT = 'Dlouhá 12, Kolín';

    /**
     * Místnost zákazníka z SMS; vrátí [místnost, člověka].
     *
     * @return array{string, string|null}
     */
    public static function room(Company $company, ?string $phone = self::PHONE): array
    {
        $message = Rooms::sms($company, $phone, 'Dobrý den, potřeboval bych opravit kohoutek.');

        return [(string) $message->roomId, $message->senderPersonId];
    }

    /**
     * Odpovědi modelu, který zavolá `save_job_address` postupně s každým vstupem (`call_address_N`).
     *
     * @param  array<string, mixed>  ...$inputs
     */
    public static function script(array ...$inputs): void
    {
        $inputs = array_values($inputs);
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(SaveJobAddressTool::NAME, $input, id: "call_address_{$i}"), $inputs, array_keys($inputs));
        FakeModel::swap([...$calls, Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    }

    /**
     * Tah, ve kterém model zavolá `save_job_address` postupně s každým vstupem; vrátí výstupy volání.
     *
     * @param  array<string, mixed>  ...$inputs
     * @return list<ToolOutcome>
     */
    public static function turn(Company $company, string $room, array ...$inputs): array
    {
        self::script(...$inputs);
        Turns::run($company, $room);

        return array_map(fn (int $i) => RecordingDecision::output("call_address_{$i}"), array_keys(array_values($inputs)));
    }

    /**
     * Na adresu z testů nabídne geocoding Kolín a Kutnou Horu; vrátí návrhy.
     *
     * @return list<AddressCandidate>
     */
    public static function offerKolin(string $address = self::TEXT): array
    {
        $candidates = [new AddressCandidate('place-kolin', 'Dlouhá 12, 280 02 Kolín, Česko'), new AddressCandidate('place-kutna-hora', 'Dlouhá 12, 284 01 Kutná Hora, Česko')];
        app(FakeGeocoding::class)->offer($address, ...$candidates);

        return $candidates;
    }

    /** @return list<string> texty zpráv řemeslníkovi */
    public static function notices(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()
            ->map(fn (object $proposal) => json_decode($proposal->payload, true)['text'] ?? '')->all());
    }

    /** @return list<array<string, mixed>> zakázky firmy s místem realizace, od nejstarší (ID je UUIDv7, rozhodne i ve stejném okamžiku) */
    public static function jobs(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('jobs')->orderBy('created_at')->orderBy('id')->get(['id', 'customer_person_id', 'title', 'status', 'source_channel', 'job_site_address', 'job_site_place_id'])->map(fn (object $job) => (array) $job)->all());
    }
}
