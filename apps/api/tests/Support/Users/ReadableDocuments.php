<?php

namespace Tests\Support\Users;

use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\ReadableDocument;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Dokumenty k přečtení a jejich zobrazení u uživatele v testech (#178, #342): registrace a znění,
 * jak je pošle mobil, zapsaná zobrazení a dočasný dokument se dvěma vydanými zněními.
 */
final class ReadableDocuments
{
    /**
     * Registrace telefonem se souhlasy, nabídnutými a otevřenými dokumenty (jak je pošle mobil).
     *
     * @param  list<array<string, mixed>>  $offered
     * @param  list<array<string, mixed>>  $opened
     * @return TestResponse<Response>
     */
    public static function register(TestCase $test, array $offered, array $opened = [], ?string $phone = null): TestResponse
    {
        $phone ??= SignIns::freshPhone();
        SignIns::requestCode($test, $phone)->assertStatus(202);

        return $test->postJson('/api/auth/phone', [
            'phone' => $phone, 'code' => SignIns::lastCode($phone), 'device' => SignIns::device(),
            ...SignIns::acceptance(), 'documents' => $offered, 'opened_documents' => $opened,
        ]);
    }

    /** @return array<string, mixed> informace o údajích v aktuálním znění, jak ji pošle mobil */
    public static function privacyNotice(): array
    {
        return ['name' => 'privacy_notice', ...SignIns::reference(app(LegalDocuments::class)->get('privacy_notice')->current())];
    }

    /** @return list<array<string, mixed>> zapsaná zobrazení uživatele (pod jeho RLS) */
    public static function viewsOf(string $userId): array
    {
        return UserContext::run($userId, fn () => DB::table('user_document_views')->orderBy('kind')->orderBy('version')
            ->get(['kind', 'version', 'content_hash', 'language', 'offered_at', 'opened_at'])->map(fn (object $row) => (array) $row)->all());
    }

    /** Čas, jak ho vrátí databáze. */
    public static function databaseNow(): string
    {
        return (string) DB::scalar('select ?::timestamptz::text', [now()->toIso8601String()]);
    }

    /**
     * Dočasně registrovaný dokument k přečtení `test_document` se zněními `2026-11-03.1`
     * a `2026-11-04.1` (aktuální); `$run` dostane starší a aktuální znění.
     */
    public static function withTwoVersions(Closure $run): void
    {
        $directory = sys_get_temp_dir().'/legal-'.bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents("{$directory}/2026-11-03.1.cs.md", "# Zkušební dokument\n");
        file_put_contents("{$directory}/2026-11-04.1.cs.md", "# Zkušební dokument, nové znění\n");
        $extra = new class($directory) implements ReadableDocument
        {
            public function __construct(private string $directory) {}

            public function name(): string
            {
                return 'test_document';
            }

            public function title(): string
            {
                return 'Zkušební dokument';
            }

            public function current(): LegalText
            {
                return LegalText::of($this->directory, '2026-11-04.1');
            }
        };
        app()->instance(LegalDocuments::class, new LegalDocuments([...app(LegalDocuments::class)->all(), $extra]));

        try {
            $run(LegalText::of($directory, '2026-11-03.1'), LegalText::of($directory, '2026-11-04.1'));
        } finally {
            array_map(unlink(...), glob("{$directory}/*") ?: []);
            rmdir($directory);
        }
    }
}
