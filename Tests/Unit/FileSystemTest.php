<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Tests\Unit;

use EHAERER\FetchMail\FileSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileSystemTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fetch-mail-test-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function fileNames(): iterable
    {
        yield 'plain' => ['report.pdf', 'report.pdf'];
        yield 'umlauts are kept' => ['Grüße März.pdf', 'Grüße März.pdf'];
        yield 'leading multibyte char' => ['Übersicht.pdf', 'Übersicht.pdf'];
        yield 'multibyte after path' => ['../Ärger.pdf', 'Ärger.pdf'];
        yield 'unix path traversal' => ['../../public/shell.php', 'shell.php'];
        yield 'windows path traversal' => ['..\\..\\public\\shell.php', 'shell.php'];
        yield 'absolute path' => ['/etc/cron.d/job', 'job'];
        yield 'hidden file' => ['.htaccess', 'htaccess'];
        yield 'only dots' => ['..', 'attachment'];
        yield 'empty' => ['', 'attachment'];
        yield 'null' => [null, 'attachment'];
        yield 'reserved chars' => ['a<b>c:d"e|f?g*h.txt', 'a_b_c_d_e_f_g_h.txt'];
        yield 'control chars' => ["evil\x00name\n.pdf", 'evil_name_.pdf'];
        yield 'windows device name' => ['CON.txt', '_CON.txt'];
    }

    #[DataProvider('fileNames')]
    public function testSanitizeFileName(?string $input, string $expected): void
    {
        self::assertSame($expected, FileSystem::sanitizeFileName($input));
    }

    public function testSanitizeLimitsLengthAndKeepsExtension(): void
    {
        $name = FileSystem::sanitizeFileName(str_repeat('ä', 300) . '.pdf');

        self::assertLessThanOrEqual(200, strlen($name));
        self::assertStringEndsWith('.pdf', $name);
        self::assertTrue(mb_check_encoding($name, 'UTF-8'));
    }

    /**
     * Regression: the old setFileName() returned "report.pdf" although report.pdf and report_1.pdf existed.
     */
    public function testUniquePathSkipsAllExistingFiles(): void
    {
        touch($this->dir . 'report.pdf');
        touch($this->dir . 'report_1.pdf');

        self::assertSame($this->dir . 'report_2.pdf', FileSystem::uniquePath($this->dir, 'report.pdf'));
    }

    /**
     * Regression: the old code removed every ".pdf" from the name, not only the extension.
     */
    public function testUniquePathOnlyTouchesTheExtension(): void
    {
        touch($this->dir . 'my.pdf.backup.pdf');

        self::assertSame($this->dir . 'my.pdf.backup_1.pdf', FileSystem::uniquePath($this->dir, 'my.pdf.backup.pdf'));
    }

    public function testUniquePathWithoutExtension(): void
    {
        touch($this->dir . 'README');

        self::assertSame($this->dir . 'README_1', FileSystem::uniquePath($this->dir, 'README'));
    }

    public function testWriteUniqueNeverOverwrites(): void
    {
        $first = FileSystem::writeUnique($this->dir, 'a.txt', 'first');
        $second = FileSystem::writeUnique($this->dir, 'a.txt', 'second');

        self::assertNotSame($first, $second);
        self::assertSame('first', file_get_contents($first));
        self::assertSame('second', file_get_contents($second));
    }

    public function testWriteUniqueCopiesStreams(): void
    {
        $content = random_bytes(200_000);
        $path = FileSystem::writeUnique($this->dir, 'bin.dat', \GuzzleHttp\Psr7\Utils::streamFor($content));

        self::assertSame($content, file_get_contents($path));
    }
}
