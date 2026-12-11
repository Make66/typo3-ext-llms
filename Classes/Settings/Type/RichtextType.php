<?php

declare(strict_types=1);

namespace Taketool\Llms\Settings\Type;

use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use TYPO3\CMS\Core\Settings\Type\TextType;

#[AsTaggedItem(index: 'richtext')]
readonly class RichtextType extends TextType {}
