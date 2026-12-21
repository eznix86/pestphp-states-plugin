<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Support\Entry;
use Eznix86\PestStates\Support\SharedStats;
use NunoMaduro\Collision\Adapters\Phpunit\Printers\DefaultPrinter;
use Pest\Contracts\Plugins\AddsOutput;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Plugins\Concerns\HandleArguments;
use Pest\Plugins\Parallel;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
final readonly class Plugin implements AddsOutput, HandlesArguments
{
    use HandleArguments;

    public function __construct(private OutputInterface $output) {}

    /**
     * {@inheritDoc}
     */
    public function handleArguments(array $arguments): array
    {
        $steps = $this->popArgumentValue('--steps', $arguments);

        if ($steps !== null) {
            Settings::$stepsOverride = max(1, (int) $steps);
        }

        $seed = $this->popArgumentValue('--seed', $arguments);
        $walks = $this->popArgumentValue('--walks', $arguments);

        if ($seed !== null) {
            Settings::$seed = (int) $seed;
        }

        if ($walks !== null) {
            Settings::$walks = max(1, (int) $walks);
        }

        if ($this->hasArgument('--random', $arguments)) {
            Settings::$random = true;
            $arguments = $this->popArgument('--random', $arguments);
        }

        if ($this->hasArgument('--no-replays', $arguments)) {
            Settings::$writeReplays = false;
            $arguments = $this->popArgument('--no-replays', $arguments);
        }

        return $arguments;
    }

    public function addOutput(int $exitCode): int
    {
        $parallel = Parallel::isEnabled() && ! Parallel::isWorker();
        $entries = $parallel ? SharedStats::collect() : Stats::all();

        if ($entries !== [] && ($parallel || DefaultPrinter::compact())) {
            $this->output->writeln('');
            $this->output->writeln('  <fg=gray>States explored:</>');

            foreach ($entries as $entry) {
                $this->output->writeln(sprintf('  <fg=gray>%s  %s</>', OutputFormatter::escape($entry->name), Stats::line($entry->states, $entry->steps, $entry->seconds, $entry->complete, $entry->seed)));
            }
        }

        $noted = array_filter($entries, fn (Entry $entry): bool => $entry->notes !== []);

        if ($noted === []) {
            return $exitCode;
        }

        $this->output->writeln('');
        $this->output->writeln('  <fg=yellow>Coverage notes:</>');

        foreach ($noted as $entry) {
            $this->output->writeln('  <fg=gray>'.OutputFormatter::escape($entry->name).'</>');

            foreach ($entry->notes as $note) {
                $this->output->writeln('    <fg=yellow>⚠</> '.OutputFormatter::escape($note));
            }
        }

        return $exitCode;
    }
}
