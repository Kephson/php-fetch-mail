<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use EHAERER\FetchMail\Exception\ConfigurationException;

/**
 * What to fetch and what to do with the fetched messages.
 */
final class FetchOptions
{
    /** @var list<string> lower-cased extensions without dot; empty = all allowed */
    public readonly array $allowedExtensions;

    public readonly string $outputDir;

    /**
     * @param string $outputDir Directory for .eml files; attachments go to "<outputDir>/attachments/"
     * @param int $limit Max. number of messages to process, 0 = unlimited
     * @param bool $newestFirst Process the newest messages first
     * @param list<string>|string $allowedExtensions e.g. ['pdf', 'png'] or "pdf,png"; empty = all
     * @param bool $saveEml Write each processed message as .eml file
     * @param bool $delete Delete processed messages on the server
     * @param string|null $targetFolder Move processed messages to this folder on the server
     * @param bool $attachmentsRequired Only process messages with at least one (allowed) attachment
     * @param bool $onlyUnseen Only fetch messages without the \Seen flag
     * @param int $maxMessageSize Skip messages larger than this many bytes without downloading them, 0 = no limit
     * @param int $maxAttachmentSize Do not save attachments larger than this many bytes, 0 = no limit
     */
    public function __construct(
        string $outputDir,
        public readonly int $limit = 100,
        public readonly bool $newestFirst = true,
        array|string $allowedExtensions = [],
        public readonly bool $saveEml = true,
        public readonly bool $delete = false,
        public readonly ?string $targetFolder = null,
        public readonly bool $attachmentsRequired = false,
        public readonly bool $onlyUnseen = false,
        public readonly int $maxMessageSize = 0,
        public readonly int $maxAttachmentSize = 0,
    ) {
        if (trim($outputDir) === '') {
            throw new ConfigurationException('The output directory must not be empty.');
        }
        if ($limit < 0) {
            throw new ConfigurationException('The limit must be 0 (unlimited) or greater.');
        }
        if ($maxMessageSize < 0 || $maxAttachmentSize < 0) {
            throw new ConfigurationException('Size limits must be 0 (unlimited) or greater.');
        }
        if ($delete && $targetFolder !== null && $targetFolder !== '') {
            throw new ConfigurationException(
                'Use either "delete" or "targetFolder": moving already removes the message from the source folder.'
            );
        }

        $this->outputDir = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR;
        $this->allowedExtensions = self::normalizeExtensions($allowedExtensions);
    }

    public function attachmentDir(): string
    {
        return $this->outputDir . 'attachments' . DIRECTORY_SEPARATOR;
    }

    public function isExtensionAllowed(?string $extension): bool
    {
        if ($this->allowedExtensions === []) {
            return true;
        }

        return $extension !== null && in_array(strtolower($extension), $this->allowedExtensions, true);
    }

    /**
     * Parses a size like "20M", "512K", "1.5G" or "1048576" (bytes) into bytes.
     */
    public static function parseSize(string|int $size): int
    {
        if (is_int($size)) {
            return $size;
        }
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kmg]?)b?\s*$/i', $size, $m)) {
            throw new ConfigurationException(sprintf('Invalid size "%s", use e.g. 500K, 20M or 1G.', $size));
        }
        $factor = match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        return (int) round((float) $m[1] * $factor);
    }

    public static function formatSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => sprintf('%.1f GB', $bytes / 1024 ** 3),
            $bytes >= 1024 ** 2 => sprintf('%.1f MB', $bytes / 1024 ** 2),
            $bytes >= 1024 => sprintf('%.1f KB', $bytes / 1024),
            default => $bytes . ' B',
        };
    }

    public function moveTarget(): ?string
    {
        return $this->targetFolder === '' ? null : $this->targetFolder;
    }

    /**
     * @param list<string>|string $extensions
     * @return list<string>
     */
    private static function normalizeExtensions(array|string $extensions): array
    {
        if (is_string($extensions)) {
            $extensions = explode(',', $extensions);
        }
        $normalized = [];
        foreach ($extensions as $extension) {
            $extension = strtolower(ltrim(trim((string) $extension), '.'));
            if ($extension !== '') {
                $normalized[] = $extension;
            }
        }

        return array_values(array_unique($normalized));
    }
}
