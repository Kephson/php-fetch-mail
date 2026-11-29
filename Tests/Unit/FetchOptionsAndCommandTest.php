<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Tests\Unit;

use EHAERER\FetchMail\Cli\FetchCommand;
use EHAERER\FetchMail\Exception\ConfigurationException;
use EHAERER\FetchMail\FetchOptions;
use PHPUnit\Framework\TestCase;

final class FetchOptionsAndCommandTest extends TestCase
{
    /**
     * Regression: "PDF, png" did not match because the list was neither trimmed nor lower-cased.
     */
    public function testExtensionsAreNormalized(): void
    {
        $options = new FetchOptions('/tmp/out', allowedExtensions: 'PDF, .png ,,');

        self::assertSame(['pdf', 'png'], $options->allowedExtensions);
        self::assertTrue($options->isExtensionAllowed('Pdf'));
        self::assertFalse($options->isExtensionAllowed('php'));
        self::assertFalse($options->isExtensionAllowed(null));
    }

    public function testNoExtensionFilterAllowsEverything(): void
    {
        self::assertTrue((new FetchOptions('/tmp/out'))->isExtensionAllowed(null));
    }

    public function testDirectoriesGetTrailingSeparator(): void
    {
        $options = new FetchOptions('/tmp/out/');

        self::assertSame('/tmp/out' . DIRECTORY_SEPARATOR, $options->outputDir);
        self::assertSame('/tmp/out' . DIRECTORY_SEPARATOR . 'attachments' . DIRECTORY_SEPARATOR, $options->attachmentDir());
    }

    /**
     * Regression: delete + move deleted first and the move failed afterward.
     */
    public function testDeleteAndMoveCannotBeCombined(): void
    {
        $this->expectException(ConfigurationException::class);
        new FetchOptions('/tmp/out', delete: true, targetFolder: 'INBOX/Done');
    }

    /**
     * @return iterable<string, array{string|int, int}>
     */
    public static function sizes(): iterable
    {
        yield 'bytes' => ['1048576', 1_048_576];
        yield 'int' => [42, 42];
        yield 'kilobytes' => ['500K', 512_000];
        yield 'megabytes lower case with b' => ['20mb', 20_971_520];
        yield 'fraction' => ['1.5G', 1_610_612_736];
        yield 'zero' => ['0', 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sizes')]
    public function testParseSize(string|int $input, int $expected): void
    {
        self::assertSame($expected, FetchOptions::parseSize($input));
    }

    public function testParseSizeRejectsGarbage(): void
    {
        $this->expectException(ConfigurationException::class);
        FetchOptions::parseSize('20 Mio');
    }

    public function testFormatSize(): void
    {
        self::assertSame('512 B', FetchOptions::formatSize(512));
        self::assertSame('25.0 MB', FetchOptions::formatSize(25 * 1024 * 1024));
    }

    public function testNegativeSizeLimitIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        new FetchOptions('/tmp/out', maxMessageSize: -1);
    }

    public function testParseArgumentsSupportsBothSyntaxesAndAliases(): void
    {
        $args = FetchCommand::parseArguments([
            '--credentials', '1',
            '--inputDir=C:\\my input\\',
            '--targetFolder', 'INBOX/Processed',
            '--unseen',
            '--delete', '0',
            '--allowedFileExt', 'pdf,png',
        ]);

        self::assertSame([
            'credentials' => '1',
            'inputDir' => 'C:\\my input\\',
            'mailTargetFolder' => 'INBOX/Processed',
            'unseen' => '1',
            'delete' => '0',
            'allowedFileExt' => 'pdf,png',
        ], $args);
    }

    /**
     * Regression: strpos($val, '--') treated values containing "--" as option names.
     */
    public function testValuesContainingDashesAreNotOptions(): void
    {
        $args = FetchCommand::parseArguments(['--mailTargetFolder', 'Archive--2026']);

        self::assertSame(['mailTargetFolder' => 'Archive--2026'], $args);
    }

    /**
     * The documented Windows examples call "php.exe index.php -c php.ini --credentials 1".
     */
    public function testLegacyPhpIniSwitchAfterScriptIsIgnored(): void
    {
        $args = FetchCommand::parseArguments(['-c', 'C:\\php\\php.ini', '--credentials', '1']);

        self::assertSame(['credentials' => '1'], $args);
    }

    public function testUnknownOptionIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        FetchCommand::parseArguments(['--inptDir', '/tmp']);
    }

    public function testMissingValueIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        FetchCommand::parseArguments(['--inputDir', '--limit', '5']);
    }

    public function testInvalidValuesGiveUsageExitCode(): void
    {
        $output = '';
        $command = new FetchCommand(writer: function (string $text) use (&$output): void {
            $output .= $text;
        });

        self::assertSame(FetchCommand::EXIT_USAGE, $command->run(['x', '--limit', 'ten', '--config', '/nope.php']));
        self::assertStringContainsString('Error:', $output);
    }

    public function testHtmlOutputIsEscaped(): void
    {
        $output = '';
        $command = new FetchCommand(html: true, writer: function (string $text) use (&$output): void {
            $output .= $text;
        });

        $command->run(['x', '--<script>alert(1)</script>']);

        self::assertStringNotContainsString('<script>', $output);
        self::assertStringContainsString('&lt;script&gt;', $output);
    }
}
