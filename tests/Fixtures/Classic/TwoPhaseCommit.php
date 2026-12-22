<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Classic;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class TwoPhaseCommit
{
    /**
     * @var array<int, string>
     */
    private array $votes = [1 => 'none', 2 => 'none'];

    /**
     * @var array<int, string>
     */
    private array $outcome = [1 => 'working', 2 => 'working'];

    private string $decision = 'none';

    public function __construct(private readonly bool $waitsForEveryVote = false) {}

    public function vote(int $participant, bool $yes): void
    {
        if ($this->votes[$participant] !== 'none') {
            throw new NotAllowed;
        }

        $this->votes[$participant] = $yes ? 'yes' : 'no';

        if (! $yes) {
            $this->outcome[$participant] = 'aborted';
        }
    }

    public function decide(): void
    {
        $votes = array_values($this->votes);

        if ($this->decision !== 'none' || ($this->waitsForEveryVote ? in_array('none', $votes, true) : ! in_array('yes', $votes, true))) {
            throw new NotAllowed;
        }

        $this->decision = in_array('no', $votes, true) ? 'abort' : 'commit';
    }

    public function deliver(int $participant): void
    {
        if ($this->decision === 'none' || $this->outcome[$participant] !== 'working') {
            throw new NotAllowed;
        }

        $this->outcome[$participant] = $this->decision === 'commit' ? 'committed' : 'aborted';
    }

    public function disagrees(): bool
    {
        return in_array('committed', $this->outcome, true) && in_array('aborted', $this->outcome, true);
    }
}
