<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Tests\Unit;

use EHAERER\FetchMail\ConfigLoader;
use EHAERER\FetchMail\Exception\ConfigurationException;
use EHAERER\FetchMail\MailboxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailboxConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int, string, bool}>
     */
    public static function legacyStrings(): iterable
    {
        yield 'ssl' => ['{imap.example.com:993/imap/ssl}', 'imap.example.com', 993, 'ssl', true];
        yield 'ssl without port' => ['{imap.example.com/imap/ssl}', 'imap.example.com', 993, 'ssl', true];
        yield 'novalidate-cert' => ['{imap.example.com:993/imap/ssl/novalidate-cert}', 'imap.example.com', 993, 'ssl', false];
        yield 'tls means STARTTLS in c-client' => ['{imap.example.com:143/imap/tls}', 'imap.example.com', 143, 'starttls', true];
        yield 'notls' => ['{localhost:3143/imap/notls}', 'localhost', 3143, '', true];
        yield 'no flags' => ['{mail.example.org}', 'mail.example.org', 143, 'starttls', true];
    }

    #[DataProvider('legacyStrings')]
    public function testLegacyHostnameIsConverted(string $mailbox, string $host, int $port, string $encryption, bool $validate): void
    {
        $config = MailboxConfig::fromArray([
            'hostname' => $mailbox,
            'defaultFolder' => 'INBOX',
            'username' => 'user',
            'password' => 'secret',
        ]);

        self::assertSame($host, $config->host);
        self::assertSame($port, $config->port);
        self::assertSame($encryption, $config->encryption);
        self::assertSame($validate, $config->validateCert);
        self::assertSame('INBOX', $config->folder);
    }

    public function testFolderInLegacyStringIsUsedWhenNoDefaultFolderGiven(): void
    {
        $config = MailboxConfig::fromArray(['hostname' => '{imap.example.com:993/imap/ssl}Archive', 'username' => 'u']);

        self::assertSame('Archive', $config->folder);
    }

    public function testNewFormat(): void
    {
        $config = MailboxConfig::fromArray([
            'host' => 'imap.example.com',
            'port' => '1993',
            'encryption' => 'starttls',
            'folder' => 'INBOX/Invoices',
            'username' => 'u',
            'password' => 'p',
            'validateCert' => false,
        ]);

        self::assertSame(1993, $config->port);
        self::assertSame('starttls', $config->encryption);
        self::assertSame('INBOX/Invoices', $config->folder);
        self::assertFalse($config->toImapEngineConfig()['validate_cert']);
    }

    public function testPasswordIsHiddenInDumps(): void
    {
        $config = new MailboxConfig('imap.example.com', 'user', 'top-secret');

        self::assertStringNotContainsString('top-secret', print_r($config, true));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'empty host' => [['host' => '']];
        yield 'invalid port' => [['host' => 'h', 'port' => 70000]];
        yield 'port not numeric' => [['host' => 'h', 'port' => 'abc']];
        yield 'unknown encryption' => [['host' => 'h', 'encryption' => 'rot13']];
        yield 'password is array' => [['host' => 'h', 'password' => ['x']]];
        yield 'unparsable legacy string' => [['hostname' => 'imap.example.com']];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigThrows(array $config): void
    {
        $this->expectException(ConfigurationException::class);
        MailboxConfig::fromArray($config);
    }

    public function testLoaderFindsNumericKeyGivenAsString(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cfg');
        file_put_contents($file, '<?php return [0 => ["host" => "zero"], "myKey" => ["host" => "named"]];');
        try {
            self::assertSame('zero', ConfigLoader::load('0', $file)->host);
            self::assertSame('named', ConfigLoader::load('myKey', $file)->host);

            $this->expectException(ConfigurationException::class);
            ConfigLoader::load('missing', $file);
        } finally {
            unlink($file);
        }
    }

    public function testBaseDirectoryIsThePackageWhenItIsTheRootProject(): void
    {
        $packageDir = dirname(__DIR__, 2);

        self::assertSame($packageDir, ConfigLoader::resolveBaseDirectory('ehaerer/php-fetch-mail', '/somewhere'));
        self::assertSame($packageDir, ConfigLoader::resolveBaseDirectory(null, '/somewhere'));
    }

    /**
     * Installed with "composer require": config and logs must not end up in vendor/.
     */
    public function testBaseDirectoryIsTheWorkingDirectoryWhenInstalledAsDependency(): void
    {
        self::assertSame('/srv/my-app', ConfigLoader::resolveBaseDirectory('acme/my-app', '/srv/my-app/'));
    }

    public function testMissingConfigMessageMentionsConfigOption(): void
    {
        try {
            ConfigLoader::load(0, '/does/not/exist.php');
            self::fail('Exception expected');
        } catch (ConfigurationException $e) {
            self::assertStringContainsString('--config <file>', $e->getMessage());
        }
    }

    public function testLoaderReportsMissingFile(): void
    {
        $this->expectException(ConfigurationException::class);
        ConfigLoader::load(0, '/does/not/exist.php');
    }
}
