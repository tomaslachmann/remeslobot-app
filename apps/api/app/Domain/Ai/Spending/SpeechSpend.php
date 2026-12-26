<?php

namespace App\Domain\Ai\Spending;

use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Internal\Spending\CompanySpendDay;
use App\Domain\Ai\Internal\Spending\RecoverCompanySpend;
use App\Domain\Ai\Internal\Spending\SpendAlarms;
use App\Domain\Ai\Usage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Útrata za syntézu (#2446) patří do stejného měsíčního součtu jako tahy. Jen pro důvěryhodný
 * záznam služby voice, bez textu a zvuku. Opakované doručení musí zachovat ID a čas pokusu.
 * Nové přečtení téže věty je nový placený pokus, ID záznamu rozhovoru proto nestačí.
 */
final readonly class SpeechSpend
{
    private const string MODE = 'speech';

    /** Kolik zvukových tokenů účtuje Gemini TTS za sekundu řeči (https://cloud.google.com/text-to-speech/pricing). */
    private const int AUDIO_TOKENS_PER_SECOND = 25;

    /** @param  Pricing  $pricing  ceník řeči (`ai.speech`) */
    public function __construct(private Pricing $pricing) {}

    /**
     * Zapíše útratu. Když zápis selže, dopíše ji fronta s alarmem ({@see RecoverCompanySpend}).
     *
     * @param  int  $audioTokens  0 = poskytovatel je neohlásil (přerušené čtení)
     * @param  int  $audioMs  délka přijatého zvuku; bez zvukových tokenů se z ní odhadnou. 0 = neznáme
     * @return bool `false` = útrata se nezapsala ani nezařadila do fronty; výkaz je potřeba doručit znovu
     *
     * @throws InvalidArgumentException neplatný výkaz nebo neznámá firma; opakovat ho nemá smysl
     */
    public function record(string $companyId, string $callId, DateTimeImmutable $occurredAt, string $model, int $textTokens, int $audioTokens, int $audioMs = 0): bool
    {
        if (! Str::isUuid($callId) || $textTokens < 0 || $audioTokens < 0 || $audioMs < 0) {
            throw new InvalidArgumentException('Neplatné ID nebo spotřeba syntézy.');
        }

        $spend = $this->spend($model, $textTokens, $audioTokens, $audioMs);
        if ($spend->unpricedModel) {
            SpendAlarms::unpricedCall($companyId, $model, self::MODE);
        }

        $at = $occurredAt->format(DATE_ATOM);
        try {
            $known = CompanyContext::run($companyId, function () use ($companyId, $callId, $at, $spend): bool {
                if (! DB::connection(Connections::LOG)->table('companies')->where('id', $companyId)->exists()) {
                    return false;
                }
                CompanySpendDay::add($spend, $at, $callId);

                return true;
            }, Connections::LOG);
        } catch (Throwable $e) {
            // Jen kód a třída: zpráva výjimky nese SQL s hodnotami.
            return RecoverCompanySpend::schedule($companyId, $callId, $at, $spend, sprintf('Zápis útraty za řeč selhal: %s %s.', $e::class, $e->getCode()));
        }

        if (! $known) {
            throw new InvalidArgumentException('Neznámá firma.');
        }

        return true;
    }

    /** Model mimo ceník se jako u tahů započte odhadem ({@see CallSpend}). */
    private function spend(string $model, int $textTokens, int $audioTokens, int $audioMs): CallSpend
    {
        $fromLength = $audioTokens === 0 && $audioMs > 0;
        $usage = new Usage(
            inputTokens: $textTokens,
            outputTokens: $fromLength ? (int) ceil($audioMs * self::AUDIO_TOKENS_PER_SECOND / 1000) : $audioTokens,
        );
        $cost = $this->pricing->microUsd($model, $usage);

        return new CallSpend(
            costMicroUsd: $cost ?? $this->pricing->estimateMicroUsd($usage),
            estimated: $fromLength || ($cost === null && $textTokens + $audioTokens > 0),
            unknownUsage: $usage->outputTokens === 0,
            unpricedModel: $cost === null,
            mode: self::MODE,
        );
    }
}
