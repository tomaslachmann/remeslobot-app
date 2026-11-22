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
use App\Domain\Memories\Learned\LearnedAgreements;
use App\Domain\Memories\Learned\LearnedWeek;
use Illuminate\Support\Str;

/**
 * Týdenní shrnutí „Tento týden jsem se naučila“ (#286): `{"memory_ids": […], "rule_version_ids": […]}`
 * (aspoň jedno pole, každé neprázdné). Nese, co si Bára v týdnu zapamatovala a vlastník rozhovoru
 * to smí vidět, a které dohody z jejího návrhu řemeslník potvrdil (#1222). Píše ho systém
 * plánovačem bez modelu, jen když něco přibylo ({@see LearnedWeek}).
 *
 * Záznam drží jen ID, žádný text paměti ani dohody: aplikace i historie tahu ho vidí jako blok
 * {@see LearnedWeekBlock} s tím, co Bára z těch pamětí a dohod drží teď. Co mezitím zapomněla nebo
 * co řemeslník vypnul, ve shrnutí není ani zpětně; když nezbude nic, záznam se neukáže.
 */
final readonly class LearnedWeekKind implements EntryKind
{
    public const string NAME = 'learned_week';

    public const string MEMORY_IDS = 'memory_ids';

    public const string RULE_VERSION_IDS = 'rule_version_ids';

    public function __construct(private LearnedWeek $week, private LearnedAgreements $agreements) {}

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
        PayloadFields::only($content->body, [], [self::MEMORY_IDS, self::RULE_VERSION_IDS], EntryContent::INVALID);
        if ($content->body === []) {
            throw new Rejection(EntryContent::INVALID, 'Shrnutí týdne musí něco obsahovat.');
        }
        foreach (array_keys($content->body) as $field) {
            foreach (PayloadFields::texts($content->body, $field, EntryContent::INVALID) as $id) {
                if (! Str::isUuid($id)) {
                    throw new Rejection(EntryContent::INVALID, "Pole {$field} musí být seznam UUID.");
                }
            }
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        /** @var list<string> $ids ověřené při zápisu */
        $ids = $entry->body[self::MEMORY_IDS] ?? [];
        /** @var list<string> $ruleVersionIds ověřené při zápisu */
        $ruleVersionIds = $entry->body[self::RULE_VERSION_IDS] ?? [];
        $timezone = Company::current()->timezone;
        $memories = array_map(fn (array $memory): array => [
            'address' => (new RecordAddress(MemoriesRecordKind::NAME, $memory['id']))->toString(),
            ...array_diff_key($memory, ['id' => true]),
        ], $this->week->held($entry->user_id, $ids, $timezone));
        $agreements = $this->agreements->held($ruleVersionIds, $timezone);

        return $memories === [] && $agreements === [] ? new EntryView : new EntryView(block: new Block(LearnedWeekBlock::NAME, ['memories' => $memories, 'agreements' => $agreements]));
    }
}
