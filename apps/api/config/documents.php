<?php

return [
    'pdf' => [
        // Render PDF dokladu (#272): adaptér z registru App\Domain\Documents\Pdf (`typst` nebo `fake`).
        'renderer' => env('DOCUMENTS_PDF_RENDERER', 'typst'),
        'typst' => [
            // Binárka z obrazu (apps/api/Dockerfile).
            'binary' => env('TYPST_BINARY', 'typst'),
            // Jedna strana dokladu se renderuje pod sekundu; mez jen zastaví zaseknutý render.
            'timeout' => (int) env('TYPST_TIMEOUT', 30),
            // Jen písma z repa (s licencí OFL vedle sebe), ne systémová.
            'fonts' => resource_path('typst/fonts'),
        ],
    ],
];
