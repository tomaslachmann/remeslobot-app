<?php

namespace App\Domain\Users\Gender;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Thinking;
use App\Domain\People\Names\PersonNameAsk;
use Illuminate\Contracts\Container\Container;

/**
 * Otázka na model: v jakém rodě se o členovi firmy se jménem `$name` mluví (#992, ADR 0041). Stejný
 * vzor jako tvary jména zákazníka ({@see PersonNameAsk}): jen přes port,
 * jméno je v první zprávě jako data a odpověď je JSON podle schématu. Volá se za firmu, do které
 * účet vstoupil, z `CompanyContext::actingFor()`; záznam volání a útrata jsou její.
 */
final readonly class AccountGenderAsk
{
    public const string PURPOSE = 'account_gender';

    /** Odpověď modelu, když rod ze jména jistě nepozná; účet pak rod nedostane. */
    public const string UNKNOWN = 'unknown';

    private const Thinking THINKING = Thinking::Off;

    private const Effort EFFORT = Effort::Low;

    private const string SCHEMA_NAME = 'account_gender';

    /** Jedno slovo; víc nikdy nepotřebuje. */
    private const int MAX_TOKENS = 50;

    private const string DESCRIPTION = 'Rod, ve kterém se o členovi firmy česky mluví: female (řekla, byla), male (řekl, byl), '
        .'unknown, když to ze jména jisté není.';

    public function __construct(private Container $container) {}

    /** @throws ModelFailed */
    public function assertSupported(): void
    {
        $this->container->make(Model::class)->assertSupports(self::THINKING, self::EFFORT);
    }

    /**
     * Rod účtu, nebo `null`, když ho model ze jména jistě nepozná. Hotovou odpověď mimo schéma
     * odmítne už port ({@see ModelFailed}); useknutou nebo odmítnutou port propustí, tu odmítne tady.
     *
     * @throws ModelFailed
     */
    public function ask(string $name): ?AccountGender
    {
        $prompt = new Prompt(
            system: (string) file_get_contents(__DIR__.'/instructions.md'),
            messages: [Message::user(json_encode(['name' => $name], StrictSchema::JSON_FLAGS))],
            purpose: self::PURPOSE,
            maxTokens: self::MAX_TOKENS,
            outputSchema: new OutputSchema(self::SCHEMA_NAME, json_encode(StrictSchema::object([
                'gender' => ['type' => 'string', 'enum' => self::answers(), 'description' => self::DESCRIPTION],
            ]), StrictSchema::JSON_FLAGS)),
            effort: self::EFFORT,
            thinking: self::THINKING,
        );
        // Port se sestaví až teď: model je z konfigurace (`--model` eval sady) v tu chvíli.
        $reply = $this->container->make(Model::class)->reply($prompt);
        if ($reply->stopReason !== StopReason::EndTurn) {
            throw ModelFailed::because("Model rod nedal (stop_reason {$reply->stopReason->value}).");
        }
        /** @var array{gender: string} $answer */
        $answer = json_decode($reply->text(), true, flags: JSON_THROW_ON_ERROR);

        return AccountGender::tryFrom($answer['gender']);
    }

    /**
     * Co smí model odpovědět: rody účtu a {@see self::UNKNOWN}.
     *
     * @return list<string>
     */
    public static function answers(): array
    {
        return [...array_column(AccountGender::cases(), 'value'), self::UNKNOWN];
    }
}
