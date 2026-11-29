<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use DateTimeImmutable;

/**
 * Result of processing one message. Holds no raw message data to keep memory usage low.
 */
final class FetchedMessage
{
    /**
     * @param list<array{email: string, name: string}> $cc
     * @param list<string> $attachments Paths of the saved attachments
     * @param list<string> $skippedAttachments Names of attachments not saved (extension not allowed or too large)
     * @param string|null $skipReason Why the message was not processed, null if it was processed or failed
     * @param int|null $size Size of the message in bytes, if known
     */
    public function __construct(
        public readonly int $uid,
        public readonly ?string $messageId,
        public readonly string $subject,
        public readonly ?DateTimeImmutable $date,
        public readonly ?string $fromEmail,
        public readonly ?string $fromName,
        public readonly array $cc,
        public readonly ?string $text,
        public readonly ?string $html,
        public readonly array $attachments,
        public readonly array $skippedAttachments,
        public readonly ?string $emlPath,
        public readonly bool $processed,
        public readonly ?string $error = null,
        public readonly ?string $skipReason = null,
        public readonly ?int $size = null,
    ) {}

    public function isFailed(): bool
    {
        return $this->error !== null;
    }
}
