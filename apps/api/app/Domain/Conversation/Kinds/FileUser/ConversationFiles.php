<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Soubor od řemeslníka do jeho rozhovoru s parťákem (#504): uloží ho jako cizí vstup do souborů firmy
 * ({@see Files::storeIncoming()}, kontrola virů běží po uložení) a připíše záznam {@see FileUserKind}.
 * Volá se mimo transakci: soubor vzniká mimo ni.
 *
 * Klíčem idempotence je ID záznamu jako u textu ({@see Conversation::append()}): týž obsah dá týž
 * soubor, takže opakovaný požadavek vrátí uložený záznam a druhý nevznikne.
 */
final readonly class ConversationFiles
{
    /** Subjekt souboru: firma. Ke komu soubor patří (zakázka, náklad), rozhodne až tah. */
    private const string SUBJECT = 'company';

    /**
     * Do rozhovoru jdou zatím jen obrázky, do 20 MB podle `ContentPolicy` (rozhodnutí orchestrátora 23. 11. 2026
     * v review #1422). Video ani PDF v rozsahu nejsou a soubor `conversation_file` se nemaže.
     */
    private const string MEDIA_TYPE = 'image';

    public function __construct(private Files $files, private Conversation $conversation) {}

    /**
     * @param  resource  $contents
     *
     * @throws FileRejected nepovolený typ, jiný než obrázek, příliš velký soubor, noční údržba kontroly virů
     * @throws Rejection
     */
    public function append(Actor $actor, string $entryId, mixed $contents, ?string $text): Result
    {
        $company = $actor->companyId;
        $userId = $actor->id;
        if ($actor->kind !== ActorKind::Tradesman || $company === null || $userId === null) {
            throw new LogicException('Soubor do rozhovoru posílá jen řemeslník sám.');
        }
        $fileId = $this->files->storeIncoming($actor, $contents, self::SUBJECT, $company, ConversationFileRetention::NAME, self::MEDIA_TYPE);
        $body = [FileUserKind::FILE => $fileId, ...($text === null ? [] : ['text' => $text])];

        return UserContext::run($userId, fn (): Result => $this->conversation->append(
            $actor,
            new AppendEntry(strtolower($entryId), $userId, FileUserKind::NAME, $body),
        ));
    }
}
