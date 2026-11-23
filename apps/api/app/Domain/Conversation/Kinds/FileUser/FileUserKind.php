<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Files\StoredFiles;

/**
 * Soubor, který řemeslník (vlastník i člen) poslal parťákovi do svého rozhovoru (#504): `{"file_id": …}`,
 * k tomu volitelně věta `text`, kterou ho doprovodil (fotka účtenky, fotka z místa). Soubor ukládá
 * {@see ConversationFiles}; tady se jen hlídá tvar a že soubor ve firmě je. Čemu soubor odpovídá,
 * pozná model, ne kód.
 *
 * Aplikace v pohledu vidí jen větu: fotku poslala sama a jiný pohled zatím nepotřebuje. Model dostane
 * ID souboru jako data ({@see self::facts()}) ve vstupu tahu, který fotka spustí, i v historii, aby ho
 * předal nástroji.
 *
 * TODO(#504 B1): nástroj `read_receipt`, který soubor přečte; do té doby Bára fotku jen vidí jako odkaz.
 */
final readonly class FileUserKind implements EntryFacts
{
    public const string NAME = 'file_user';

    /** Pole obsahu se souborem. */
    public const string FILE = 'file_id';

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Tradesman;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs([]);
        PayloadFields::only($content->body, [self::FILE], ['text'], EntryContent::INVALID);
        $file = PayloadFields::id($content->body, self::FILE, EntryContent::INVALID);
        if (array_key_exists('text', $content->body)) {
            PayloadFields::message($content->body, 'text', EntryContent::INVALID);
        }
        if (! StoredFiles::exists($file ?? '')) {
            throw new Rejection('unknown_file', 'Soubor ve firmě neexistuje.');
        }
    }

    /** Soubor je odkaz pro nástroje, ne pokyn. */
    public function facts(array $entries): array
    {
        $facts = [];
        foreach ($entries as $entry) {
            $file = $entry->body[self::FILE] ?? null;
            if (is_string($file)) {
                $facts[$entry->id] = [self::FILE => $file];
            }
        }

        return $facts;
    }

    public function view(ConversationEntry $entry): EntryView
    {
        $text = $entry->body['text'] ?? null;

        return new EntryView(text: is_string($text) ? $text : null);
    }
}
