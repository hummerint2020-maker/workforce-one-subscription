<?php

namespace WfoHq\Platform\Errors;

/**
 * The database refused a query. Never swallowed: the transaction rolls back and the caller sees a failure.
 */
class StorageError extends \RuntimeException
{
}
