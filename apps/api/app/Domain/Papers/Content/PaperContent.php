<?php

namespace App\Domain\Papers\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Files\FileCustomer;
use App\Domain\Files\StoredFiles;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\PaperVersion;
use App\Support\Json\CanonicalJson;
use Illuminate\Support\Str;

/**
 * Ověřený obsah verze dokumentu: název, bloky a kdo má podepsat (CONTEXT: Dokument, #2285). Text píše model, kód mu
 * nerozumí a neskládá ho (ADR 0041), hlídá jen meze, tvar bloků a příslušnost fotek. Blok je
 * `{"id", "type", "slots"}`; `id` přiděluje kód a drží se napříč verzemi, takže nový blok ho nemá a ponechaný ho opíše.
 */
final readonly class PaperContent
{
    public const int MAX_TITLE = 200;

    public const int MAX_BLOCKS = 200;

    /** Nejvyšší délka všech bloků dohromady ve znacích JSON. */
    public const int MAX_LENGTH = 200_000;

    public const int MAX_PHOTOS = 30;

    /** Strany, které můžou dokument podepsat: firma a zákazník. Podpis sám je #2289. */
    public const array SIGNERS = ['company', 'customer'];

    public const string PHOTO_OF_OTHER_JOB = 'paper_photo_of_other_job';

    public const string PHOTO_OF_OTHER_CUSTOMER = 'paper_photo_of_other_customer';

    /**
     * @param  list<array{id: string, type: string, slots: array<string, mixed>}>  $blocks
     * @param  list<string>  $signers  hodnoty {@see self::SIGNERS} v tomto pořadí
     */
    private function __construct(public string $title, public array $blocks, public array $signers) {}

    /**
     * @param  array<array-key, mixed>  $blocks  bloky od volajícího
     * @param  array<array-key, mixed>  $signers
     * @param  PaperOwner  $owner  komu dokument patří; fotka jiného zákazníka nebo jiné zakázky se odmítne
     * @param  PaperVersion|null  $previous  verze, ze které úprava vychází: jen její `id` bloků smí obsah opsat
     *
     * @throws Rejection
     */
    public static function checked(string $title, array $blocks, array $signers, PaperOwner $owner, ?PaperVersion $previous = null): self
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new Rejection('invalid_paper_title', 'Název dokumentu musí mít 1 až '.self::MAX_TITLE.' znaků.');
        }
        if ($blocks === [] || count($blocks) > self::MAX_BLOCKS) {
            throw new Rejection('invalid_paper_length', 'Dokument musí mít 1 až '.self::MAX_BLOCKS.' bloků.');
        }
        $types = app(PaperBlockTypes::class);
        $known = array_column($previous->content ?? [], 'id');
        $checked = [];
        $photos = [];
        foreach (array_values($blocks) as $index => $block) {
            $block = self::block($block, $index + 1, $known);
            $type = $types->checked($block['type'], $block['slots'], $index + 1);
            $block['slots'] = $type->normalized($block['slots']);
            $photos = [...$photos, ...$type->fileIds($block['slots'])];
            $checked[] = $block;
        }
        $ids = array_column($checked, 'id');
        if (count(array_unique($ids)) !== count($ids)) {
            throw new Rejection('duplicate_paper_block', 'Dva bloky dokumentu mají stejné ID.');
        }
        if (mb_strlen(CanonicalJson::encode($checked)) > self::MAX_LENGTH) {
            throw new Rejection('invalid_paper_length', 'Dokument je moc dlouhý.');
        }
        self::checkPhotos(array_values(array_unique($photos)), $owner);

        return new self($title, $checked, self::signers($signers));
    }

    /**
     * Které části se proti verzi `$version` liší ({@see EditPaper::FIELDS}). Strany se porovnávají taky: opravená adresa
     * nebo nový zákazník zakázky je změna i se stejným textem. Porovnává kanonický tvar, protože databáze (`jsonb`)
     * pořadí klíčů nedrží.
     *
     * @param  array<string, mixed>  $parties  strany teď ({@see PaperOwner::parties()})
     * @return list<string>
     */
    public function changedFrom(PaperVersion $version, array $parties): array
    {
        return array_keys(array_filter([
            'title' => $this->title !== $version->title,
            'blocks' => CanonicalJson::encode($this->blocks) !== CanonicalJson::encode($version->content),
            'signers' => $this->signers !== $version->signers,
            'parties' => CanonicalJson::encode($parties) !== CanonicalJson::encode($version->parties),
        ]));
    }

    /**
     * Tvar bloku a jeho `id`: nový blok dostane nové, opsané musí být z předchozí verze.
     *
     * @param  array<array-key, mixed>  $known
     * @return array{id: string, type: string, slots: array<string, mixed>}
     *
     * @throws Rejection
     */
    private static function block(mixed $block, int $position, array $known): array
    {
        // Neznámé ID napřed: blok beze změny může přijít jen jako `id` a důvod o tvaru by volajícího zmátl.
        $id = is_array($block) ? $block['id'] ?? null : null;
        if ($id !== null && ! in_array($id, $known, true)) {
            throw new Rejection('unknown_paper_block', "Blok {$position} má ID, které předchozí verze dokumentu nezná. Nový blok pošli bez ID.", ['position' => $position]);
        }
        $type = is_array($block) ? $block['type'] ?? null : null;
        $slots = is_array($block) ? $block['slots'] ?? null : null;
        if (! is_array($block) || ! is_string($type) || ! is_array($slots) || array_diff(array_keys($block), ['id', 'type', 'slots']) !== []) {
            throw PaperBlockTypes::invalid($position, 'blok má jen `type`, `slots` a případně `id`');
        }
        /** @var array<string, mixed> $slots Klíče mimo schéma odmítne druh bloku. */
        $slots = $block['slots'];

        return ['id' => is_string($id) ? $id : (string) Str::uuid7(), 'type' => $type, 'slots' => $slots];
    }

    /**
     * Fotky jsou soubory firmy a dokument jde zákazníkovi, takže smí být jen jeho, nebo bez zákazníka (soubor firmy).
     * U dokumentu zakázky neprojde ani fotka z jiné zakázky téhož zákazníka; dokument na člověka smí fotku z kterékoli
     * jeho zakázky.
     *
     * TODO(#2290): stejné pravidlo drží `HandoverContent` jen podle zakázky; sjednotit, až bude protokol druhem dokumentu.
     * TODO(#137): fotka, kterou kontaktní osoba zakázky poslala do vlastní místnosti, se odmítne, protože zpráva zakázku nenese.
     *
     * @param  list<string>  $photos  ID malými písmeny
     *
     * @throws Rejection
     */
    private static function checkPhotos(array $photos, PaperOwner $owner): void
    {
        if (count($photos) > self::MAX_PHOTOS) {
            throw new Rejection('too_many_photos', 'Dokument může mít nejvýš '.self::MAX_PHOTOS.' fotek.');
        }
        $missing = array_values(array_filter($photos, fn (string $id): bool => ! StoredFiles::exists($id)));
        if ($missing !== []) {
            throw new Rejection('photo_not_found', 'Některé fotky nejsou mezi soubory firmy.', ['photo_file_ids' => $missing]);
        }
        $foreign = $owner->jobId === null ? [] : array_values(array_filter($photos, fn (string $id): bool => ! in_array(StoredFiles::jobOf($id), [null, $owner->jobId], true)));
        if ($foreign !== []) {
            throw new Rejection(self::PHOTO_OF_OTHER_JOB, 'Některé fotky patří k jiné zakázce.', ['photo_file_ids' => $foreign]);
        }
        $foreign = array_values(array_filter($photos, fn (string $id): bool => ! in_array(FileCustomer::ofFile($id), [null, $owner->customer->id], true)));
        if ($foreign !== []) {
            throw new Rejection(self::PHOTO_OF_OTHER_CUSTOMER, 'Některé fotky patří jinému zákazníkovi.', ['photo_file_ids' => $foreign]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $signers
     * @return list<string>
     *
     * @throws Rejection
     */
    private static function signers(array $signers): array
    {
        if (array_filter($signers, fn (mixed $signer): bool => ! in_array($signer, self::SIGNERS, true)) !== []) {
            throw new Rejection('invalid_paper_signers', 'Dokument může podepsat jen: '.implode(', ', self::SIGNERS).'.');
        }

        return array_values(array_filter(self::SIGNERS, fn (string $party): bool => in_array($party, $signers, true)));
    }
}
