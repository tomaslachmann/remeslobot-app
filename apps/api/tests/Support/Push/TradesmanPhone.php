<?php

namespace Tests\Support\Push;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\SendPush;
use App\Domain\Users\Actions\RegisterDevice;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Telefon řemeslníka v testu: zařízení s tokenem za falešnou bránou push a co na něm zabzučelo. Fronta jobů musí být
 * v testu falešná (`Queue::fake()`), okno push pak doběhne v {@see self::buzzed()}; se skutečnou stačí {@see self::received()}.
 */
final class TradesmanPhone
{
    private function __construct(private FakePushGateway $ios) {}

    /**
     * Zaregistruje uživateli `$userId` firmy `$companyId` zařízení a povolí na něm oznámení (#304); konzument push
     * začíná „teď“, dřívější návrhy nezabzučí.
     */
    public static function of(string $companyId, string $userId): self
    {
        $ios = new FakePushGateway('ios');
        app()->instance(PushGateways::class, new PushGateways([$ios, new FakePushGateway('android')]));
        $device = (string) Str::uuid7();
        app(Actions::class)->run(Actor::user($userId), new RegisterDevice($device, 'ios', 'token-'.$device), 'device-'.$device);
        NotificationsGrant::give($companyId, $userId);
        self::consume();

        return new self($ios);
    }

    /**
     * Zpracuje události, doběhne okna push a vrátí těla všech oznámení, která od registrace zabzučela.
     *
     * @return list<string>
     */
    public function buzzed(): array
    {
        self::consume();
        $seen = [];
        // Odeslání může založit další události; job téhož okna se podruhé nepouští.
        while (($jobs = array_filter(Queue::pushed(SendPush::class)->all(), fn (SendPush $job): bool => ! in_array($job, $seen, true))) !== []) {
            foreach ($jobs as $job) {
                $seen[] = $job;
                app()->call([$job, 'handle']);
            }
            self::consume();
        }

        return $this->received();
    }

    /**
     * Těla oznámení, která už na telefon došla; pro test se skutečnou frontou, kde joby push pouští worker.
     *
     * @return list<string>
     */
    public function received(): array
    {
        return array_map(fn (array $sent): string => $sent['message']->body, $this->ios->sent);
    }

    private static function consume(): void
    {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    }
}
