<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * SVG files to one PDF, a page for each, with rsvg-convert (librsvg). The program is optional: where it is
 * not installed `available()` says so and the PDF is simply not offered.
 *
 * It is run without a shell, with the paths as separate arguments, and reads only the files it is given:
 * the sheets are ours, with the photos inside them, and nothing in them points elsewhere.
 */
class Pdf
{
    /** Where the program is looked for, in this order. */
    private const PATHS = ['/usr/bin/rsvg-convert', '/usr/local/bin/rsvg-convert', '/opt/homebrew/bin/rsvg-convert'];

    /** @param string|null $binary the program to run; by default the first of the usual places */
    public function __construct(private readonly ?string $binary = null, private readonly int $timeout = 600)
    {
    }

    public function available(): bool
    {
        return $this->program() !== null;
    }

    /**
     * @param list<string> $svgs in the order of the pages
     * @throws LapException lap_pdf_unavailable, lap_pdf_failed
     */
    public function convert(array $svgs, string $pdf): void
    {
        $program = $this->program();
        if ($program === null) {
            throw new LapException('lap_pdf_unavailable');
        }
        if (!$svgs) {
            throw new LapException('lap_nothing_to_export');
        }

        $errors = tempnam(sys_get_temp_dir(), 'lapdferr');
        if ($errors === false) {
            throw new LapException('lap_write_failed');
        }
        try {
            $process = proc_open(
                [$program, '--format=pdf', '--output=' . $pdf, ...$svgs],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $errors, 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                throw new LapException('lap_pdf_failed');
            }

            $start = time();
            while (($status = proc_get_status($process))['running']) {
                if (time() - $start > $this->timeout) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new LapException('lap_pdf_failed', 'timeout');
                }
                usleep(100000);
            }
            // proc_close() answers -1 once proc_get_status() has seen the end: the status holds the code.
            $code = $status['exitcode'];
            proc_close($process);

            if ($code !== 0 || !is_file($pdf) || filesize($pdf) === 0) {
                throw new LapException('lap_pdf_failed', trim((string) substr((string) file_get_contents($errors), 0, 500)));
            }
        } finally {
            @unlink($errors);
        }
    }

    private function program(): ?string
    {
        foreach ($this->binary !== null ? [$this->binary] : self::PATHS as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
