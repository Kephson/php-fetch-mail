<?php

declare(strict_types=1);

namespace EHAERER\FetchMail;

use EHAERER\FetchMail\Exception\ConfigurationException;

/**
 * Connection settings of one IMAP mailbox.
 *
 * Supports the new array format (host, port, encryption, …) as well as the legacy
 * ext-imap format with a c-client mailbox string, e.g. "{imap.example.com:993/imap/ssl}".
 */
final class MailboxConfig
{
    public const ENCRYPTION_SSL = 'ssl';
    public const ENCRYPTION_STARTTLS = 'starttls';
    public const ENCRYPTION_NONE = '';

    private const ENCRYPTIONS = [self::ENCRYPTION_SSL, self::ENCRYPTION_STARTTLS, self::ENCRYPTION_NONE];

    public function __construct(
        public readonly string $host,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly int $port = 993,
        public readonly string $encryption = self::ENCRYPTION_SSL,
        public readonly string $folder = 'INBOX',
        public readonly bool $validateCert = true,
        public readonly int $timeout = 30,
        public readonly string $authentication = 'plain',
    ) {
        if ($host === '') {
            throw new ConfigurationException('The IMAP host must not be empty.');
        }
        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException(sprintf('Invalid IMAP port "%d".', $port));
        }
        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            throw new ConfigurationException(sprintf(
                'Invalid encryption "%s", allowed are "ssl", "starttls" or "" (none).',
                $encryption
            ));
        }
        if (!in_array($authentication, ['plain', 'oauth'], true)) {
            throw new ConfigurationException(sprintf('Invalid authentication "%s".', $authentication));
        }
        if ($folder === '') {
            throw new ConfigurationException('The IMAP folder must not be empty.');
        }
    }

    /**
     * @param array<mixed> $config
     */
    public static function fromArray(array $config): self
    {
        if (isset($config['hostname']) && !isset($config['host'])) {
            $config = array_merge(self::parseLegacyMailboxString(self::string($config, 'hostname', '')), $config);
        }

        $encryption = strtolower(self::string($config, 'encryption', self::ENCRYPTION_SSL));
        if ($encryption === 'tls') {
            $encryption = self::ENCRYPTION_SSL;
        } elseif ($encryption === 'none' || $encryption === 'tcp') {
            $encryption = self::ENCRYPTION_NONE;
        }

        return new self(
            host: self::string($config, 'host', ''),
            username: self::string($config, 'username', ''),
            password: self::string($config, 'password', ''),
            port: self::int($config, 'port', $encryption === self::ENCRYPTION_SSL ? 993 : 143),
            encryption: $encryption,
            folder: self::string($config, 'folder', self::string($config, 'defaultFolder', 'INBOX')),
            validateCert: self::bool($config, 'validateCert', true),
            timeout: self::int($config, 'timeout', 30),
            authentication: self::string($config, 'authentication', 'plain'),
        );
    }

    /**
     * @param array<mixed> $config
     */
    private static function string(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? $default;
        if (!is_string($value) && !is_int($value)) {
            throw new ConfigurationException(sprintf('Config value "%s" must be a string.', $key));
        }

        return (string) $value;
    }

    /**
     * @param array<mixed> $config
     */
    private static function int(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        if (!is_int($value)) {
            throw new ConfigurationException(sprintf('Config value "%s" must be an integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $config
     */
    private static function bool(array $config, string $key, bool $default): bool
    {
        $value = $config[$key] ?? $default;
        if (!is_bool($value) && $value !== 0 && $value !== 1) {
            throw new ConfigurationException(sprintf('Config value "%s" must be true or false.', $key));
        }

        return (bool) $value;
    }

    /**
     * Converts a c-client mailbox string like "{imap.example.com:993/imap/ssl/novalidate-cert}INBOX".
     *
     * c-client semantics: "/ssl" = implicit TLS, "/tls" = STARTTLS, "/notls" = unencrypted,
     * no flag = opportunistic STARTTLS (mapped to STARTTLS here, which is stricter).
     *
     * @return array{host: string, port: int, encryption: string, validateCert: bool, folder?: string}
     */
    public static function parseLegacyMailboxString(string $mailbox): array
    {
        if (!preg_match('/^\{(?<host>[^:\/}]+)(?::(?<port>\d+))?(?<flags>(?:\/[^}]*)?)}(?<folder>.*)$/', trim($mailbox), $m)) {
            throw new ConfigurationException(sprintf('Cannot parse legacy mailbox string "%s".', $mailbox));
        }

        $flags = array_map('strtolower', array_filter(explode('/', $m['flags'])));

        $encryption = match (true) {
            in_array('ssl', $flags, true) => self::ENCRYPTION_SSL,
            in_array('notls', $flags, true) => self::ENCRYPTION_NONE,
            default => self::ENCRYPTION_STARTTLS,
        };

        $result = [
            'host' => $m['host'],
            'port' => $m['port'] !== '' ? (int) $m['port'] : ($encryption === self::ENCRYPTION_SSL ? 993 : 143),
            'encryption' => $encryption,
            'validateCert' => !in_array('novalidate-cert', $flags, true),
        ];
        if ($m['folder'] !== '') {
            $result['folder'] = $m['folder'];
        }

        return $result;
    }

    /**
     * @return array<string, mixed> configuration for DirectoryTree\ImapEngine\Mailbox
     */
    public function toImapEngineConfig(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'encryption' => $this->encryption,
            'validate_cert' => $this->validateCert,
            'username' => $this->username,
            'password' => $this->password,
            'timeout' => $this->timeout,
            'authentication' => $this->authentication,
        ];
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'username' => $this->username, 'password' => '***'];
    }
}
