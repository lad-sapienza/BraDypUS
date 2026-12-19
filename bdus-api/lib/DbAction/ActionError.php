<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DbAction;

/** A refused database action: `$errorCode` goes to the client, `$detail` says what was wrong. */
class ActionError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly ?string $detail = null)
    {
        parent::__construct($errorCode . ($detail !== null ? ": {$detail}" : ''));
    }
}
