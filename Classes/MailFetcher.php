<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\Attachment;
use DirectoryTree\ImapEngine\Enums\ImapFlag;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use EHAERER\FetchMail\Exception\ConfigurationException;
use Throwable;

/**
 * Fetches messages from one IMAP folder, stores them as .eml files plus their attachments
 * and optionally moves or deletes them on the server afterward.
 *
 * Usage:
 *   $fetcher = MailFetcher::fromConfigFile(0); // key in login/config.php
 *   $results = $fetcher->fetch(new FetchOptions(outputDir: __DIR__ . '/input', allowedExtensions: 'pdf'));
 *   $fetcher->disconnect();
 */
final class MailFetcher
{
    /** Messages loaded per IMAP FETCH round trip */
    private const CHUNK_SIZE = 10;

    /** Max. UIDs per MOVE/STORE command */
    private const UID_BATCH_SIZE = 500;

    private ?MailboxInterface $mailbox;

    public function __construct(
        private readonly MailboxConfig $config,
        ?MailboxInterface $mailbox = null,
    ) {
        $this->mailbox = $mailbox;
    }

    public static function fromConfigFile(string|int $key, ?string $configFile = null): self
    {
        return new self(ConfigLoader::load($key, $configFile));
    }

    public function connect(): void
    {
        $this->mailbox()->connect();
    }

    public function disconnect(): void
    {
        if ($this->mailbox?->connected()) {
            $this->mailbox->disconnect();
        }
    }

    /**
     * @return list<string> folder paths
     */
    public function listFolders(): array
    {
        $paths = [];
        foreach ($this->mailbox()->folders()->get() as $folder) {
            $paths[] = $folder->path();
        }

        return $paths;
    }

    /**
     * @return list<FetchedMessage>
     */
    public function fetch(FetchOptions $options): array
    {
        FileSystem::ensureDirectory($options->outputDir);
        FileSystem::ensureDirectory($options->attachmentDir());

        $folders = $this->mailbox()->folders();
        $folder = $folders->find($this->config->folder)
            ?? throw new ConfigurationException(sprintf('Folder "%s" does not exist.', $this->config->folder));

        $target = $options->moveTarget();
        if ($target !== null && $folders->find($target) === null) {
            // fail before anything is processed, instead of after saving all files
            throw new ConfigurationException(sprintf('Target folder "%s" does not exist.', $target));
        }

        $query = $this->newQuery($folder, $options)->withHeaders()->withBody();
        if ($options->maxMessageSize > 0) {
            // filtered by the server (SEARCH SMALLER), too large messages are never downloaded
            $query->smaller($options->maxMessageSize + 1);
        }

        $results = [];
        $doneUids = [];
        foreach ($query->lazy(self::CHUNK_SIZE) as $message) {
            if ($options->limit > 0 && count($results) >= $options->limit) {
                break;
            }
            $result = $this->processMessage($message, $options);
            $results[] = $result;
            if ($result->processed && !$result->isFailed()) {
                $doneUids[] = $message->uid();
            }
        }

        $this->finishOnServer($folder, $doneUids, $options);

        if ($options->maxMessageSize > 0) {
            // report skipped messages, otherwise they would stay in the mailbox unnoticed
            array_push($results, ...$this->oversizedMessages($folder, $options));
        }

        return $results;
    }

    private function newQuery(FolderInterface $folder, FetchOptions $options): MessageQueryInterface
    {
        $query = $folder->messages()->leaveUnread();
        if ($options->onlyUnseen) {
            $query->unseen();
        }

        return $options->newestFirst ? $query->newest() : $query->oldest();
    }

    /**
     * Only headers and size are fetched for these messages.
     *
     * @return list<FetchedMessage>
     */
    private function oversizedMessages(FolderInterface $folder, FetchOptions $options): array
    {
        $query = $this->newQuery($folder, $options)->withHeaders()->withSize();
        $query->larger($options->maxMessageSize);

        $results = [];
        foreach ($query->lazy(self::CHUNK_SIZE) as $message) {
            if ($options->limit > 0 && count($results) >= $options->limit) {
                break;
            }
            $size = $message->size();
            $results[] = new FetchedMessage(
                uid: $message->uid(),
                messageId: $message->messageId(),
                subject: (string) $message->subject(),
                date: $message->date()?->toDateTimeImmutable(),
                fromEmail: $message->from()?->email(),
                fromName: $message->from()?->name() ?: null,
                cc: [],
                text: null,
                html: null,
                attachments: [],
                skippedAttachments: [],
                emlPath: null,
                processed: false,
                skipReason: sprintf(
                    'message too large (%s, limit %s)',
                    $size !== null ? FetchOptions::formatSize($size) : '?',
                    FetchOptions::formatSize($options->maxMessageSize)
                ),
                size: $size,
            );
        }

        return $results;
    }

