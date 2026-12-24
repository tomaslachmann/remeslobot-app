<?php

namespace App\Domain\Users\Methods\Apple;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\StoreAppleSignInToken;
use App\Support\Logging\ThrottledAlert;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Po přihlášení přes Apple vymění jednorázový kód za token a uloží ho zašifrovaný, aby šlo přihlášení při výmazu účtu
 * zrušit (#1627). Bez klíče na serveru token nevznikne a zpětně ho doplnit nejde, proto se to ohlásí provozu. Kód platí
 * 5 minut, proto jen pár rychlých pokusů; když se výměna nepovede, zkusí ji další přihlášení.
 */
final class KeepAppleToken implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int ALERT_SECONDS = 3600;

    public int $tries = 3;

    /** @var list<int> rozestupy pokusů v sekundách */
    public array $backoff = [10, 60];

    public function __construct(private readonly string $subject, private readonly string $clientId, private readonly string $code) {}

    public function handle(AppleTokens $tokens, Actions $actions): void
    {
        if (! $tokens->configured()) {
            ThrottledAlert::critical('apple-sign-in-key-alert', self::ALERT_SECONDS, 'APPLE_SIGN_IN_TEAM_ID, APPLE_SIGN_IN_KEY_ID nebo APPLE_SIGN_IN_PRIVATE_KEY_BASE64 chybí: při výmazu účtu nepůjde zrušit přihlášení u Applu.');

            return;
        }
        $userId = DB::scalar('select public.find_user_id_by_apple(?)', [$this->subject]);
        if (! is_string($userId)) {
            return;
        }
        try {
            $token = $tokens->exchange($this->clientId, $this->code);
        } catch (Throwable $error) {
            report($error);
            // Vzdaný job nesmí skončit ve `failed_jobs`: ty se s účtem nemažou.
            $delay = $this->backoff[$this->attempts() - 1] ?? null;
            if ($delay !== null) {
                $this->release($delay);
            }

            return;
        }
        if ($token !== null) {
            $sealed = Crypt::encryptString(json_encode(['client_id' => $this->clientId, 'token' => $token], JSON_THROW_ON_ERROR));
            UserContext::run($userId, fn () => $actions->run(Actor::user($userId), new StoreAppleSignInToken($sealed)));
        }
    }
}
