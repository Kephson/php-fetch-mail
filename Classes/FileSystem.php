<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Safe file names and collision-free writing.
 */
final class FileSystem
{
    private const MAX_NAME_BYTES = 200;

    /**
     * Turns an untrusted (e.g. attachment) file name into a safe base name:
     * no directories, no control or reserved characters, no leading dots, limited length.
     */
    public static function sanitizeFileName(?string $name, string $fallback = 'attachment'): string
    {
        $name = (string) $name;
        // drop any path component, both separators (mail may come from Windows clients)
        // (no basename(): it is locale dependent and may strip leading multibyte characters)
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        if ($slash !== false) {
            $name = substr($name, $slash + 1);
        }
        // remove control chars and characters reserved on Windows/Unix
        $name = (string) preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '_', $name);
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }
        $name = trim($name, " .\t");

        // reserved device names on Windows
        if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\..*)?$/i', $name)) {
            $name = '_' . $name;
        }
        if ($name === '') {
            $name = $fallback;
        }

        if (strlen($name) > self::MAX_NAME_BYTES) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $suffix = $extension !== '' && strlen($extension) <= 10 ? '.' . $extension : '';
            $name = mb_strcut($name, 0, self::MAX_NAME_BYTES - strlen($suffix), 'UTF-8') . $suffix;
        }

        return $name;
    }

    /**
     * Returns a path inside $directory that does not exist yet: "name.ext", "name_1.ext", "name_2.ext", …
     */
    public static function uniquePath(string $directory, string $fileName): string
    {
        $directory = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR;
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $base = $extension === '' ? $fileName : substr($fileName, 0, -strlen($extension) - 1);
        $suffix = $extension === '' ? '' : '.' . $extension;

        $candidate = $directory . $fileName;
        for ($i = 1; file_exists($candidate); $i++) {
            $candidate = $directory . $base . '_' . $i . $suffix;
        }

        return $candidate;
    }

    /**
     * Writes a stream or string to a new file. Uses mode "x" so an existing file is never overwritten,
     * even if another process created it in the meantime.
     *
     * @return string the written path
     */
    public static function writeUnique(string $directory, string $fileName, string|StreamInterface $contents): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $path = self::uniquePath($directory, $fileName);
            $handle = @fopen($path, 'xb');
            if ($handle === false) {
                if (file_exists($path)) {
                    continue; // race: someone else took the name
                }
                throw new RuntimeException(sprintf('Cannot create file "%s".', $path));
            }
            try {
                $ok = $contents instanceof StreamInterface
                    ? self::copyStream($contents, $handle)
                    : fwrite($handle, $contents) !== false;
            } finally {
                fclose($handle);
            }
            if (!$ok) {
                @unlink($path);
                throw new RuntimeException(sprintf('Cannot write file "%s".', $path));
            }

            return $path;
        }

        throw new RuntimeException(sprintf('Cannot find a free file name for "%s".', $fileName));
    }

    /**
     * @param resource $handle
     */
    private static function copyStream(StreamInterface $stream, $handle): bool
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        while (!$stream->eof()) {
            $chunk = $stream->read(1 << 16);
            if ($chunk !== '' && fwrite($handle, $chunk) === false) {
                return false;
            }
        }

        return true;
    }

    public static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" could not be created.', $directory));
        }
        if (!is_writable($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" is not writable.', $directory));
        }
    }
}
