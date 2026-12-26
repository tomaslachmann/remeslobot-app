<?php

namespace App\Domain\PhoneCalls;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\PhoneCalls\Actions\RecordPhoneCall;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;

/**
 * Hovory od služby voice (#255). Firmu hovoru drží evidence doručení ({@see InboundDelivery}) podle `call_id`: opakovaný
 * začátek jde do téže firmy, i když se číslo parťáka mezitím přidělilo jinam. Do logu nejdou čísla.
 */
final readonly class PhoneCalls
{
    /** Kdo hovor doručil, v {@see InboundDelivery}. */
    public const string PROVIDER = 'voice';

    /** Kanál, podle kterého se číslo volajícího pozná. */
    private const string CHANNEL = 'phone';

    public function __construct(
        private Actions $actions,
        private AssistantNumbers $numbers,
        private SenderIdentification $senders,
        private Channels $channels,
    ) {}

    /**
     * Začátek hovoru: volající se pozná podle čísla, nový člověk ho dostane jako identifikátor, a hovor se naváže na jeho
     * místnost. Žádná zpráva nevznikne. Opakování vrátí uloženou odpověď a nic nezapíše.
     *
     * @param  string|null  $callerNumber  `null` = skryté číslo
     * @return stdClass odpověď podle kontraktu `phone/open-call.json`
     *
     * @throws Rejection `unknown_number`: volané číslo nepatří žádné firmě
     */
    public function open(string $callId, string $calledNumber, ?string $callerNumber, CarbonImmutable $startedAt): stdClass
    {
        $companyId = InboundDelivery::companyFor(self::PROVIDER, $callId, $this->numbers->companyFor($calledNumber));
        if ($companyId === null) {
            Log::warning('Hovor na číslo, které nepatří žádné firmě.', ['call_id' => $callId]);

            throw new Rejection('unknown_number', 'Volané číslo nepatří žádné firmě.');
        }

        $answer = self::answer($companyId, $callId);
        if ($answer === null) {
            $this->perform($companyId, new RecordPhoneCall($callId, $this->callerRoom($companyId, $callerNumber), $startedAt), 'phone_call_id');
            $answer = self::answer($companyId, $callId);
        }

        return $answer ?? throw new RuntimeException('Založený hovor ve firmě není.');
    }

    /** Uložená odpověď na začátek hovoru; `null`, když hovor ještě není. */
    private static function answer(string $companyId, string $callId): ?stdClass
    {
        return CompanyContext::run($companyId, fn () => PhoneCall::query()->where('call_id', $callId)->first()?->answer);
    }

    /** Místnost volajícího; `null` u skrytého nebo neplatného čísla a u čísla, které vyřadil filtr odesílatelů. */
    private function callerRoom(string $companyId, ?string $callerNumber): ?string
    {
        $caller = $this->senders->identify($companyId, $this->channels->get(self::CHANNEL), $callerNumber, recipientUserId: null);
        $personId = $caller->kind === SenderKind::Excluded ? null : $this->senders->personId(Actor::system($companyId), $caller);

        return $personId === null ? null : $this->perform($companyId, new OpenPersonRoom($personId), 'room_id');
    }

    /**
     * ID, které akce vrátila pod `$key`. Odmítnutí tu není stav hovoru, ale souběh (člověka mezitím někdo sloučil nebo
     * vymazal): 500, voice požadavek zopakuje.
     */
    private function perform(string $companyId, Action $action, string $key): string
    {
        $result = $this->actions->run(Actor::system($companyId), $action);
        $id = $result->data[$key] ?? null;

        return $result->ok() && is_string($id) ? $id : throw new RuntimeException(class_basename($action)." skončil {$result->outcome->value}: {$result->reason}");
    }
}
