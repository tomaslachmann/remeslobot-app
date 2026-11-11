<?php

namespace App\Domain\Conversation\Kinds\LearnedWeek;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\LearnedWeek\LearnedWeekBlock;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Learned\LearnedWeek;
use Illuminate\Support\Str;

/**
 * Týdenní shrnutí „Tento týden jsem se naučila“ (#286): `{"memory_ids": […]}`, co si Bára v týdnu
 * zapamatovala a vlastník rozhovoru to smí vidět. Píše ho systém plánovačem bez modelu, jen když
 * něco přibylo ({@see LearnedWeek}).
 *
 * Záznam drží jen ID, žádný text paměti: aplikace i historie tahu ho vidí jako blok
 * {@see LearnedWeekBlock} s tím, co Bára z těch pamětí drží teď. Co mezitím zapomněla, ve shrnutí
 * není ani zpětně; když nezbude nic, záznam se neukáže.
 */
final readonly class LearnedWeekKind implements EntryKind
{
    public const string NAME = 'learned_week';

    private const string IDS = 'memory_ids';

    public function __construct(private LearnedWeek $week) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs([]);
        PayloadFields::only($content->body, [self::IDS], [], EntryContent::INVALID);
        foreach (PayloadFields::texts($content->body, self::IDS, EntryContent::INVALID) as $id) {
            if (! Str::isUuid($id)) {
                throw new Rejection(EntryContent::INVALID, 'Pole '.self::IDS.' musí být seznam UUID.');
            }
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        /** @var list<string> $ids ověřené při zápisu */
        $ids = $entry->body[self::IDS] ?? [];
        $memories = array_map(fn (array $memory): array => [
            'address' => (new RecordAddress(MemoriesRecordKind::NAME, $memory['id']))->toString(),
            ...array_diff_key($memory, ['id' => true]),
        ], $this->week->held($entry->user_id, $ids, Company::current()->timezone));

        return $memories === [] ? new EntryView : new EntryView(block: new Block(LearnedWeekBlock::NAME, ['memories' => $memories]));
    }
}
