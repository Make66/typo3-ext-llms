<?php

declare(strict_types=1);

return [
    'frontend' => [
        'taketool/llms/llms-txt' => [
            'target' => \Taketool\Llms\Middleware\LlmsTxtMiddleware::class,
            'after' => [
                'typo3/cms-frontend/static-route-resolver',
            ],
            'before' => [
                'typo3/cms-frontend/page-resolver',
            ],
        ],
    ],
];
