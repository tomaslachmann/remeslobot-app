<?php

namespace App\Domain\Rooms;

use App\Domain\People\Person;
use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zpráva v místnosti (CONTEXT: Zpráva), kořen agregátu. Vždy s autorem a kanálem.
 *
 * @property string $id
 * @property string $company_id
 * @property string $room_id
 * @property string|null $origin_room_id
 * @property bool $excluded_from_turn přesunutá historie není vstup nového tahu
 * @property bool $awaits_job_choice čeká, až řemeslník řekne, které zakázky se týká ({@see JobChoice}); do té doby není vstup tahu
 * @property string|null $dispatched_room_id místnost, ze které odchozí zpráva naposledy odešla (převzetí)
 * @property string|null $job_id kapitola zakázky, o které zpráva mluví (#137): odchozí ji nese z myšlení nad zakázkou, jiná zpráva zatím ne
 * @property MessageDirection $direction
 * @property AuthorKind $author_kind
 * @property string|null $author_person_id
 * @property string|null $sender_identifier_id identifikátor autora, ze kterého příchozí zpráva přišla (číslo SMS, volající, #1037); jinak null
 * @property string|null $author_user_id člen firmy, který zprávu napsal sám (`author_kind = tradesman`, #1211); jinak null
 * @property string $channel
 * @property string $body
 * @property array<mixed>|null $quarantine co z příchozí zprávy vzala karanténa ({@see self::extraction()})
 * @property string|null $provider
 * @property string|null $provider_message_id
 * @property int $version
 * @property OutboundStatus|null $status stav odchozí zprávy (§9.4), příchozí ho nemá
 * @property InitiatedBy|null $initiated_by původ odchozí zprávy
 * @property CarbonImmutable|null $dispatch_after konec okna na vrácení
 * @property CarbonImmutable|null $held_until zadržení tichými hodinami
 * @property string|null $send_window okno zahajovaných zpráv podle obsahu (modul `MessageWindow`)
 * @property CarbonImmutable|null $valid_until platí do: po této chvíli se zpráva neodešle
 * @property string|null $local_date den firmy odchozí zprávy: při zařazení, od převzetí den odeslání (strop)
 * @property string|null $idempotency_key
 * @property string|null $reply_to_id příchozí zpráva, na kterou odchozí odpovídá
 * @property string|null $status_reason kód důvodu, proč odchozí zpráva neodešla
 * @property bool $ai_disclosure začíná text odchozí zprávy oznámením AI
 * @property bool $allowed_when_silent smí odchozí zpráva ven i v režimu „mluvím jen já“ (podle obsahu při zařazení, #1175)
 *
 * @phpstan-import-type StoredAct from \App\Domain\Rooms\Outbound\Acts\MessageActs
 *
 * @property StoredAct|null $act úkon zprávy, o kterém rozhodují dohody, jak ho složilo zařazení ({@see MessageActs})
 * @property bool $held_as_assistant drží se podle pravidel Báry (vlastnost obsahu při zařazení, ne původ; `initiated_by` beze změny, #2064)
 * @property string|null $limit_waiver kód důvodu stropu odchozích zpráv, který řemeslník pro čekající pokus výslovně prominul
 * @property CarbonImmutable|null $confirmed_at řemeslník potvrdil „Poslat i tak?“
 * @property CarbonImmutable|null $age_since od kdy se počítá stáří pokusu po „Poslat i tak“ u stropu ({@see self::ageSince()})
 * @property bool $retries_unknown čekající pokus opakuje zprávu, o které se neví, jestli došla („Vrátit“ ji vrátí do `unknown`)
 * @property CarbonImmutable|null $delivered_at kdy poskytovatel hlásil doručení
 * @property CarbonImmutable|null $read_at kdy poskytovatel hlásil přečtení
 * @property string|null $template šablona zprávy
 * @property string|null $subject předmět, se kterým odchozí zpráva odešla e-mailem (#2006), nebo předmět příchozího e-mailu zákazníka (#242); jiné kanály ho nemají
 * @property string|null $email_message_id hlavička `Message-ID` příchozího e-mailu (#242); odpověď ji nese v `In-Reply-To`
 * @property string|null $email_references hlavička `References` příchozího e-mailu: starší zprávy vlákna oddělené mezerou
 * @property int|null $email_attachments kolik příloh příchozí e-mail nesl (#242); `null` u zprávy, která e-mailem nepřišla
 * @property array{same_content: int, rejected: list<string>}|null $email_attachment_outcome jak dopadlo uložení příloh e-mailu; `null`, dokud neskončilo
 * @property string|null $link_kind druh odkazu šablony (`MessageLink`, #277); text nese jen jeho zástupné místo
 * @property string|null $link_ref záznam odkazu, ze kterého modul druhu složí adresu (ID odkazu do portálu)
 * @property list<array<string, mixed>>|null $claims tvrzení odpovědi parťáka, jak prošla kontrolou (#793), nebo tvrzení šablony, která je chce v řádku (`MessageTemplate::recorded()`, #231); jiné zprávy je nemají
 * @property string|null $proposal_id návrh, kterým odpověď schválil řemeslník
 * @property string|null $approved_by kdo odpověď schválil
 * @property int $attempt pokus o odeslání
 * @property int $lookups dohledání u poskytovatele v tomto pokusu
 * @property-read Person|null $author člověk, který zprávu napsal (`author_person_id`)
 */
final class RoomMessage extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'room_messages';

    protected $guarded = [];

    /**
     * Čas s mikrosekundami: pořadí zpráv v místnosti je (`created_at`, `id`). Při zápisu ho
     * přepíše trigger časem databáze (`app_clock()`), i když ho volající zadá; čas od
     * poskytovatele patří do vlastního sloupce. Po zápisu se čas načte z databáze, aby model
     * nedržel čas PHP.
     */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    /**
     * Čas zápisu (`updated_at`) ze stejných hodin databáze jako `created_at` (#756 A5): podle něj
     * dispečer pozná zaseknuté odesílání a porovnává ho s hodinami databáze ({@see RoomTimeline::clock()}).
     */
    public function freshTimestamp(): Carbon
    {
        return Carbon::instance(app(RoomTimeline::class)->clock());
    }

    protected static function booted(): void
    {
        self::created(function (self $message): void {
            $message->setRawAttributes([...$message->getAttributes(), 'created_at' => $message->newQuery()->whereKey($message->id)->value('created_at')], sync: true);
        });
    }

    /**
     * Člověk, který zprávu napsal (zákazník, i kontaktní osoba); parťák a řemeslník ho nemají.
     *
     * @return BelongsTo<Person, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'author_person_id');
    }

    /**
     * Nejdřívější okamžik, kdy smí dispečer odchozí zprávu vzít k odeslání: konec okna na
     * vrácení, nebo tichých hodin, které ji drží, podle toho, co je později. Příchozí zpráva ho nemá.
     *
     * SQL dvojče tohoto pravidla je podmínka čekající zprávy ve funkci `outbound_messages_due`
     * (migrace `2026_11_06_000000_add_outbound_messages.php`), podle které dispečer zprávy
     * vybírá. Mění se spolu.
     */
    public function dueAt(): ?CarbonImmutable
    {
        return $this->held_until !== null && ($this->dispatch_after === null || $this->held_until > $this->dispatch_after)
            ? $this->held_until
            : $this->dispatch_after;
    }

    /**
     * Od kdy se počítá stáří zprávy ve frontě (kontrola stáří e-mailu při převzetí): od chvíle, kdy
     * mohla odejít ({@see self::dueAt()}). Pokus po „Poslat i tak“ u stropu má nové okno na vrácení,
     * stáří ale dál počítá od původního okamžiku (`age_since`, #752); pozdější tiché hodiny ho
     * posunou jako u každé zprávy.
     */
    public function ageSince(): ?CarbonImmutable
    {
        if ($this->age_since === null) {
            return $this->dueAt();
        }

        return $this->held_until !== null && $this->held_until > $this->age_since ? $this->held_until : $this->age_since;
    }

    /**
     * Odešla zpráva k zákazníkovi, nebo možná odešla? Stav z {@see OutboundStatus::left()}, nebo nový
     * pokus zprávy, o které se neví, jestli došla (`retries_unknown`, #752): ta ve frontě možná odešla už
     * předtím. Příchozí zpráva stav nemá a neodešla.
     */
    public function mayHaveLeft(): bool
    {
        return in_array($this->status, OutboundStatus::left(), true) || $this->retries_unknown;
    }

    /**
     * Odchozí zprávy, které zákazníkovi zůstaly: odešly, nebo na odeslání čekají. Vrácené, stažené a nedoručené
     * ({@see OutboundStatus::dropped()}) ne, ty zákazník nemá. Čte ve firmě z kontextu volajícího.
     *
     * @return Builder<self>
     */
    public static function kept(): Builder
    {
        return self::query()->where('direction', MessageDirection::Outbound)->whereNotIn('status', OutboundStatus::dropped());
    }

    /**
     * Odchozí zprávy se šablonou zprávy `$template`, které zákazníkovi zůstaly ({@see self::kept()}).
     *
     * @return Builder<self>
     */
    public static function keptTemplate(string $template): Builder
    {
        return self::kept()->where('template', $template);
    }

    /**
     * Co z příchozí zprávy mailu, SMS nebo sdílení vzala karanténa (#105); `null` u zprávy, která
     * karanténou nešla (výloha, telefon, odchozí).
     */
    public function extraction(): ?Extraction
    {
        return Extraction::fromStored($this->quarantine);
    }

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'author_kind' => AuthorKind::class,
            'status' => OutboundStatus::class,
            'initiated_by' => InitiatedBy::class,
            'dispatch_after' => 'immutable_datetime',
            'held_until' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'ai_disclosure' => 'boolean',
            'allowed_when_silent' => 'boolean',
            'held_as_assistant' => 'boolean',
            'quarantine' => 'array',
            'email_attachment_outcome' => 'array',
            'claims' => 'array',
            'act' => 'array',
            'confirmed_at' => 'immutable_datetime',
            'age_since' => 'immutable_datetime',
            'retries_unknown' => 'boolean',
            'attempt' => 'integer',
            'lookups' => 'integer',
            'version' => 'integer',
        ];
    }

    /** Zpráva ze šablony, kterou Bára zahájila a řemeslník schválil na kartě (`TemplateReply`): text je z kódu, ne odpověď. */
    public function approvedTemplate(): bool
    {
        return $this->proposal_id !== null && $this->template !== null;
    }

    /**
     * Zprávy `$messages` bez schválených šablon ({@see self::approvedTemplate()}, SQL dvojče; mění se spolu): mají původ
     * `tradesman`, ale zákazníkovi na jeho zprávu neodpovídají, takže reakcí ani odpovědí nejsou (#1281).
     *
     * @param  Builder<self>  $messages
     * @return Builder<self>
     */
    public static function withoutApprovedTemplates(Builder $messages): Builder
    {
        return $messages->where(fn (Builder $message) => $message->whereNull('proposal_id')->orWhereNull('template'));
    }
}
