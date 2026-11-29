<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Tests\Integration;

use DirectoryTree\ImapEngine\Mailbox;
use EHAERER\FetchMail\FetchedMessage;
use EHAERER\FetchMail\FetchOptions;
use EHAERER\FetchMail\MailboxConfig;
use EHAERER\FetchMail\MailFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real IMAP server, e.g. GreenMail with disabled authentication:
 *   docker run -d -p 3143:3143 -e GREENMAIL_OPTS="-Dgreenmail.setup.test.imap -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.auth.disabled" greenmail/standalone
 *   IMAP_TEST_HOST=localhost IMAP_TEST_PORT=3143 vendor/bin/phpunit --testsuite Integration
 */
final class MailFetcherTest extends TestCase
{
    private MailboxConfig $config;
    private Mailbox $mailbox;
    private string $outputDir;

    protected function setUp(): void
    {
        $host = getenv('IMAP_TEST_HOST');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set IMAP_TEST_HOST (and IMAP_TEST_PORT) to run the integration tests.');
        }

        // a fresh user per test = a fresh, isolated mailbox on GreenMail
        $this->config = new MailboxConfig(
            host: $host,
            username: 'test-' . bin2hex(random_bytes(6)) . '@example.com',
            password: 'secret',
            port: (int) (getenv('IMAP_TEST_PORT') ?: 3143),
            encryption: MailboxConfig::ENCRYPTION_NONE,
        );
        $this->mailbox = new Mailbox($this->config->toImapEngineConfig());
        $this->outputDir = sys_get_temp_dir() . '/fetch-mail-it-' . bin2hex(random_bytes(4)) . '/out/';
    }

    protected function tearDown(): void
    {
        if (isset($this->mailbox) && $this->mailbox->connected()) {
            $this->mailbox->disconnect();
        }
        if (isset($this->outputDir) && is_dir(dirname($this->outputDir))) {
            $this->removeDirectory(dirname($this->outputDir));
        }
    }

    public function testFetchSavesFilteredAttachmentsAndMovesProcessedMessages(): void
    {
        $this->appendFixtures();
        $this->mailbox->folders()->create('Processed');

        $fetcher = new MailFetcher($this->config);
        $results = $fetcher->fetch(new FetchOptions(
            outputDir: $this->outputDir,
            newestFirst: false,
            allowedExtensions: 'PDF, png',
            targetFolder: 'Processed',
            attachmentsRequired: true,
        ));
        $fetcher->disconnect();

        self::assertCount(4, $results);
        [$invoice, $second, $noSender, $cp1252] = $results;

        foreach ($results as $result) {
            self::assertNull($result->error, (string) $result->error);
        }

        // encoded-word subject and ISO-8859-1 body are decoded (old code: "Gr??e")
        self::assertSame('Rechnung Grüße', $invoice->subject);
        self::assertSame('joerg@example.com', $invoice->fromEmail);
        self::assertSame('Jörg Müller', $invoice->fromName);
        self::assertStringContainsString('Viele Grüße', (string) $invoice->text);

        // only pdf/png saved, .php skipped, same names do not overwrite each other
        self::assertTrue($invoice->processed);
        self::assertSame(
            ['logo.png', 'report.pdf', 'Übersicht.pdf'],
            $this->sortedBaseNames($invoice->attachments)
        );
        self::assertSame(['evil.php'], array_map('basename', $invoice->skippedAttachments));
        self::assertSame(['report_1.pdf'], $this->sortedBaseNames($second->attachments));
        $firstReport = array_values(array_filter($invoice->attachments, static fn(string $p): bool => basename($p) === 'report.pdf'));
        self::assertSame('%PDF-first', file_get_contents($firstReport[0] ?? ''));
        self::assertSame('%PDF-second', file_get_contents($second->attachments[0]));

        // inline image reference points to the saved file (old code never replaced it)
        self::assertStringContainsString('src="attachments/logo.png"', (string) $invoice->html);

        // no sender + no attachment: skipped, no TypeError like before
        self::assertFalse($noSender->processed);
        self::assertNull($noSender->fromEmail);
        self::assertNull($noSender->emlPath);

        // lower-case "windows-1252" charset (old code converted it as UTF-8)
        self::assertFalse($cp1252->processed);
        self::assertStringContainsString('Preis: 5 €', (string) $cp1252->text);

        // .eml is the unmodified original message
        self::assertNotNull($invoice->emlPath);
        $eml = (string) file_get_contents($invoice->emlPath);
        self::assertStringContainsString('Message-ID: <invoice-1@example.com>', $eml);
        self::assertStringContainsString('JVBERi1maXJzdA==', $eml);
        self::assertSame(realpath($this->outputDir), realpath(dirname($invoice->emlPath)));

        // nothing outside of the output directory
        self::assertFileDoesNotExist(dirname($this->outputDir, 2) . '/evil.php');

        // server state: processed messages moved, skipped ones stay in the INBOX
        $this->mailbox->disconnect();
        self::assertSame(2, $this->mailbox->inbox()->messages()->count());
        self::assertSame(2, $this->mailbox->folders()->findOrFail('Processed')->messages()->count());
    }

    public function testAttachmentFileNamesCannotEscapeTheOutputDirectory(): void
    {
        $this->appendFixtures();

        $fetcher = new MailFetcher($this->config);
        $results = $fetcher->fetch(new FetchOptions(outputDir: $this->outputDir, limit: 1, newestFirst: false));
        $fetcher->disconnect();

        $paths = $results[0]->attachments;
        self::assertContains('evil.php', array_map('basename', $paths));
        foreach ($paths as $path) {
            self::assertSame(realpath($this->outputDir . 'attachments'), realpath(dirname($path)));
        }
    }

    public function testDeleteLimitAndSortOrder(): void
    {
        $this->appendFixtures();

        $fetcher = new MailFetcher($this->config);
        $results = $fetcher->fetch(new FetchOptions(outputDir: $this->outputDir, limit: 2, newestFirst: true, delete: true));
        $fetcher->disconnect();

        self::assertSame(['Preis', '(no sender)'], array_map(
            static fn(FetchedMessage $m): string => $m->subject,
            $results
        ));
        $this->mailbox->disconnect();
        self::assertSame(2, $this->mailbox->inbox()->messages()->count());
    }

    public function testUnseenMessagesAreOnlyFetchedOnce(): void
    {
        $this->appendFixtures();
        $options = new FetchOptions(outputDir: $this->outputDir, saveEml: false, onlyUnseen: true);

        $fetcher = new MailFetcher($this->config);
        self::assertCount(4, $fetcher->fetch($options));
        self::assertCount(0, $fetcher->fetch($options));
        $fetcher->disconnect();
    }

    public function testTooLargeMessagesAreSkippedWithoutDownloadAndStayInTheMailbox(): void
    {
        $this->appendFixtures();
        $big = base64_encode(random_bytes(300_000));
        $this->mailbox->inbox()->messages()->append(str_replace("\n", "\r\n", <<<MAIL
            From: big@example.com
            Subject: Huge scan
            Message-ID: <big@example.com>
            MIME-Version: 1.0
            Content-Type: multipart/mixed; boundary="b"

            --b
            Content-Type: application/pdf
            Content-Disposition: attachment; filename="scan.pdf"
            Content-Transfer-Encoding: base64

            {$big}
            --b--
            MAIL));
        $this->mailbox->folders()->create('Processed');

        $fetcher = new MailFetcher($this->config);
        $results = $fetcher->fetch(new FetchOptions(
            outputDir: $this->outputDir,
            targetFolder: 'Processed',
            maxMessageSize: 100 * 1024,
        ));
        $fetcher->disconnect();

        self::assertCount(5, $results);
        $huge = array_values(array_filter($results, static fn(FetchedMessage $m): bool => $m->subject === 'Huge scan'));
        self::assertCount(1, $huge);
        self::assertFalse($huge[0]->processed);
        self::assertSame('big@example.com', $huge[0]->fromEmail);
        self::assertGreaterThan(100 * 1024, (int) $huge[0]->size);
        self::assertStringContainsString('message too large', (string) $huge[0]->skipReason);
        self::assertStringContainsString('limit 100.0 KB', (string) $huge[0]->skipReason);
        self::assertFileDoesNotExist($this->outputDir . 'attachments/scan.pdf');

        // the 4 small messages were moved, the large one stays
        $this->mailbox->disconnect();
        self::assertSame(1, $this->mailbox->inbox()->messages()->count());
        self::assertSame(4, $this->mailbox->folders()->findOrFail('Processed')->messages()->count());
    }

    public function testTooLargeAttachmentsAreNotSaved(): void
    {
        $this->appendFixtures();

        $fetcher = new MailFetcher($this->config);
        // logo.png = 7 bytes, the PDFs 10/11 bytes, evil.php 20 bytes
        $results = $fetcher->fetch(new FetchOptions(
            outputDir: $this->outputDir,
            limit: 1,
            newestFirst: false,
            attachmentsRequired: true,
            maxAttachmentSize: 8,
        ));
        $fetcher->disconnect();

        self::assertSame(['logo.png'], array_map('basename', $results[0]->attachments));
        self::assertCount(3, $results[0]->skippedAttachments);
        self::assertTrue($results[0]->processed);
    }

    public function testMissingTargetFolderFailsBeforeAnythingIsWritten(): void
    {
        $this->appendFixtures();

        $fetcher = new MailFetcher($this->config);
        try {
            $fetcher->fetch(new FetchOptions(outputDir: $this->outputDir, targetFolder: 'DoesNotExist'));
            self::fail('Exception expected');
        } catch (\EHAERER\FetchMail\Exception\ConfigurationException $e) {
            self::assertStringContainsString('DoesNotExist', $e->getMessage());
        } finally {
            $fetcher->disconnect();
        }
        self::assertSame([], glob($this->outputDir . '*.eml'));
    }

    private function appendFixtures(): void
    {
        $inbox = $this->mailbox->inbox()->messages();
        foreach (self::fixtures() as $raw) {
            $inbox->append(str_replace("\n", "\r\n", $raw));
        }
    }

    /**
     * @return list<string>
     */
    private static function fixtures(): array
    {
        $pdf1 = base64_encode('%PDF-first');
        $pdf2 = base64_encode('%PDF-second');
        $png = base64_encode('PNGDATA');
        $php = base64_encode('<?php echo "pwned";');

        return [
            <<<MAIL
                From: =?UTF-8?Q?J=C3=B6rg_M=C3=BCller?= <joerg@example.com>
                To: test@example.com
                Subject: =?UTF-8?B?UmVjaG51bmcgR3LDvMOfZQ==?=
                Date: Mon, 02 Nov 2026 10:00:00 +0100
                Message-ID: <invoice-1@example.com>
                MIME-Version: 1.0
                Content-Type: multipart/mixed; boundary="outer"

                --outer
                Content-Type: multipart/related; boundary="rel"

                --rel
                Content-Type: multipart/alternative; boundary="alt"

                --alt
                Content-Type: text/plain; charset=iso-8859-1
                Content-Transfer-Encoding: quoted-printable

                Viele Gr=FC=DFe
                --alt
                Content-Type: text/html; charset=utf-8

                <p>Viele Grüße</p><img src="cid:logo@example.com">
                --alt--
                --rel
                Content-Type: image/png; name="logo.png"
                Content-Transfer-Encoding: base64
                Content-ID: <logo@example.com>
                Content-Disposition: inline; filename="logo.png"

                $png
                --rel--
                --outer
                Content-Type: application/pdf; name="report.pdf"
                Content-Transfer-Encoding: base64
                Content-Disposition: attachment; filename="report.pdf"

                $pdf1
                --outer
                Content-Type: application/pdf
                Content-Transfer-Encoding: base64
                Content-Disposition: attachment; filename="=?UTF-8?B?w5xiZXJzaWNodC5wZGY=?="

                $pdf1
                --outer
                Content-Type: application/x-php; name="../../evil.php"
                Content-Transfer-Encoding: base64
                Content-Disposition: attachment; filename="../../evil.php"

                $php
                --outer--
                MAIL,
            <<<MAIL
                From: other@example.com
                Subject: Second
                Date: Mon, 02 Nov 2026 10:00:00 +0100
                Message-ID: <invoice-2@example.com>
                MIME-Version: 1.0
                Content-Type: multipart/mixed; boundary="b"

                --b
                Content-Type: text/plain

                Second report
                --b
                Content-Type: application/pdf; name="report.pdf"
                Content-Transfer-Encoding: base64
                Content-Disposition: attachment; filename="report.pdf"

                $pdf2
                --b--
                MAIL,
            <<<MAIL
                Subject: (no sender)
                Message-ID: <nosender@example.com>
                Content-Type: text/plain

                Mail without From header and without Date.
                MAIL,
            <<<MAIL
                From: shop@example.com
                Subject: Preis
                Date: Tue, 03 Nov 2026 09:00:00 +0100
                Content-Type: text/plain; charset=windows-1252
                Content-Transfer-Encoding: quoted-printable

                Preis: 5 =80
                MAIL,
        ];
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function sortedBaseNames(array $paths): array
    {
        $names = array_map('basename', $paths);
        sort($names);

        return $names;
    }

    private function removeDirectory(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
