<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\ToolCall;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionException;

/**
 * Slepý fake model jako výchozí (#1661). Každý test s `Tests\TestCase` ho dostane v `setUp`
 * ({@see self::begin()}) a na konci testu se vyhodnotí ({@see self::finish()}).
 *
 * - Fake smí ve volání nástroje použít jen id (UUID, kurzor, `window_id`, `place_id`), které je v promptu,
 *   který dostal. Jinak test na konci spadne s „fake poslal id, které v promptu není“.
 * - Test, který id zná oprávněně (například hlídá pevné id ze své přípravy), to řekne výslovně:
 *   `BlindFake::knows($id, 'důvod')`.
 * - Test, který slepý fake dnes neprojde, je na seznamu {@see Exemptions} (jen se zkracuje).
 * - Prostředí `BLIND_FAKE_REPORT=<soubor>`: nálezy se jen zapíšou jako řádky JSON a nic nepadá
 *   (z toho vznikne seznam výjimek).
 */
final class BlindFake
{
    /** @var list<Violation> */
    private static array $violations = [];

    /** @var array<string, string> */
    private static array $known = [];

    private static string $test = '';

    private static string $testFile = '';

    /** Nahradí ovladač `fake` slepým a vynuluje stav testu. */
    public static function begin(Application $app, object $test): void
    {
        self::$violations = [];
        self::$known = [];
        self::$test = $test::class.'::'.(method_exists($test, 'name') ? $test->name() : '');
        self::$testFile = self::fileOf($test);

        $app->bind(FakeDriver::class, fn (Application $app) => new BlindDriver($app->make(FakeModel::class)));
    }

    /**
     * Test zná `$id` oprávněně; `$reason` říká proč (povinný).
     */
    public static function knows(string $id, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('BlindFake::knows() potřebuje důvod, proč test id zná bez promptu.');
        }

        self::$known[strtolower($id)] = $reason;
    }

    /** Zkontroluje volání nástroje proti promptu; nález zapíše. */
    public static function inspect(Prompt $prompt, ToolCall $call): void
    {
        $seen = PromptText::of($prompt);

        foreach (Identifiers::in($call) as $id) {
            if (! $seen->contains($id) && ! isset(self::$known[strtolower($id)])) {
                self::$violations[] = new Violation($call->name, $id);
            }
        }
    }

    /**
     * Nálezy dosavadního testu; test, který kontrolu zkouší, je tím odebere, aby neshodily test.
     *
     * @internal jen pro testy samotného slepého fake a pro zahození nálezu z přípravného tahu scény
     *
     * @return list<Violation>
     */
    public static function takeViolations(): array
    {
        $taken = self::$violations;
        self::$violations = [];

        return $taken;
    }

    /** Konec testu: nález shodí test, když není na seznamu výjimek (nebo když se jen hlásí). */
    public static function finish(): void
    {
        $violations = self::takeViolations();

        if ($violations === []) {
            return;
        }

        if (is_string($report = getenv('BLIND_FAKE_REPORT')) && $report !== '') {
            foreach ($violations as $violation) {
                file_put_contents($report, json_encode(['file' => self::$testFile, 'test' => self::$test, 'tool' => $violation->tool, 'id' => $violation->id], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
            }

            return;
        }

        if (Exemptions::covers(self::$testFile)) {
            return;
        }

        Assert::fail("Slepý fake: {$violations[0]->message()}. Skutečný model ho nezná. Vezmi ho z promptu (třeba ToolMemories::remembered), nebo ho výslovně oznam BlindFake::knows(\$id, 'důvod'). Nových testů na seznam výjimek (".Exemptions::FILE.') se nepřidává.'.(count($violations) > 1 ? ' Dalších nálezů: '.(count($violations) - 1).'.' : ''));
    }

    /** Soubor testu od `apps/api`. Pest drží cestu ve statické vlastnosti `__filename`. */
    private static function fileOf(object $test): string
    {
        $class = new ReflectionClass($test);

        try {
            $file = $class->getProperty('__filename')->getValue();
        } catch (ReflectionException) {
            $file = $class->getFileName();
        }

        $root = base_path().DIRECTORY_SEPARATOR;

        return is_string($file) ? str_replace($root, '', $file) : '';
    }
}
