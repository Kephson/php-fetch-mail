<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use EHAERER\FetchMail\Exception\ConfigurationException;

/**
 * Loads mailbox credentials from a PHP config file that returns an array of mailboxes.
 */
final class ConfigLoader
{
    public static function defaultConfigFile(): string
    {
        return dirname(__DIR__) . '/login/config.php';
    }

    public static function load(string|int $key, ?string $configFile = null): MailboxConfig
    {
        $configFile ??= self::defaultConfigFile();
        if (!is_file($configFile) || !is_readable($configFile)) {
            throw new ConfigurationException(sprintf(
                'Config file "%s" not found. Copy login/config.sample.php to login/config.php.',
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
