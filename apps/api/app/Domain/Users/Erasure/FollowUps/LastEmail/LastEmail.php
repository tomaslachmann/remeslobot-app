<?php

namespace App\Domain\Users\Erasure\FollowUps\LastEmail;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Erasure\FollowUps\ErasureFollowUp;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Poslední e-mail „účet je smazaný“ na adresu z registrace (zakladatel 23. 12. 2026 v #1627: „Ano, e-mail v dílu 2“).
 * Odchází až po výmazu, takže říká, co se už stalo; údaj kroku je adresa. Kdo e-mail nemá, nedostane nic. Věty platí
 * i pro člověka z firmy, která běží dál.
 */
final readonly class LastEmail implements ErasureFollowUp
{
    public const string SUBJECT = 'Účet v Remeslobotovi je smazaný';

    public const string TEXT = "Účet v Remeslobotovi je smazaný a obnovit už nejde.\n\n"
        .'Tohle je poslední e-mail, který ti k němu posíláme.';

    public function __construct(private EmailDriver $driver) {}

    public function name(): string
    {
        return 'last_email';
    }

    public function complete(string $payload): void
    {
        if (! $this->driver->delivers()) {
            Log::warning('Poslední e-mail o smazaném účtu neodešel: odesílání e-mailů není zapnuté.');

            return;
        }
        $result = $this->driver->send(EmailMessage::system($payload, self::SUBJECT, self::TEXT));
        if ($result->status !== OutboundStatus::Sent) {
            throw new RuntimeException('E-mail o smazaném účtu neodešel: '.($result->reason ?? $result->status->value));
        }
    }
}
