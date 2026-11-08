<?php

namespace Tests\Support\Outbound;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\Questions\Notes\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestions;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Otázka „Poslat znovu?“ v testu: dokud `$refuse`, vrátí odmítnutí výsledkem (jako `raise`,
 * který návrh nezaloží), pak se zeptá skutečným modulem.
 */
final class RefusingResendQuestion implements WithdrawalQuestion
{
    public static bool $refuse = true;

    public static function bind(): void
    {
        self::$refuse = true;
        app()->bind(WithdrawalQuestions::class, fn () => new WithdrawalQuestions([new self]));
    }

    public function name(): string
    {
        return ResendQuestion::NAME;
    }

    public function keyPrefix(string $messageId): string
    {
        return app(ResendQuestion::class)->keyPrefix($messageId);
    }

    public function closingNote(RoomMessage $message): ClosingNote
    {
        return app(ResendQuestion::class)->closingNote($message);
    }

    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): Result
    {
        return self::$refuse
            ? new Result(Outcome::Rejected, (string) Str::uuid7(), ['code' => 'test_refused'], 'Test otázku odmítl.')
            : app(ResendQuestion::class)->ask($message, $attempt, $reason, $localDate);
    }
}
