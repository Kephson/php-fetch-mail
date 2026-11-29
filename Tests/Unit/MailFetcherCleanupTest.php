<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Tests\Unit;

use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use EHAERER\FetchMail\FetchOptions;
use EHAERER\FetchMail\MailboxConfig;
use EHAERER\FetchMail\MailFetcher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailFetcherCleanupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fetch-mail-cleanup-' . bin2hex(random_bytes(4)) . '/';
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir . 'attachments/', $this->dir] as $dir) {
            foreach (glob($dir . '*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    /**
     * A message that fails after its files were written must not leave partial results behind,
     * otherwise the next run (the message is still on the server) creates duplicates like doc_1.pdf.
     */
    public function testFilesOfAFailedMessageAreRemoved(): void
    {
        $failing = new class (1, [], self::rawMessage('broken')) extends FakeMessage {
            public function messageId(): ?string
            {
                throw new RuntimeException('simulated failure after writing files');
            }
        };
        $ok = new FakeMessage(2, [], self::rawMessage('fine'));

        $results = $this->fetcher([$failing, $ok])->fetch(new FetchOptions($this->dir, newestFirst: false));

        self::assertCount(2, $results);
        self::assertSame('simulated failure after writing files', $results[0]->error);
        self::assertFalse($results[0]->processed);
        self::assertNull($results[1]->error);

        // only the files of the successful message remain
        self::assertSame(['fine.pdf'], array_map('basename', glob($this->dir . 'attachments/*') ?: []));
        self::assertCount(1, glob($this->dir . '*.eml') ?: []);
        self::assertSame($results[1]->emlPath, (glob($this->dir . '*.eml') ?: [])[0]);
    }

    /**
     * @param list<FakeMessage> $messages
     */
    private function fetcher(array $messages): MailFetcher
    {
        $mailbox = new FakeMailbox(folders: [new FakeFolder('INBOX', messages: $messages)]);

        return new MailFetcher(new MailboxConfig('fake.example.com', 'user', 'secret'), $mailbox);
    }

    private static function rawMessage(string $name): string
    {
        return str_replace("\n", "\r\n", <<<MAIL
            From: sender@example.com
            Subject: $name
            Message-ID: <$name@example.com>
            MIME-Version: 1.0
            Content-Type: multipart/mixed; boundary="b"

            --b
            Content-Type: text/plain

            Hello
            --b
            Content-Type: application/pdf
            Content-Disposition: attachment; filename="$name.pdf"
            Content-Transfer-Encoding: base64

            JVBERi0xLjQ=
            --b--
            MAIL);
    }
}
