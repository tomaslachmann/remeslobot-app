<?php

namespace App\Domain\Exports\Parts\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Memories\MemoryAudience;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\Timezone;
use Generator;
use LogicException;

/**
 * Rozhovor řemeslníka s Bárou (#1622; zakladatel 23. 12. 2026: „Ano, i rozhovor s Bárou“), `conversation.json`: co kdo
 * napsal a co Bára ukázala, jak to podle druhu záznamu vidí aplikace ({@see EntryKinds}). Záznam, který sám nic neříká
 * (místo karty nebo kroku, místo po výmazu člověka), tu není; přemýšlení Báry je vnitřní záznam.
 *
 * Rozhovor vidí jen jeho člen, archiv si ale stáhne kterýkoli. Proto je v něm jen ve firmě s jediným aktivním členem,
 * stejně jako paměť o řemeslníkovi ({@see MemoryAudience::everyMember()}). Rozhoduje se při každé dávce znovu.
 */
final readonly class ConversationPart implements ExportPart
{
    /** Pole obsahu záznamu se souborem, který řemeslník poslal; jako data, ne přes druh záznamu z cizí domény (#538). */
    private const string FILE = 'file_id';

    public function __construct(private EntryKinds $kinds) {}

    public function name(): string
    {
        return 'conversation';
    }

    public function title(): string
    {
        return 'Rozhovor v aplikaci';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        $archive->addText('conversation.json', (new RecordsFile($system))->addPages(fn (): Generator => $this->pages($company))->chunks());
    }

    /** @return Generator<int, list<array<string, mixed>>> */
    private function pages(string $company): Generator
    {
        $after = 0;
        do {
            [$records, $after] = CompanyContext::run($company, function () use ($after): array {
                $members = Membership::activeUserIds();

                return count($members) === 1 ? UserContext::run($members[0], fn (): array => $this->page($members[0], $after)) : [[], null];
            });
            yield $records;
        } while ($after !== null);
    }

    /**
     * Záznamy po pořadí `$after`; ID záznamu smí dát telefon, takže pořadí rozhovoru říká jen `seq`.
     *
     * @return array{list<array<string, mixed>>, int|null} záznamy a pořadí, po kterém pokračuje další stránka
     */
    private function page(string $userId, int $after): array
    {
        $entries = ConversationEntry::query()->where('user_id', $userId)->where('seq', '>', $after)->orderBy('seq')->limit(RecordsFile::CHUNK)->get();
        $timezone = Company::current()->timezone;
        $records = array_filter($entries->map(fn (ConversationEntry $entry): ?array => $this->record($entry, $timezone))->all());

        return [array_values($records), $entries->count() === RecordsFile::CHUNK ? $entries->last()?->seq : null];
    }

    /** @return array<string, mixed>|null */
    private function record(ConversationEntry $entry, Timezone $timezone): ?array
    {
        $kind = $this->kinds->stored($entry->kind);
        $view = $kind->view($entry);
        $file = $entry->body[self::FILE] ?? null;
        if ($view->text === null && $view->block === null && $file === null) {
            return null;
        }

        return [
            'address' => RecordsFile::address('conversation_entries', $entry->id),
            'written_by' => $kind->author()->value,
            'text' => $view->text,
            'block' => $view->block?->body(),
            // Kde je soubor v archivu, říká `files.json`.
            'file_id' => $file,
            'created_at' => RecordsFile::instant($entry->created_at, $timezone),
        ];
    }
}
