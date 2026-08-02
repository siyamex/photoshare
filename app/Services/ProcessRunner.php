<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Support\Logger;
use RuntimeException;

/**
 * Runs external binaries with no shell involved.
 *
 * proc_open() is given an argv *array*, so arguments are passed to the process
 * directly rather than being parsed by cmd.exe. That removes shell
 * metacharacter injection entirely — a filename containing `& del /f /q C:\`
 * is just a filename.
 */
final class ProcessRunner
{
    /**
     * @param  list<string> $command  argv, index 0 is the executable
     * @return array{code:int,stdout:string,stderr:string}
     */
    public static function run(array $command, ?int $timeout = null): array
    {
        if ($command === []) {
            throw new RuntimeException('Empty command.');
        }

        $timeout = $timeout ?? (int) Config::get('media.process_timeout', 300);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException('Failed to start process: ' . $command[0]);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout   = '';
        $stderr   = '';
        $deadline = microtime(true) + $timeout;
        $open     = [1 => $pipes[1], 2 => $pipes[2]];

        while ($open !== []) {
            $read   = array_values($open);
            $write  = null;
            $except = null;

            // Short select tick so the deadline is still honoured when a child
            // produces no output at all.
            $ready = @stream_select($read, $write, $except, 0, 200_000);

            if ($ready === false) {
                break;
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);

                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        $index = array_search($stream, $open, true);

                        if ($index !== false) {
                            fclose($stream);
                            unset($open[$index]);
                        }
                    }

                    continue;
                }

                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }

            if (microtime(true) > $deadline) {
                foreach ($open as $stream) {
                    fclose($stream);
                }

                proc_terminate($process, 9);
                proc_close($process);

                throw new RuntimeException(sprintf(
                    '%s timed out after %ds.',
                    basename($command[0]),
                    $timeout,
                ));
            }
        }

        $code = proc_close($process);

        if ($code !== 0) {
            Logger::debug('External process failed', [
                'binary' => basename($command[0]),
                'code'   => $code,
                'stderr' => substr($stderr, 0, 2000),
            ]);
        }

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** Run and throw on a non-zero exit, surfacing stderr in the message. */
    public static function mustRun(array $command, ?int $timeout = null): string
    {
        $result = self::run($command, $timeout);

        if ($result['code'] !== 0) {
            $detail = trim($result['stderr']) !== '' ? trim($result['stderr']) : trim($result['stdout']);

            throw new RuntimeException(sprintf(
                '%s exited with code %d: %s',
                basename($command[0]),
                $result['code'],
                substr($detail, 0, 500),
            ));
        }

        return $result['stdout'];
    }

    /**
     * Resolve a configured binary, refusing the one trap that would be
     * catastrophic on Windows: system32\convert.exe is the NTFS filesystem
     * converter, not ImageMagick.
     */
    public static function binary(string $name): string
    {
        $path = (string) Config::get('media.bin.' . $name, $name);

        if ($name === 'magick') {
            $normalised = strtolower(str_replace('\\', '/', $path));

            if (str_contains($normalised, '/system32/') || basename($normalised) === 'convert.exe') {
                throw new RuntimeException(
                    'MAGICK_BIN resolves to Windows convert.exe (the filesystem converter), not ImageMagick. '
                    . 'Point MAGICK_BIN at magick.exe.'
                );
            }
        }

        return $path;
    }
}
