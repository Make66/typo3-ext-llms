<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'llms.txt',
    'description' => 'Serves /llms.txt per site and language: a cached Markdown index of the main menu for AI agents, configured by site settings',
    'category' => 'fe',
    'author' => 'Martin Keller',
    'author_email' => 'martin.keller@taketool.de',
    'state' => 'stable',
    'version' => '1.0.0',
    'constraints' => [
        'depends' => [
            'typo3' => '14.3.0-14.3.99',
            'frontend' => '14.3.0-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
