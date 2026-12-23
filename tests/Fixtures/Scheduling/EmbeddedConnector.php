<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scheduling;

use Illuminate\Database\Connectors\ConnectorInterface;
use PDO;

final class EmbeddedConnector implements ConnectorInterface
{
    public static int $opened = 0;

    public function connect(array $config): PDO
    {
        self::$opened++;

        return new EmbeddedPdo;
    }
}
