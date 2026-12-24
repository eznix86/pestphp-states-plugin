<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final readonly class Before
{
    public function __construct(public ?object $subject, public ?State $state) {}
}
