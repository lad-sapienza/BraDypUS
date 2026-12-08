<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Upload;

use Auth\CurrentUser;

/**
 * Temporary files of one user (or API key) in one application, kept in the system temporary folder.
 *
 * A file arrives in chunks (`addChunk`), so that its size is not bound by the limit of one request,
 * or whole (`adopt`). It is then claimed under the id of an import and a kind, and deleted once
 * imported. What is left behind is removed after a day.
 *
 * Ids are the only part of a path that comes from the client: they are checked, and each user has a
 * folder of their own, so nobody can read or finish another's upload.
 */
final class Temp
{
    public const MAX_SIZE = 2_147_483_648;   // 2 GB
    private const MAX_AGE = 86400;

    private function __construct(private readonly string $dir)
    {
    }

    /**
     * One root per system user: a command run as another user (root) must not create folders the web
     * server cannot write.
     */
    public static function root(): string
    {
        return sys_get_temp_dir() . '/bdus_upload' . (function_exists('posix_geteuid') ? '_' . posix_geteuid() : '');
    }

    public static function forCurrentUser(): self
    {
        $who = CurrentUser::isApiKey() ? 'key:' . CurrentUser::get('key_id') : 'user:' . CurrentUser::id();

        return new self(self::root() . '/' . sha1(PROJ_DIR . '|' . $who));
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }

    /**
     * Appends one chunk. The first one (index 0) starts a new upload and returns its id.
     *
     * @param string $chunk path of the file holding the chunk
     * @throws UploadException
     */
    public function addChunk(?string $id, int $index, string $chunk): string
    {
        $this->makeDir();
        if ($index === 0) {
            self::purge();
            $this->makeDir();
            $id = self::newId();
            file_put_contents("{$this->dir}/{$id}.next", '0');
            file_put_contents("{$this->dir}/{$id}.part", '');
        }
        if (!self::isId($id) || !is_file("{$this->dir}/{$id}.next")) {
            throw new UploadException('upload_not_found');
        }
        // Chunks are appended in order: a repeated or skipped one would corrupt the file.
        if ((int) file_get_contents("{$this->dir}/{$id}.next") !== $index) {
            throw new UploadException('upload_out_of_order');
        }
        clearstatcache();
        if (filesize("{$this->dir}/{$id}.part") + filesize($chunk) > self::MAX_SIZE) {
            @unlink("{$this->dir}/{$id}.part");
            @unlink("{$this->dir}/{$id}.next");
            throw new UploadException('upload_too_large');
        }
        $in  = fopen($chunk, 'rb');
        $out = fopen("{$this->dir}/{$id}.part", 'ab');
        $ok  = $in && $out && stream_copy_to_stream($in, $out) === filesize($chunk);
        $in && fclose($in);
        $out && fclose($out);
        if (!$ok) {
            throw new UploadException('upload_failed');
        }
        file_put_contents("{$this->dir}/{$id}.next", (string) ($index + 1));

        return $id;
    }

    /**
     * Turns a finished upload into the file `$kind` of the import `$tempId`.
     *
     * @throws UploadException
     */
    public function claim(mixed $uploadId, string $tempId, string $kind): string
    {
        if (!self::isId($uploadId) || !is_file("{$this->dir}/{$uploadId}.part")) {
            throw new UploadException('upload_not_found');
        }
        $path = "{$this->dir}/{$tempId}.{$kind}";
        if (!rename("{$this->dir}/{$uploadId}.part", $path)) {
            throw new UploadException('upload_failed');
        }
        @unlink("{$this->dir}/{$uploadId}.next");

        return $path;
    }

    /**
     * The same for a file sent whole, as an entry of `$_FILES`.
     *
     * @throws UploadException
     */
    public function adopt(array $file, string $tempId, string $kind): string
    {
        $this->makeDir();
        self::purge();
        $this->makeDir();
        $path = "{$this->dir}/{$tempId}.{$kind}";
        if (!move_uploaded_file($file['tmp_name'], $path)) {
            throw new UploadException('upload_failed');
        }
        return $path;
    }

    /** Where the file of an import is, or null: unknown, expired, or another user's. */
    public function path(mixed $tempId, string $kind): ?string
    {
        $path = self::isId($tempId) ? "{$this->dir}/{$tempId}.{$kind}" : null;

        return $path !== null && is_file($path) ? $path : null;
    }

    private function makeDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new UploadException('upload_failed');
        }
    }

    /** Removes what everybody left behind more than a day ago. */
    private static function purge(): void
    {
        foreach (glob(self::root() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (filemtime($file) < time() - self::MAX_AGE) {
                    @unlink($file);
                }
            }
            @rmdir($dir);   // only succeeds when empty
        }
    }
}
