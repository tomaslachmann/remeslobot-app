<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Support\Registry\NamedRegistry;
use Illuminate\Support\Str;

/**
 * Registr oblastí zpráv ({@see TemplateArea}, pod {@see RoomsServiceProvider::TEMPLATE_AREAS}). Z něj berou oblasti
 * dohoda „nikdy nezahajuj“ ({@see MessageAreas}) i nástroj, kterým Bára u vlastního textu oblast označí (#260).
 * Klíčem je jméno oblasti ({@see TemplateArea::name()}); každá šablona zařazení říká výslovně (#1613), jádro šablon
 * na modul oblasti neodkazuje.
 *
 * @extends NamedRegistry<TemplateArea>
 */
final class TemplateAreas extends NamedRegistry implements MessageAreas
{
    /** @var list<array{area: string, topic: string}>|null */
    private ?array $ofTemplates = null;

    public function about(string $name): ?string
    {
        return $this->find($name)?->about();
    }

    public function banSentence(string $name): ?string
    {
        $area = $this->find($name);
        if ($area instanceof DescribesBan) {
            return $area->banSentence();
        }

        return $area === null ? null : "Sama nezahajuj zprávy {$area->about()}.";
    }

    public function liftedBanSentence(string $name): ?string
    {
        $area = $this->find($name);
        if ($area instanceof DescribesBan) {
            return $area->liftedBanSentence();
        }

        return $area === null ? null : Str::ucfirst($area->about()).' psát můžeš.';
    }

    public function autonomyAbout(string $name): ?string
    {
        $area = $this->find($name);

        return $area instanceof DescribesAutonomy ? $area->autonomyAbout() : $area?->about();
    }

    public function notifyAbout(string $name): ?string
    {
        $area = $this->find($name);

        return $area instanceof DescribesNotify ? $area->notifyAbout() : $area?->about();
    }

    public function notifyInitiatedAbout(string $name): ?string
    {
        $area = $this->find($name);
        if ($area instanceof DescribesInitiatedNotify) {
            return $area->notifyInitiatedAbout();
        }

        return $area === null ? null : "o zprávách {$area->about()}, které zákazníkům píšeš";
    }

    public function described(array $names): string
    {
        return implode(', ', array_map(fn (string $name): string => "{$name} = věci ".rtrim((string) $this->autonomyAbout($name), ','), $names));
    }

    /**
     * Čeho se může týkat vlastní text zákazníkovi, výčet pro model: „appointments termínů, …“. U užší oblasti
     * ({@see NarrowsArea}) říká i to, které je částí.
     */
    public function topics(): string
    {
        return implode(', ', array_map(
            fn (DescribesTopic $area): string => "{$area->name()} {$area->topicAbout()}".($area instanceof NarrowsArea ? " (část {$area->within()})" : ''),
            $this->topicAreas(),
        ));
    }

    /**
     * Jména oblastí, kterými jde vlastní text označit: právě ty, které vysvětluje {@see topics()}.
     *
     * @return list<string>
     */
    public function topicNames(): array
    {
        return array_map(fn (DescribesTopic $area): string => $area->name(), $this->topicAreas());
    }

    public function askingAbout(string $name): ?string
    {
        $area = $this->find($name);

        return $area instanceof AsksAboutOwnTexts ? $area->askingAbout() : $this->autonomyAbout($name);
    }

    public function words(string $name): ?AreaWords
    {
        return $this->find($name)?->words();
    }

    public function covering(string $name): array
    {
        $area = $this->find($name);

        return $area instanceof NarrowsArea ? [$name, $area->within()] : [$name];
    }

    public function autonomySigned(string $name): bool
    {
        $area = $this->find($name);

        return $area === null || $area instanceof SignsAutonomy;
    }

    public function ofTemplates(): array
    {
        if ($this->ofTemplates === null) {
            $pairs = [];
            foreach (app(MessageTemplates::class)->all() as $template) {
                ['area' => $area, 'topic' => $topic] = $this->ofTemplate($template);
                if ($area !== null && $topic !== null) {
                    $pairs["{$area} {$topic}"] = ['area' => $area, 'topic' => $topic];
                }
            }
            $this->ofTemplates = array_values($pairs);
        }

        return $this->ofTemplates;
    }

    /**
     * Oblast, ze které zpráva se šablonou `$template` bere povolení, a její téma. Šablona, kterou myšlení neposílá, vlastní
     * oblast nemá: zprávu pak pouští akce, jejíž oblast je téma šablony (balík pro účetní), a zpráva musí být týž úkon,
     * jaký brána schválila.
     *
     * @return array{area: ?string, topic: ?string}
     */
    public function ofTemplate(MessageTemplate $template): array
    {
        [$area, $topic] = array_map(fn (?string $class): ?string => $class === null ? null : $this->ofClass($class)?->name(), [$template->area(), $template->topic()]);

        return ['area' => $area ?? $topic, 'topic' => $topic];
    }

    /** Oblast zprávy, kterou parťák zahajuje vlastními slovy ({@see HoldsOwnTexts}), nebo `null`, když ji registr nemá. */
    public function ownTexts(): ?string
    {
        return array_find($this->all(), fn (TemplateArea $area): bool => $area instanceof HoldsOwnTexts)?->name();
    }

    /**
     * Oblast registru se třídou `$class` (téma šablony je třída, {@see MessageTemplate::topic()}), nebo `null`, když ji
     * registr nezná: taková zpráva má téma neznámé a drží ji každý zákaz (review #1408 L1).
     *
     * @param  class-string<TemplateArea>  $class
     */
    public function ofClass(string $class): ?TemplateArea
    {
        foreach ($this->all() as $area) {
            if ($area::class === $class) {
                return $area;
            }
        }

        return null;
    }

    /** @return list<DescribesTopic> */
    private function topicAreas(): array
    {
        return array_values(array_filter($this->all(), fn (TemplateArea $area): bool => $area instanceof DescribesTopic));
    }

    protected function kind(): string
    {
        return 'Oblast zprávy';
    }

    protected function type(): string
    {
        return TemplateArea::class;
    }
}
