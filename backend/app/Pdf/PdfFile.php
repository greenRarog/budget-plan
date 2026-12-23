<?php

namespace App\Pdf;

/** Готовый PDF: существует только в памяти на время ответа. */
final readonly class PdfFile
{
    public function __construct(
        /** Имя для скачивания: латиница, без почты и названий владельца. */
        public string $name,
        public string $bytes,
    ) {
    }
}
