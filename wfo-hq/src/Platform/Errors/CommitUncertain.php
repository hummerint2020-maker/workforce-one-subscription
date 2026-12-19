<?php

namespace WfoHq\Platform\Errors;

/**
 * COMMIT itself failed, so the database may or may not have saved the change. Never retry a money operation
 * on this error before reading back whether it was saved (by its idempotency key).
 */
class CommitUncertain extends StorageError
{
}
