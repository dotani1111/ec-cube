<?php

/*
 * このファイルは計測用 (本ブランチ限定)。 本体 merge 対象外。
 */

namespace Eccube\Doctrine\Middleware;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Middleware as DriverMiddlewareInterface;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Eccube\EventListener\PerfMeasureListener;

class PerfQueryMiddleware implements DriverMiddlewareInterface
{
    public function wrap(DriverInterface $driver): DriverInterface
    {
        return new PerfDriver($driver);
    }
}

class PerfDriver extends AbstractDriverMiddleware
{
    public function connect(array $params): ConnectionInterface
    {
        return new PerfConnection(parent::connect($params));
    }
}

class PerfConnection extends AbstractConnectionMiddleware
{
    public function prepare(string $sql): StatementInterface
    {
        return new PerfStatement(parent::prepare($sql), $sql);
    }

    public function query(string $sql): Result
    {
        $t = hrtime(true);
        $result = parent::query($sql);
        PerfQueryLogger::log($sql, hrtime(true) - $t);

        return $result;
    }

    public function exec(string $sql): int
    {
        $t = hrtime(true);
        $result = parent::exec($sql);
        PerfQueryLogger::log($sql, hrtime(true) - $t);

        return $result;
    }
}

class PerfStatement extends AbstractStatementMiddleware
{
    public function __construct(StatementInterface $statement, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    public function execute($params = null): Result
    {
        $t = hrtime(true);
        $result = parent::execute($params);
        PerfQueryLogger::log($this->sql, hrtime(true) - $t);

        return $result;
    }
}

class PerfQueryLogger
{
    public static function log(string $sql, float $elapsedNs): void
    {
        $ms = $elapsedNs / 1_000_000;
        $controller = PerfMeasureListener::currentControllerTag();

        // SQL を 1 行化 + 長すぎる場合は短縮
        $compact = preg_replace('/\s+/', ' ', trim($sql));
        if (strlen($compact) > 160) {
            $compact = substr($compact, 0, 157).'...';
        }

        $logDir = __DIR__.'/../../../../var/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        @file_put_contents(
            $logDir.'/perf.log',
            sprintf("[%s] SQL[%s] %.3f ms: %s\n", date('H:i:s.v'), $controller, $ms, $compact),
            FILE_APPEND
        );
    }
}
