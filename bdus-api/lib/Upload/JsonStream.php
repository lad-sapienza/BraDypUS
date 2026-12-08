<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Upload;

use JsonMachine\Exception\JsonMachineException;
use JsonMachine\Exception\PathNotFoundException;
use JsonMachine\Items;
use JsonMachine\JsonDecoder\ExtJsonDecoder;

/**
 * Reads the large JSON files of the imports one item at a time, so that memory does not grow with
 * the size of the file. A malformed file is only discovered where it is malformed: callers that write
 * must do it in a transaction.
 */
final class JsonStream
{
    /**
     * The rows of a data file: a top-level array, or the `data` array of an object.
     *
     * @return \Generator<int, array>
     * @throws UploadException `import_error_parse`
     */
    public static function rows(string $path): \Generator
    {
        $first = self::firstCharacter($path);
        if ($first !== '[' && $first !== '{') {
            throw new UploadException('import_error_parse');
        }
        foreach (self::items($path, $first === '[' ? '' : '/data') as $row) {
            if (!is_array($row)) {
                throw new UploadException('import_error_parse');
            }
            yield $row;
        }
    }

    /**
     * The features of a GeoJSON file; none when it has no `features`.
     *
     * @return \Generator<int, array>
     * @throws UploadException `import_error_parse`
     */
    public static function features(string $path): \Generator
    {
        if (self::firstCharacter($path) !== '{') {
            throw new UploadException('import_error_parse');
        }
        foreach (self::items($path, '/features') as $feature) {
            if (!is_array($feature)) {
                throw new UploadException('import_error_parse');
            }
            yield $feature;
        }
    }

    /** The `type` of a GeoJSON file, or null. */
    public static function type(string $path): ?string
    {
        if (self::firstCharacter($path) !== '{') {
            return null;
        }
        try {
            foreach (self::items($path, '/type') as $value) {
                return is_string($value) ? $value : null;
            }
        } catch (UploadException) {
            return null;
        }
        return null;
    }

    private static function items(string $path, string $pointer): \Generator
    {
        try {
            $items = Items::fromFile($path, ['pointer' => $pointer, 'decoder' => new ExtJsonDecoder(true)]);
            // Not `yield from`: the keys of the source would repeat.
            foreach ($items as $item) {
                yield $item;
            }
        } catch (PathNotFoundException) {
            return;
        } catch (JsonMachineException) {
            throw new UploadException('import_error_parse');
        }
    }

    private static function firstCharacter(string $path): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new UploadException('import_error_parse');
        }
        do {
            $char = fgetc($handle);
        } while ($char !== false && ctype_space($char));
        fclose($handle);

        return (string) $char;
    }
}
