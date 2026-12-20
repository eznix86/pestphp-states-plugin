<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

use Eznix86\PestStates\Run;
use Eznix86\PestStates\ScriptedRun;

final class RunReplay
{
    private const array SHAPES = [['call', 3], ['charge', 3], ['send', 2]];

    private const array OUTCOMES = ['ok', 'declined', 'timeout'];

    /**
     * @var list<int>
     */
    private array $script = [];

    public function pick(int $index): void
    {
        $this->script[] = $index % self::SHAPES[count($this->script) % count(self::SHAPES)][1];
    }

    public function replayedRunDiffers(): bool
    {
        $recorded = new Run($this->script);
        $trace = $this->drive($recorded);
        $replayed = new Run($recorded->taken());

        return $this->drive($replayed) !== $trace || $replayed->taken() !== $recorded->taken();
    }

    public function scriptedReplayDiffers(): bool
    {
        $recorded = new Run($this->script);
        $trace = $this->drive($recorded);
        $calls = [];
        $outcomes = [];

        foreach ($trace as $entry) {
            [$label, $choice] = explode(':', $entry);
            $label === 'call' ? $calls[] = (int) $choice : $outcomes['Gateway::'.$label][] = $choice;
        }

        return $this->drive(new ScriptedRun($calls, $outcomes)) !== $trace;
    }

    /**
     * @return list<string>
     */
    private function drive(Run $run): array
    {
        $trace = [];

        for ($position = 0; $position < count($this->script) + 2; $position++) {
            [$label, $count] = self::SHAPES[$position % count(self::SHAPES)];
            $trace[] = $label === 'call'
                ? 'call:'.$run->chooseCall(array_fill(0, $count, []))
                : $label.':'.$run->fake('Gateway', $label, array_slice(self::OUTCOMES, 0, $count), []);
        }

        return $trace;
    }
}
