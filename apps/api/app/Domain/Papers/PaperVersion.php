<?php

namespace App\Domain\Papers;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationAuthors;
use App\Domain\Company\Company;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Papers\Content\PaperContent;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Verze dokumentu: neměnný snímek názvu, bloků, stran a kdo má podepsat (vzor revize nabídky, ADR 0006). Každá
 * úprava je nová verze; řádek nezmění ani databáze.
 *
 * @property string $id
 * @property string $company_id
 * @property string $paper_id
 * @property int $number pořadí verze v dokumentu od 1
 * @property string $title
 * @property list<array{id: string, type: string, slots: array<string, mixed>}> $content bloky ({@see PaperContent})
 * @property array<string, mixed> $parties firma a zákazník v okamžiku zápisu ({@see Parties}); osobní údaj, do logu nepatří
 * @property list<string> $signers hodnoty {@see PaperContent::SIGNERS}
 * @property string $content_sha256 otisk celého snímku ({@see self::fingerprint()})
 * @property string $invocation_id příkaz, který verzi zapsal; autora z něj čte {@see InvocationAuthors}
 * @property CarbonImmutable $created_at
 */
final class PaperVersion extends Model
{
    use BelongsToCompany, HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['number' => 'integer', 'content' => 'array', 'parties' => 'array', 'signers' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /** Zapíše další verzi dokumentu `$paper`; volající drží zámek dokumentu ({@see Paper::forChange()}) nebo ho právě založil. */
    public static function write(ActionContext $context, Paper $paper, PaperOwner $owner, PaperContent $content, ?self $previous = null): self
    {
        $snapshot = [
            'title' => $content->title,
            'content' => $content->blocks,
            'parties' => ['company' => Parties::supplier(Company::current(), null), 'customer' => Parties::person($owner->customer)],
            'signers' => $content->signers,
        ];

        return self::query()->create([
            'paper_id' => $paper->id,
            'number' => ($previous->number ?? 0) + 1,
            ...$snapshot,
            'content_sha256' => self::hash($snapshot),
            'invocation_id' => $context->invocationId,
        ]);
    }

    /** SHA-256 kanonického JSON (RFC 8785) názvu, bloků, stran a `signers`, spočítaný z uložené verze. */
    public function fingerprint(): string
    {
        return self::hash(['title' => $this->title, 'content' => $this->content, 'parties' => $this->parties, 'signers' => $this->signers]);
    }

    /** @param  array<string, mixed>  $snapshot */
    private static function hash(array $snapshot): string
    {
        return hash('sha256', CanonicalJson::encode($snapshot));
    }
}
