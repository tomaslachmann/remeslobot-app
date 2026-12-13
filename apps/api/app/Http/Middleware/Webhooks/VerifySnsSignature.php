<?php

namespace App\Http\Middleware\Webhooks;

use App\Http\Middleware\Rejections\RejectingMiddleware;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Pustí zprávu Amazon SNS (`/webhooks/ses/events`, #1594) dál jen tehdy, když je z tématu událostí SES
 * (`services.ses.events_topic_arn`) a má platný podpis SNS. Jinak 401 s obecným textem, dřív než kontroler cokoli
 * přečte nebo zapíše ({@see RejectingMiddleware}). Podepsat zprávu umí každé téma SNS, proto rozhoduje i téma.
 *
 * Podpis podle dokumentace https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html:
 * certifikát z `SigningCertURL` (jen https na `sns.<region>.amazonaws.com`, uložený v cache na den), řetězec
 * z vyjmenovaných polí zprávy podle `Type` a `SignatureVersion` 1 (SHA1) nebo 2 (SHA256).
 */
final readonly class VerifySnsSignature implements RejectingMiddleware
{
    /** Podepsaná pole podle typu zprávy, v pořadí řetězce k podpisu. */
    private const array SIGNED_FIELDS = [
        'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        'SubscriptionConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    /** Pole, která podepsaná zpráva nést nemusí. */
    private const array OPTIONAL_FIELDS = ['Subject'];

    private const array ALGORITHMS = ['1' => OPENSSL_ALGO_SHA1, '2' => OPENSSL_ALGO_SHA256];

    private const int CERTIFICATE_CACHE_SECONDS = 86400;

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    /**
     * Adresa služby SNS: https na `sns.<region>.amazonaws.com`. Jen na ni se smí sáhnout pro certifikát
     * i pro potvrzení odběru, jinak by podvržená zpráva poslala server na libovolnou adresu.
     */
    public static function isSnsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ! isset($parts['port']) && ! isset($parts['user'])
            && preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $parts['host'] ?? '') === 1;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $reason = $this->rejection(json_decode($request->getContent(), true));
        if ($reason !== null) {
            Log::warning('Zpráva SNS odmítnuta.', ['reason' => $reason]);

            throw new AuthenticationException;
        }

        /** @var Response */
        return $next($request);
    }

    /** Kód důvodu odmítnutí zprávy; `null`, když je platná. */
    private function rejection(mixed $message): ?string
    {
        $topic = config('services.ses.events_topic_arn');
        if (! is_array($message) || ! is_string($topic) || $topic === '') {
            return 'unconfigured_or_malformed';
        }
        $type = $message['Type'] ?? null;
        $version = $message['SignatureVersion'] ?? null;
        $fields = is_string($type) ? self::SIGNED_FIELDS[$type] ?? null : null;
        $algorithm = is_string($version) ? self::ALGORITHMS[$version] ?? null : null;
        $signature = is_string($message['Signature'] ?? null) ? base64_decode($message['Signature'], true) : false;
        if ($fields === null || $algorithm === null || $signature === false || ! is_string($message['TopicArn'] ?? null)) {
            return 'malformed';
        }
        if (! hash_equals($topic, $message['TopicArn'])) {
            return 'foreign_topic';
        }
        $signed = self::signedString($message, $fields);
        $url = $message['SigningCertURL'] ?? null;
        $certificate = is_string($url) && self::isSnsUrl($url) ? self::certificate($url) : null;
        if ($signed === null || $certificate === null) {
            return 'certificate_or_fields';
        }

        return openssl_verify($signed, $signature, $certificate, $algorithm) === 1 ? null : 'invalid_signature';
    }

    /**
     * Řetězec k podpisu: jméno a hodnota každého pole na vlastním řádku; `null`, když povinné pole chybí.
     *
     * @param  array<mixed>  $message
     * @param  list<string>  $fields
     */
    private static function signedString(array $message, array $fields): ?string
    {
        $signed = '';
        foreach ($fields as $field) {
            $value = $message[$field] ?? null;
            if ($value === null && in_array($field, self::OPTIONAL_FIELDS, true)) {
                continue;
            }
            if (! is_string($value)) {
                return null;
            }
            $signed .= "{$field}\n{$value}\n";
        }

        return $signed;
    }

    /** Certifikát PEM z adresy SNS; `null`, když ho nejde stáhnout. Nestažený se do cache neuloží. */
    private static function certificate(string $url): ?string
    {
        $key = 'sns-certificate:'.hash('sha256', $url);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        try {
            $pem = Http::timeout(5)->get($url)->throw()->body();
            if (openssl_x509_read($pem) === false) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        Cache::put($key, $pem, self::CERTIFICATE_CACHE_SECONDS);

        return $pem;
    }
}
