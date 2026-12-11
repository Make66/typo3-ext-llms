<?php

declare(strict_types=1);

namespace Taketool\Llms\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Llms\Generator\LlmsFullTxtBuilder;
use Taketool\Llms\Storage\FullTextStorage;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Site\SiteFinder;

#[AsCommand(
    name: 'llms:generate',
    description: 'Generate llms-full.txt (text of all pages listed in llms.txt) for every site and language with llms.full.enable',
)]
final class GenerateCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly LlmsFullTxtBuilder $builder,
        private readonly FullTextStorage $storage,
        private readonly CacheManager $cacheManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('site', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these site identifiers')
            ->addOption('language', 'l', InputOption::VALUE_REQUIRED, 'Only this language id')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Fetch every page again instead of using the per-page cache');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $onlySites = (array)$input->getOption('site');
        $onlyLanguage = $input->getOption('language');
        $force = (bool)$input->getOption('force');
        $result = Command::SUCCESS;

        foreach ($this->siteFinder->getAllSites() as $site) {
            if ($onlySites !== [] && !in_array($site->getIdentifier(), $onlySites, true)) {
                continue;
            }
            $settings = $site->getSettings();
            $enabled = (bool)$settings->get('llms.enable', false) && (bool)$settings->get('llms.full.enable', false);
            foreach ($site->getLanguages() as $language) {
                if ($onlyLanguage !== null && $language->getLanguageId() !== (int)$onlyLanguage) {
                    continue;
                }
                $label = $site->getIdentifier() . ' [' . $language->getLanguageId() . ']';
                if (!$enabled) {
                    if ($this->storage->exists($site, $language)) {
                        $this->storage->remove($site, $language);
                        $this->cacheManager->getCache('pages')->flushByTag('llms_txt_' . md5($site->getIdentifier()));
                        $io->writeln($label . ': disabled, old file removed');
                    }
                    continue;
                }
                try {
                    $stats = $this->builder->build($site, $language, $force);
                } catch (\Throwable $e) {
                    $io->error($label . ': ' . $e->getMessage());
                    $result = Command::FAILURE;
                    continue;
                }
                $io->writeln(sprintf(
                    '%s: %d pages (%d fetched, %d from cache, %d without content, %d failed), %s%s',
                    $label,
                    $stats['pages'],
                    $stats['fetched'],
                    $stats['cached'],
                    $stats['empty'],
                    $stats['failed'],
                    $this->formatBytes($stats['bytes']),
                    $stats['truncated'] ? ', TRUNCATED at the size limit' : ''
                ));
                if ($stats['failed'] > 0) {
                    $io->warning($label . ': ' . $stats['failed'] . ' pages could not be fetched, see the TYPO3 log');
                }
            }
        }
        return $result;
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024, 1) . ' KB';
    }
}
