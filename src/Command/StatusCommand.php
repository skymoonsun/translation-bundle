<?php

declare(strict_types=1);

namespace Skymoonsun\TranslationBundle\Command;

use Skymoonsun\TranslationBundle\Catalog\Catalog;
use Skymoonsun\TranslationBundle\Source\SourceInterface;
use Skymoonsun\TranslationBundle\Source\SourceResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows, from inside a running deployment, where its translations come from.
 *
 * A Redis key that does not exist is not an error for the application (it
 * falls through to the next source), so a wrong key name or a wrong cluster
 * stays silent everywhere else. This command is where it becomes visible.
 */
#[AsCommand(
    name: 'remote-translation:status',
    description: 'Shows the state of every translation source and what is currently in use',
)]
final class StatusCommand extends Command
{
    /**
     * @param iterable<SourceInterface> $sources
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly iterable $sources,
        private readonly string $project,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('refresh', null, InputOption::VALUE_NONE, 'Drop the cached copy and load from the sources again');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Remote translations for '.$this->project);

        // Each source is asked directly, so this is its state right now and
        // not what the catalog remembers from an earlier load.
        $rows = [];
        foreach ($this->sources as $source) {
            $rows[] = $this->probe($source);
        }
        $io->section('Sources, in the order they are tried');
        $io->table(['Source', 'State', 'Detail'], $rows);

        if ($input->getOption('refresh')) {
            $this->catalog->refresh();
            $io->note('The cached copy was dropped and loaded again.');
        }

        $messages = $this->catalog->messages();
        $payload = $this->catalog->current();
        if ([] === $messages || null === $payload) {
            $io->error('No messages could be loaded from any source. Keys are returned untranslated.');

            return Command::FAILURE;
        }

        $loadedAt = $this->catalog->loadedAt();

        $io->section('In use');
        $io->definitionList(
            ['Project' => $this->project],
            ['Source' => $payload->source],
            ['Version' => null === $payload->version ? 'none' : (string) $payload->version],
            ['Loaded at' => null === $loadedAt ? 'unknown' : date(\DATE_ATOM, $loadedAt)],
        );

        $counts = [];
        foreach ($messages as $locale => $entries) {
            $counts[] = [$locale, \count($entries)];
        }
        $io->table(['Locale', 'Keys'], $counts);

        return Command::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function probe(SourceInterface $source): array
    {
        try {
            $name = $source->name();
            $result = $source->load();
        } catch (\Throwable $e) {
            return [$name ?? $source::class, SourceResult::ERROR, $e->getMessage()];
        }

        if (null === $result->payload) {
            return [$name, $result->state, $result->detail];
        }

        $keys = array_sum(array_map('count', $result->payload->messages));
        $locales = implode(', ', array_keys($result->payload->messages));
        $version = null === $result->payload->version ? 'no version' : 'version '.$result->payload->version;

        return [$name, $result->state, sprintf('%s, %d keys (%s)', $version, $keys, $locales)];
    }
}
