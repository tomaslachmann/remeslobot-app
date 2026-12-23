<?php

namespace App\Domain\Email\Drivers\Ses;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailAttachment;
use App\Domain\Email\EmailImage;
use App\Domain\Email\EmailMessage;
use App\Domain\Email\Ses\Status\SesEvent;
use App\Domain\Email\Ses\Status\SesStatusReceipts;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Outbound\OutboundStatus;
use AsyncAws\Core\Credentials\ConfigurationProvider;
use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\Core\Exception\UnparsableResponse;
use AsyncAws\Ses\Enum\AttachmentContentDisposition;
use AsyncAws\Ses\Enum\AttachmentContentTransferEncoding;
use AsyncAws\Ses\Input\SendEmailRequest;
use AsyncAws\Ses\SesClient;
use AsyncAws\Ses\ValueObject\Attachment;
use AsyncAws\Ses\ValueObject\Body;
use AsyncAws\Ses\ValueObject\Content;
use AsyncAws\Ses\ValueObject\Destination;
use AsyncAws\Ses\ValueObject\EmailContent;
use AsyncAws\Ses\ValueObject\Message;
use AsyncAws\Ses\ValueObject\MessageHeader;
use AsyncAws\Ses\ValueObject\MessageTag;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ovladač e-mailu přes Amazon SES (#2005): SESv2 `SendEmail` (klient `async-aws/ses`, rozhodnutí zakladatele 13. 12. 2026)
 * s konfigurační sadou `email.ses.configuration_set` a štítky {@see SesEvent::tags()}. Přílohy (#2036) jdou v jednoduché
 * zprávě (`Simple.Attachments`, SESv2 je od `async-aws/ses` 1.17 umí): MIME skládá SES, ne my. Příloha nesmí odeslání
 * zablokovat: když SES zprávu s přílohou odmítne (4xx kromě 429, nic neodešlo), táž zpráva odejde jednou znovu bez
 * přílohy, jen s odkazem v textu, a do logu jde varování. Obrázek v těle (#1595, platební QR) jde stejnou cestou jako
 * vložená příloha (`INLINE` s `ContentId`), na kterou odkazuje tělo HTML vedle textu; odmítnutá zpráva s obrázkem odejde
 * znovu jen jako text. Odpověď na e-mail zákazníka nese `ReplyToAddresses` a hlavičky vlákna (`Simple.Headers`, #242);
 * zpráva odmítnutá s hlavičkami vlákna odejde znovu bez nich. Výsledek se neví (5xx, 429, síť) se nemění: znovu se nic neposílá. Konfigurační sada publikuje
 * události (doručeno, vrácení, stížnost) do tématu SNS, které páruje webhook událostí SES ({@see SesStatusReceipts}).
 *
 * Výsledek: odpověď s `MessageId` je přijato; výpadek spojení (i během těla odpovědi), časový strop, nečitelná odpověď, 429 a 5xx se neví (nikdy nové odeslání,
 * klient SES je bez opakování, {@see self::client()}); ostatní 4xx je odmítnuto s kódem důvodu podle kódu chyby AWS,
 * jinak podle stavu HTTP. Do logu jde jen stav, kód chyby AWS a reference pokusu: adresa, text ani klíč ne.
 */
final readonly class SesEmailSender implements EmailDriver
{
    /** Kód důvodu odmítnutí podle kódu chyby SES (strukturovaný identifikátor z odpovědi AWS). */
    private const array CODES = [
        'MessageRejected' => 'email_message_rejected',
        'MailFromDomainNotVerifiedException' => 'email_sender_not_verified',
        'AccountSuspendedException' => 'provider_account_suspended',
        'SendingPausedException' => 'provider_sending_paused',
        'LimitExceededException' => 'provider_limit_exceeded',
    ];

    /** Kód důvodu odmítnutí podle stavu HTTP; jiný stav 4xx je {@see self::REJECTED}. */
    private const array STATUSES = [
        400 => 'provider_bad_request',
        401 => 'provider_unauthorized',
        403 => 'provider_forbidden',
        404 => 'provider_not_found',
    ];

    private const string REJECTED = 'provider_rejected';

    /** @param  Closure(): SesClient  $client  klient až při odeslání, ať sestavení registru ovladačů nic nestaví */
    public function __construct(private Closure $client) {}

    /**
     * Klient SES z `email.ses`: oblast, adresa API a přístupové údaje jen z konfigurace; proměnné `AWS_*` ani soubor
     * `~/.aws` nic nepřepíšou (jméno relace role blokuje `AWS_ROLE_ARN`). HTTP s časovými stropy z konfigurace a bez
     * opakování (výchozí klient async-aws opakuje 5xx a 429, tím by mohl e-mail odeslat dvakrát); celek musí být kratší
     * než `Dispatcher::STALE_MINUTES`. Test podstrčí falešné HTTP `$http`.
     */
    public static function client(?HttpClientInterface $http = null): SesClient
    {
        $region = self::setting('region') ?? 'eu-central-1';
        $configuration = array_filter([
            'region' => $region,
            'endpoint' => "https://email.{$region}.amazonaws.com",
            'accessKeyId' => self::setting('key'),
            'accessKeySecret' => self::setting('secret'),
            'roleSessionName' => 'remeslobot-ses',
        ], fn (?string $value): bool => $value !== null);

        $http ??= HttpClient::create([
            'timeout' => Config::float('email.ses.timeout'),
            'max_duration' => Config::float('email.ses.max_duration'),
        ]);

        return new SesClient($configuration, new ConfigurationProvider($http), $http);
    }

    public function name(): string
    {
        return SesEvent::PROVIDER;
    }

    public function send(EmailMessage $message): DispatchResult
    {
        $result = $this->attempt($message);
        if (! $message->hasExtras() || $result->status !== OutboundStatus::Failed) {
            return $result;
        }
        Log::warning('SES odmítl e-mail s přílohou, obrázkem nebo hlavičkami vlákna, odchází znovu jen jako text.', ['reference' => $message->reference, 'reason' => $result->reason]);

        return $this->attempt($message->plain());
    }

    /** Jedno odeslání `$message` do SES. */
    private function attempt(EmailMessage $message): DispatchResult
    {
        $trace = ['reference' => $message->reference];
        try {
            $messageId = ($this->client)()->sendEmail($this->request($message))->getMessageId();
        } catch (NetworkException|TransportExceptionInterface|UnparsableResponse $e) {
            // i spojení, které spadne až při stahování těla odpovědi 200, a tělo, které není JSON: rozhraní slibuje bez výjimky
            Log::warning('SES neodpověděl, výsledek odeslání e-mailu se neví.', [...$trace, 'exception' => $e::class]);

            return DispatchResult::unknown();
        } catch (HttpException $e) {
            return $this->failure($e, $trace);
        }
        if ($messageId === null || $messageId === '') {
            Log::warning('SES odpověděl bez ID zprávy, výsledek odeslání e-mailu se neví.', $trace);

            return DispatchResult::unknown();
        }

        return DispatchResult::sent($this->name(), $messageId);
    }

    /** Doručuje, jen když má přístupové údaje, oblast, konfigurační sadu a adresu odesílatele. */
    public function delivers(): bool
    {
        foreach (['region', 'key', 'secret', 'configuration_set', 'from'] as $name) {
            if (self::setting($name) === null) {
                return false;
            }
        }

        return true;
    }

    /** TODO(#242): adresa Báry podle firmy přijde s příjmem e-mailu; zatím jedna adresa z konfigurace pro všechny. */
    public function senderAddress(string $companyId): ?string
    {
        return self::setting('from');
    }

    /** Hodnota `email.ses.{$name}`; `null`, když chybí nebo je prázdná. */
    private static function setting(string $name): ?string
    {
        $value = config("email.ses.{$name}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @param  array<string, string>  $trace */
    private function failure(HttpException $e, array $trace): DispatchResult
    {
        $status = $e->getCode();
        $code = $e->getAwsCode();
        $context = [...$trace, 'status' => $status, 'aws_code' => $code];
        if (! $e instanceof ClientException || $status === 429) {
            Log::warning('SES odpověděl bez výsledku, výsledek odeslání e-mailu se neví.', $context);

            return DispatchResult::unknown();
        }
        $reason = self::CODES[$code ?? ''] ?? self::STATUSES[$status] ?? self::REJECTED;
        Log::warning('SES odmítl e-mail.', [...$context, 'reason' => $reason]);

        return DispatchResult::failed($reason);
    }

    private function request(EmailMessage $message): SendEmailRequest
    {
        $html = $message->html();
        $files = [...array_map(self::attachment(...), $message->attachments), ...array_map(self::image(...), $message->images)];

        return new SendEmailRequest([
            'FromEmailAddress' => $message->from,
            // Bez adresy pro odpověď a bez vlákna pole vůbec nejsou: požadavek je stejný jako před #242.
            'ReplyToAddresses' => $message->replyTo === null ? null : [$message->replyTo],
            'Destination' => new Destination(['ToAddresses' => [$message->to]]),
            'Content' => new EmailContent(['Simple' => new Message([
                'Subject' => new Content(['Data' => $message->subject, 'Charset' => 'UTF-8']),
                // Bez obrázku jen text, bez přílohy pole `Attachments` vůbec není: požadavek je stejný jako před #2036 a #1595.
                'Body' => new Body([
                    'Text' => new Content(['Data' => $message->text, 'Charset' => 'UTF-8']),
                    'Html' => $html === null ? null : new Content(['Data' => $html, 'Charset' => 'UTF-8']),
                ]),
                'Attachments' => $files === [] ? null : $files,
                'Headers' => $message->headers === [] ? null : array_map(
                    fn (string $name, string $value): MessageHeader => new MessageHeader(['Name' => $name, 'Value' => $value]),
                    array_keys($message->headers), array_values($message->headers),
                ),
            ])]),
            'ConfigurationSetName' => self::setting('configuration_set'),
            // Systémový e-mail bez firmy (#210) štítky nemá: není k čemu událost spárovat.
            'EmailTags' => $message->companyId === null ? null : self::tags($message->companyId, $message->reference),
        ]);
    }

    /** @return list<MessageTag> */
    private static function tags(string $companyId, string $reference): array
    {
        $tags = SesEvent::tags($companyId, $reference);

        return array_map(fn (string $name, string $value): MessageTag => new MessageTag(['Name' => $name, 'Value' => $value]), array_keys($tags), array_values($tags));
    }

    private static function attachment(EmailAttachment $attachment): Attachment
    {
        return new Attachment([
            'RawContent' => $attachment->content,
            'FileName' => $attachment->fileName,
            'ContentType' => $attachment->contentType,
            'ContentDisposition' => AttachmentContentDisposition::ATTACHMENT,
            'ContentTransferEncoding' => AttachmentContentTransferEncoding::BASE64,
        ]);
    }

    private static function image(EmailImage $image): Attachment
    {
        return new Attachment([
            'RawContent' => $image->content,
            'FileName' => $image->fileName,
            'ContentType' => EmailImage::CONTENT_TYPE,
            'ContentDisposition' => AttachmentContentDisposition::INLINE,
            'ContentId' => $image->contentId,
            'ContentTransferEncoding' => AttachmentContentTransferEncoding::BASE64,
        ]);
    }
}