    private function processMessage(MessageInterface $message, FetchOptions $options): FetchedMessage
    {
        $from = null;
        $date = null;
        $subject = '';
        /** @var list<string> $written all files created for this message, removed again on failure */
        $written = [];

        try {
            $from = $message->from();
            $date = $message->date()?->toDateTimeImmutable();
            $subject = (string) $message->subject();

            /** @var list<Attachment> $toSave */
            $toSave = [];
            $skipped = [];
            foreach ($message->attachments() as $attachment) {
                $allowed = $options->isExtensionAllowed($attachment->extension())
                    && ($options->maxAttachmentSize === 0 || $this->attachmentSize($attachment) <= $options->maxAttachmentSize);
                if ($allowed) {
                    $toSave[] = $attachment;
                } else {
                    $skipped[] = $attachment->filename() ?? $attachment->contentType();
                }
            }

            $processed = !$options->attachmentsRequired || $toSave !== [];
            $savedPaths = [];
            $cidMap = [];
            $emlPath = null;

            if ($processed) {
                foreach ($toSave as $attachment) {
                    $path = FileSystem::writeUnique(
                        $options->attachmentDir(),
                        $this->attachmentFileName($attachment),
                        $attachment->contentStream()
                    );
                    $savedPaths[] = $path;
                    $written[] = $path;
                    if ($attachment->contentId() !== null) {
                        $cidMap[trim($attachment->contentId(), '<>')] = basename($path);
                    }
                }

                if ($options->saveEml) {
                    $emlPath = FileSystem::writeUnique(
                        $options->outputDir,
                        $this->emlFileName($message->uid(), $date, $from),
                        (string) $message
                    );
                    $written[] = $emlPath;
                }
            }

            return new FetchedMessage(
                uid: $message->uid(),
                messageId: $message->messageId(),
                subject: $subject,
                date: $date,
                fromEmail: $from?->email(),
                fromName: $from?->name() ?: null,
                cc: $this->addressList($message->cc()),
                text: $message->text(),
                html: $this->replaceInlineImages($message->html(), $cidMap),
                attachments: $savedPaths,
                skippedAttachments: $skipped,
                emlPath: $emlPath,
                processed: $processed,
                skipReason: $processed ? null : 'no matching attachment',
                size: $message->size(),
            );
        } catch (Throwable $e) {
            // the message stays on the server and is fetched again next time:
            // remove partial results, otherwise the next run creates duplicates (doc_1.pdf, …)
            foreach ($written as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }

            return new FetchedMessage(
                uid: $message->uid(),
                messageId: null,
                subject: $subject,
                date: $date,
                fromEmail: $from?->email(),
                fromName: null,
                cc: [],
                text: null,
                html: null,
                attachments: [],
                skippedAttachments: [],
                emlPath: null,
                processed: false,
                error: $e->getMessage(),
            );
        }
    }

    /**
     * Moves/deletes/flags all successfully processed messages in batches with a single expunge.
     *
     * @param list<int> $uids
     */
    private function finishOnServer(FolderInterface $folder, array $uids, FetchOptions $options): void
    {
        $target = $options->moveTarget();
        if ($uids === [] || ($target === null && !$options->delete && !$options->onlyUnseen)) {
            return; // nothing to change on the server
        }

        $folder->select();
        $connection = $this->mailbox()->connection();

        foreach (array_chunk($uids, self::UID_BATCH_SIZE) as $batch) {
            if ($target !== null) {
                if (in_array('MOVE', $this->mailbox()->capabilities(), true)) {
                    $connection->move($target, $batch);
                } else {
                    $connection->copy($target, $batch);
                    $connection->store([ImapFlag::Deleted->value], $batch, mode: '+');
                }
            } elseif ($options->delete) {
                $connection->store([ImapFlag::Deleted->value], $batch, mode: '+');
            } elseif ($options->onlyUnseen) {
                // otherwise the same messages would be fetched again on the next run
                $connection->store([ImapFlag::Seen->value], $batch, mode: '+');
            }
        }

        if ($options->delete || ($target !== null && !in_array('MOVE', $this->mailbox()->capabilities(), true))) {
            $folder->expunge();
        }
    }

    private function attachmentSize(Attachment $attachment): int
    {
        return $attachment->contentStream()->getSize() ?? strlen($attachment->contents());
    }

    private function attachmentFileName(Attachment $attachment): string
    {
        $name = $attachment->filename();
        if ($name === null || $name === '') {
            $extension = $attachment->extension();
            $name = 'attachment' . ($extension ? '.' . $extension : '');
        }

        return FileSystem::sanitizeFileName($name);
    }

    private function emlFileName(int $uid, ?\DateTimeImmutable $date, ?Address $from): string
    {
        $parts = [($date ?? new \DateTimeImmutable())->format('Ymd-His'), (string) $uid];
        if ($from !== null && $from->email() !== '') {
            $parts[] = $from->email();
        }

        return FileSystem::sanitizeFileName(implode('_', $parts) . '.eml', 'message.eml');
    }

    /**
     * Points "cid:" references of inline images to the saved files (relative to the .eml directory).
     *
     * @param array<string, string> $cidMap content-id => saved file name
     */
    private function replaceInlineImages(?string $html, array $cidMap): ?string
    {
        if ($html === null || $cidMap === []) {
            return $html;
        }

        return preg_replace_callback(
            '/(["\'])cid:([^"\']+)\1/i',
            static fn(array $m): string => isset($cidMap[$m[2]])
                ? $m[1] . 'attachments/' . rawurlencode($cidMap[$m[2]]) . $m[1]
                : $m[0],
            $html
        ) ?? $html;
    }

    /**
     * @param array<Address> $addresses
     * @return list<array{email: string, name: string}>
     */
    private function addressList(array $addresses): array
    {
        $list = [];
        foreach ($addresses as $address) {
            $list[] = ['email' => $address->email(), 'name' => $address->name()];
        }

        return $list;
    }

    private function mailbox(): MailboxInterface
    {
        return $this->mailbox ??= new Mailbox($this->config->toImapEngineConfig());
    }
}
