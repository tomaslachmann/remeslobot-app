<?php

namespace App\Http\Middleware\Webhooks;

use App\Http\Middleware\Rejections\RejectingMiddleware;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Client\PendingRequest;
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
 * certifikát z `SigningCertURL` (jen https na `sns.<region tématu>.amazonaws.com/SimpleNotificationService-<hex>.pem`,
 * uložený v cache na den, nestažený na minutu), řetězec z vyjmenovaných polí zprávy podle `Type`
 * a `SignatureVersion` 1 (SHA1) nebo 2 (SHA256). Zpráva starší než {@see self::MAX_AGE_SECONDS} neprojde.
 *
 * Velikost těla hlídá webserver (#119); SNS posílá nejvýš 256 KB.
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

    /** Nestažený certifikát: krátce v cache, ať opakované zprávy se stejnou adresou nedrží workery odchozím voláním. */
    private const int CERTIFICATE_FAILURE_SECONDS = 60;

    /** Cesta certifikátu SNS: `/SimpleNotificationService-<hex>.pem`, nic jiného se nestahuje. */
    private const string CERTIFICATE_PATH = '/^\/SimpleNotificationService-[0-9a-f]+\.pem\z/';

    /** Cesta potvrzení odběru: kořen služby, akce je v dotazu. */
    private const string SUBSCRIBE_PATH = '/^\/\z/';

    /**
     * Nejvyšší stáří zprávy (`Timestamp`). SNS zkouší doručit nejdéle hodinu (strop zásady doručení), druhá hodina je
     * rezerva na hodiny. Opakovaná podepsaná zpráva by i tak nic nezměnila (idempotence a monotónní stavy), okno jen
     * zkracuje dobu, po kterou jde zachycenou zprávu přehrát.
     */
    private const int MAX_AGE_SECONDS = 7200;

    /** O kolik smí být `Timestamp` v budoucnosti (rozdíl hodin). */
    private const int CLOCK_SKEW_SECONDS = 300;

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    /** Adresa certifikátu SNS v regionu tématu `$topicArn`; jinam se pro certifikát nesahá. */
    public static function isCertificateUrl(string $url, string $topicArn): bool
    {
        return self::isSnsUrl($url, $topicArn, self::CERTIFICATE_PATH, false);
    }

    /** Adresa potvrzení odběru v regionu tématu `$topicArn`; podvržená zpráva tak server nepošle jinam. */
    public static function isSubscribeUrl(string $url, string $topicArn): bool
    {
        return self::isSnsUrl($url, $topicArn, self::SUBSCRIBE_PATH, true);
    }

    /** Klient pro volání SNS: bez přesměrování (hostitel je ověřený jen u první adresy) a s krátkými limity. */
    public static function client(): PendingRequest
    {
        return Http::withoutRedirecting()->connectTimeout(3)->timeout(5);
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
        if (! self::isFresh($message['Timestamp'] ?? null)) {
            return 'stale';
        }
        $signed = self::signedString($message, $fields);
        $url = $message['SigningCertURL'] ?? null;
        $certificate = is_string($url) && self::isCertificateUrl($url, $topic) ? self::certificate($url) : null;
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

    /**
     * Https na `sns.<region tématu>.amazonaws.com` bez portu, přihlášení a fragmentu, s cestou podle `$path`;
     * dotaz jen u `$query`. Téma má tvar `arn:aws:sns:<region>:<účet>:<jméno>`.
     */
    private static function isSnsUrl(string $url, string $topicArn, string $path, bool $query): bool
    {
        $arn = explode(':', $topicArn);
        $parts = parse_url($url);
        if (count($arn) !== 6 || preg_match('/^[a-z0-9-]+\z/', $arn[3]) !== 1 || ! is_array($parts)) {
            return false;
        }

        return ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === "sns.{$arn[3]}.amazonaws.com"
            && ! isset($parts['port']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && ($query || ! isset($parts['query'])) && preg_match($path, $parts['path'] ?? '') === 1;
    }

    /** Je `Timestamp` zprávy čas nejvýš {@see self::MAX_AGE_SECONDS} starý (a ne z budoucnosti)? */
    private static function isFresh(mixed $timestamp): bool
    {
        if (! is_string($timestamp)) {
            return false;
        }
        try {
            $age = CarbonImmutable::parse($timestamp)->diffInSeconds(now(), false);
        } catch (Throwable) {
            return false;
        }

        return $age <= self::MAX_AGE_SECONDS && $age >= -self::CLOCK_SKEW_SECONDS;
    }

    /** Certifikát PEM z adresy SNS; `null`, když ho nejde stáhnout. Nestažený je v cache krátce. */
    private static function certificate(string $url): ?string
    {
        $key = 'sns-certificate:'.hash('sha256', $url);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }
        try {
            $pem = self::client()->get($url)->throw()->body();
        } catch (Throwable) {
            $pem = '';
        }
        if ($pem === '' || openssl_x509_read($pem) === false) {
            Cache::put($key, '', self::CERTIFICATE_FAILURE_SECONDS);

            return null;
        }
        Cache::put($key, $pem, self::CERTIFICATE_CACHE_SECONDS);

        return $pem;
    }
}
