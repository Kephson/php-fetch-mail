<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use Composer\InstalledVersions;
use EHAERER\FetchMail\Exception\ConfigurationException;

/**
 * Loads mailbox credentials from a PHP config file that returns an array of mailboxes.
 */
final class ConfigLoader
{
    private const PACKAGE_NAME = 'ehaerer/php-fetch-mail';

    /**
     * Directory for the default config file (login/config.php) and error log (logs/errors.txt):
     * - this package is the root project (git clone / composer create-project): the package directory
     * - installed as dependency (composer require): the current working directory, never vendor/
     */
    public static function baseDirectory(): string
    {
        $rootPackage = class_exists(InstalledVersions::class) ? InstalledVersions::getRootPackage()['name'] : null;

        return self::resolveBaseDirectory($rootPackage, getcwd() ?: '.');
    }

    /**
     * @internal separated for tests
     */
    public static function resolveBaseDirectory(?string $rootPackageName, string $workingDirectory): string
    {
        return $rootPackageName === self::PACKAGE_NAME || $rootPackageName === null
            ? dirname(__DIR__)
            : rtrim($workingDirectory, '/\\');
    }

    public static function defaultConfigFile(): string
    {
        return self::baseDirectory() . '/login/config.php';
    }

    public static function load(string|int $key, ?string $configFile = null): MailboxConfig
    {
        $configFile ??= self::defaultConfigFile();
        if (!is_file($configFile) || !is_readable($configFile)) {
            throw new ConfigurationException(sprintf(
                'Config file "%s" not found. Create it from login/config.sample.php'
                . ' or pass the path of your config file (CLI: --config <file>).',
                $configFile
            ));
        }

        $all = (static fn(string $file): mixed => require $file)($configFile);
        if (!is_array($all)) {
            throw new ConfigurationException(sprintf('Config file "%s" must return an array.', $configFile));
        }

        // CLI values are strings: allow "0" to match the integer key 0
        $entry = $all[$key] ?? (is_numeric($key) ? ($all[(int) $key] ?? null) : null);
        if (!is_array($entry)) {
            throw new ConfigurationException(sprintf('No mailbox configuration with key "%s" found.', $key));
        }

        return MailboxConfig::fromArray($entry);
    }
}
