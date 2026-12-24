<?php

namespace App\Domain\Conversation\Blocks;

/** Karta dokumentu do rozhovoru (#2286): port pro toho, kdo dokument píše, ať nezná modul bloku. */
interface PaperCard
{
    public function card(string $paperId, string $title): Block;
}
