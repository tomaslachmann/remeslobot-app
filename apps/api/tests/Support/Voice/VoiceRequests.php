<?php

namespace Tests\Support\Voice;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Požadavky služby voice na `/internal/phone/*` podepsané podle kontraktu (#255). */
final class VoiceRequests
{
    public const string SECRET = 'testovaci-tajemstvi-jen-pro-voice-0001';

    /**
     * @param  array<string, mixed>|string  $body  pole, nebo syrové tělo
     * @return TestResponse<Response>
     */
    public static function post(TestCase $test, string $path, array|string $body): TestResponse
    {
        config(['services.voice.request_secret' => self::SECRET]);
        $raw = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->getTimestamp();

        return self::send($test, 'POST', $path, $raw, $timestamp, hash_hmac('sha256', "{$timestamp}\nPOST\n{$path}\n{$raw}", self::SECRET));
    }

    /**
     * Požadavek s hotovým podpisem; `null` = hlavička chybí.
     *
     * @return TestResponse<Response>
     */
    public static function send(TestCase $test, string $method, string $uri, string $body, ?string $timestamp, ?string $signature): TestResponse
    {
        return $test->call($method, $uri, server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_VOICE_TIMESTAMP' => $timestamp,
            'HTTP_X_VOICE_SIGNATURE' => $signature,
        ], is_string(...)), content: $body);
    }
}
