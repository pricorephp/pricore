<?php

namespace App\Domains\Repository\Services\GitProviders;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * One git process per ref job, reading only the blobs the job actually needs.
 * Each response consists of a header, an exact byte count and a final newline.
 */
class GitBatchReader
{
    // Let git show handle unusually large files without buffering an extra copy here.
    private const int MAX_BATCH_BYTES = 1024 * 1024;

    private InputStream $input;

    private Process $process;

    public function __construct(string $clonePath)
    {
        $this->input = new InputStream;
        $this->process = new Process(['git', 'cat-file', '--batch'], $clonePath, [
            'GIT_TERMINAL_PROMPT' => '0',
        ], $this->input);
        $this->process->start();
    }

    /** Returns null for a missing object and false if the reader needs replacing. */
    public function read(string $object): string|false|null
    {
        // The batch protocol accepts one object per line.
        if (strpbrk($object, "\r\n\0") !== false) {
            return false;
        }

        $this->input->write($object."\n");
        $buffer = '';
        $size = null;
        $start = null;
        $missing = false;
        $ready = $this->process->waitUntil(static function (string $type, string $data) use (&$buffer, &$size, &$start, &$missing, $object): bool {
            if ($type !== Process::OUT) {
                return true;
            }

            $buffer .= $data;

            if ($start === null) {
                $end = strpos($buffer, "\n");
                if ($end === false) {
                    return false;
                }

                $header = substr($buffer, 0, $end);
                if (! preg_match('/^[a-f0-9]+ blob ([0-9]+)$/D', $header, $matches)) {
                    $missing = $buffer === $object." missing\n";

                    return true;
                }

                $start = $end + 1;
                $size = (int) $matches[1];
            }

            return $size > self::MAX_BATCH_BYTES || strlen($buffer) >= $start + $size + 1;
        });

        $this->process->clearOutput();

        if ($missing) {
            return null;
        }

        if (! $ready || $start === null || $size === null || $size > self::MAX_BATCH_BYTES
            || strlen($buffer) !== $start + $size + 1 || ! str_ends_with($buffer, "\n")) {
            return false;
        }

        return substr($buffer, $start, $size);
    }

    public function __destruct()
    {
        $this->process->stop(0);
    }
}
