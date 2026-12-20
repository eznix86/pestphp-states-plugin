<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Document;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Document
{
    private string $status = 'draft';

    private int $revisions = 0;

    public function __construct(private readonly bool $rejectsPublished = false) {}

    public function edit(): void
    {
        $this->from('draft');
        $this->revisions++;
    }

    public function submit(): void
    {
        $this->from('draft');
        $this->status = 'review';
    }

    public function approve(): void
    {
        $this->from('review');
        $this->status = 'approved';
    }

    public function publish(): void
    {
        $this->from('approved');
        $this->status = 'published';
    }

    public function reject(): void
    {
        $this->rejectsPublished ? $this->from('review', 'approved', 'published') : $this->from('review', 'approved');
        $this->status = 'draft';
    }

    public function status(): string
    {
        return $this->status;
    }

    private function from(string ...$statuses): void
    {
        if (! in_array($this->status, $statuses, true)) {
            throw new NotAllowed;
        }
    }
}
