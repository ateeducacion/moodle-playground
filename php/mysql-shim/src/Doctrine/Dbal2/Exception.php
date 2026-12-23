<?php

declare(strict_types=1);

namespace MysqlShim\Doctrine\Dbal2;

use Doctrine\DBAL\Driver\AbstractDriverException;
use MysqlShim\QueryException;

/**
 * A failed statement, in the shape Doctrine uses to pick its own exception
 * (unique constraint, table not found...) from the MySQL error number.
 */
final class Exception extends AbstractDriverException
{
    public static function from(QueryException $e): self
    {
        return new self($e->getMessage(), $e->sqlState, $e->errno);
    }
}
