<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Dashboard;

/** A block the dashboard refuses to store: carries the error code the client translates. */
final class BlockError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly ?string $detail = null)
    {
        parent::__construct($errorCode);
    }
}
