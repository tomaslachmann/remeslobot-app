<?php

namespace App\Domain\Ai\Internal\Provider;

use App\Domain\Ai\Image;
use App\Domain\Ai\ModelFailed;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/**
 * Obsah obrázků pro překladač: načte ho z úložiště až při odeslání a ověří otisk, aby model
 * nedostal jiný obrázek, než jaký je v záznamu volání.
 */
final readonly class Images
{
    public function __construct(private Filesystem $disk) {}

    public static function fromConfig(): self
    {
        return new self(Storage::disk(Config::string('ai.images.disk')));
    }

    public function dataUrl(Image $image): string
    {
        return "data:{$image->mediaType};base64,{$this->base64($image)}";
    }

    public function base64(Image $image): string
    {
        $bytes = $this->disk->get($image->ref) ?? throw ModelFailed::because("Obrázek `{$image->ref}` v úložišti není.");

        if (! hash_equals($image->sha256, hash('sha256', $bytes))) {
            throw ModelFailed::because("Obrázek `{$image->ref}` neodpovídá otisku.");
        }

        return base64_encode($bytes);
    }
}
