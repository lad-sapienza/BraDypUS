<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace File;

/**
 * Writes the bytes of a file to the response without ever holding the whole file in memory.
 *
 * index.php buffers the output (so that a failing request can still answer with a clean JSON
 * error), and `readfile()` inside that buffer collects the entire file there before anything is
 * sent: memory grew with the size of the file, and a file larger than `memory_limit` could not be
 * downloaded at all. Here the file is read in chunks and each one is pushed out of the buffer.
 *
 * Send the headers first: after the first chunk they are gone, and so is the chance to answer
 * with an error instead.
 */
final class Send
{
    private const CHUNK = 262144;

    /** @throws \RuntimeException when the file cannot be opened (nothing has been written yet) */
    public static function file(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open file for reading: {$path}");
        }

        try {
            while (($chunk = fread($handle, self::CHUNK)) !== false && $chunk !== '') {
                echo $chunk;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        } finally {
            fclose($handle);
        }
    }
}
