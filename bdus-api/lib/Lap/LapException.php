<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Lap;

/** The message is a translation code the API returns as it is. */
final class LapException extends \RuntimeException
{
    public function __construct(string $code, public readonly string $detail = '')
    {
        parent::__construct($code);
    }
}
