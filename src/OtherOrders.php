<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Closure;
use Eznix86\PestStates\Result\Attempt;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\Outcome;

final readonly class OtherOrders
{
    /**
     * @param  Closure(array<int, int>): ScriptedRun  $scripted
     * @param  Closure(ScriptedRun): Outcome  $play
     */
    public function __construct(private int $depth, private Closure $scripted, private Closure $play, private SizeGuard $guard = new SizeGuard) {}

    public function search(ScriptedRun $recorded): ?Attempt
    {
        $pending = self::alternatives($recorded);
        $tried = 0;

        while (($forced = array_pop($pending)) !== null) {
            $this->guard->check(++$tried, $this->depth);
            $run = ($this->scripted)($forced);
            $outcome = ($this->play)($run);

            if ($outcome->failure instanceof Failure) {
                return new Attempt($outcome->failure, $outcome->steps, sprintf('The recorded order stopped fitting at query %d. This other order breaks the rule.', $recorded->divergedAt()));
            }

            array_push($pending, ...self::alternatives($run));
        }

        return null;
    }

    /**
     * @return list<array<int, int>>
     */
    private static function alternatives(ScriptedRun $run): array
    {
        $forced = $run->forced();
        $from = array_key_last($forced);
        $alternatives = [];

        foreach ($run->branches() as $branch) {
            if ($from !== null && $branch['position'] <= $from) {
                continue;
            }

            for ($index = 1; $index < $branch['count']; $index++) {
                $alternatives[] = $forced + [$branch['position'] => $index];
            }
        }

        return $alternatives;
    }
}
