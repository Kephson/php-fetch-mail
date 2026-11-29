<?php

declare(strict_types=1);

namespace EHAERER\FetchMail\Cli;

use DirectoryTree\ImapEngine\Exceptions\Exception as ImapEngineException;
use EHAERER\FetchMail\ConfigLoader;
use EHAERER\FetchMail\Exception\ConfigurationException;
use EHAERER\FetchMail\FetchedMessage;
use EHAERER\FetchMail\FetchOptions;
use EHAERER\FetchMail\MailFetcher;
use Throwable;

/**
 * Command line front end: parses arguments, runs the fetcher, prints a summary.
 */
final class FetchCommand
{
    public const EXIT_OK = 0;
    public const EXIT_MESSAGE_ERRORS = 1;
    public const EXIT_USAGE = 2;
    public const EXIT_CONNECTION = 3;

    /** option => takes a value (false = boolean flag, value optional) */
    private const OPTIONS = [
        'credentials' => true,
        'config' => true,
        'inputDir' => true,
        'limit' => true,
        'allowedFileExt' => true,
        'saveToFile' => false,
        'delete' => false,
        'mailTargetFolder' => true,
        'attachmentsRequired' => false,
        'sort' => true,
        'unseen' => false,
        'maxMessageSize' => true,
        'maxAttachmentSize' => true,
        'errorLog' => true,
        'listFolders' => false,
        'help' => false,
        // legacy: "php script.php -c php.ini …" passes the php.ini switch to the script; it is ignored
        'c' => true,
    ];

    /** legacy / alternative spellings */
    private const ALIASES = [
        'targetFolder' => 'mailTargetFolder',
        'list-folders' => 'listFolders',
        'h' => 'help',
    ];

    /** @var callable(string): void */
    private $writer;

    /**
     * @param bool $html Output for a browser (escaped, <br> line breaks)
     * @param callable(string): void|null $writer
     */
    public function __construct(
        private readonly bool $html = false,
        ?callable $writer = null,
        private readonly ?string $defaultInputDir = null,
    ) {
        $this->writer = $writer ?? static function (string $text): void {
            echo $text;
        };
    }

    /**
     * @param list<string> $argv including the script name at index 0
     */
    public function run(array $argv): int
    {
        try {
            $args = self::parseArguments(array_slice($argv, 1));
        } catch (ConfigurationException $e) {
            $this->line('Error: ' . $e->getMessage());
            $this->line('Use --help to show all options.');

            return self::EXIT_USAGE;
        }

        if (self::bool($args, 'help', false)) {
            $this->help();

            return self::EXIT_OK;
        }

        $fetcher = null;
        try {
            $fetcher = MailFetcher::fromConfigFile($args['credentials'] ?? '0', $args['config'] ?? null);

            if (self::bool($args, 'listFolders', false)) {
                $this->line('Found following folders:');
                foreach ($fetcher->listFolders() as $folder) {
                    $this->line($folder);
                }

                return self::EXIT_OK;
            }

            $options = $this->buildOptions($args);
            $this->line('--- Reading mailbox... ---');
            $results = $fetcher->fetch($options);
        } catch (ConfigurationException $e) {
            $this->line('Error: ' . $e->getMessage());

            return self::EXIT_USAGE;
        } catch (ImapEngineException $e) {
            $this->line('Cannot connect to mailbox: ' . $e->getMessage());
            $this->log($args, ['Connection error: ' . $e->getMessage()]);

            return self::EXIT_CONNECTION;
        } catch (Throwable $e) {
            $this->line('Error: ' . $e->getMessage());
            $this->log($args, [$e::class . ': ' . $e->getMessage()]);

            return self::EXIT_CONNECTION;
        } finally {
            try {
                $fetcher?->disconnect();
            } catch (Throwable) {
                // connection already gone
            }
        }

        return $this->report($results, $args);
    }

    /**
     * @param list<string> $tokens
     * @return array<string, string>
     */
    public static function parseArguments(array $tokens): array
    {
        $args = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '-')) {
                throw new ConfigurationException(sprintf('Unexpected argument "%s".', $token));
            }
            $name = ltrim($token, '-');
            $value = null;
            if (str_contains($name, '=')) {
                [$name, $value] = explode('=', $name, 2);
            }
            $name = self::ALIASES[$name] ?? $name;
            if (!array_key_exists($name, self::OPTIONS)) {
                throw new ConfigurationException(sprintf('Unknown option "--%s".', $name));
            }

            if ($value === null) {
                $next = $tokens[$i + 1] ?? null;
                $nextIsValue = $next !== null && !str_starts_with($next, '--');
                if (self::OPTIONS[$name]) {
                    if (!$nextIsValue) {
                        throw new ConfigurationException(sprintf('Option "--%s" needs a value.', $name));
                    }
                    $value = $next;
                    $i++;
                } elseif ($nextIsValue && self::parseBool($next) !== null) {
                    $value = $next;
                    $i++;
                } else {
                    $value = '1';
                }
            }
            if ($name !== 'c') {
                $args[$name] = $value;
            }
        }

        return $args;
    }

    /**
     * @param array<string, string> $args
     */
    private function buildOptions(array $args): FetchOptions
    {
        $limit = $args['limit'] ?? '100';
        if (!ctype_digit($limit)) {
            throw new ConfigurationException('--limit must be a non-negative integer.');
        }
        $sort = strtolower($args['sort'] ?? 'desc');
        if (!in_array($sort, ['asc', 'desc'], true)) {
            throw new ConfigurationException('--sort must be "asc" or "desc".');
        }

        return new FetchOptions(
            outputDir: $args['inputDir'] ?? $this->defaultInputDir ?? (getcwd() ?: '.') . '/input',
            limit: (int) $limit,
            newestFirst: $sort === 'desc',
            allowedExtensions: $args['allowedFileExt'] ?? [],
            saveEml: self::bool($args, 'saveToFile', true),
            delete: self::bool($args, 'delete', false),
            targetFolder: $args['mailTargetFolder'] ?? null,
            attachmentsRequired: self::bool($args, 'attachmentsRequired', false),
            onlyUnseen: self::bool($args, 'unseen', false),
            maxMessageSize: FetchOptions::parseSize($args['maxMessageSize'] ?? 0),
            maxAttachmentSize: FetchOptions::parseSize($args['maxAttachmentSize'] ?? 0),
        );
    }

    /**
     * @param list<FetchedMessage> $results
     * @param array<string, string> $args
     */
    private function report(array $results, array $args): int
    {
        $processed = 0;
        $skipped = 0;
        $attachments = 0;
        $errors = [];
        foreach ($results as $message) {
            if ($message->isFailed()) {
                $status = 'ERROR: ' . $message->error;
                $errors[] = sprintf('Message UID %d: %s', $message->uid, $message->error);
            } elseif ($message->processed) {
                $status = 'processed';
                $processed++;
                $attachments += count($message->attachments);
            } else {
                $status = 'skipped' . ($message->skipReason !== null ? ' (' . $message->skipReason . ')' : '');
                $skipped++;
            }
            $this->line(sprintf(
                '%d - %s - %s - %s - %s',
                $message->uid,
                $message->date?->format('d.m.Y H:i') ?? '-',
                $message->subject,
                $message->fromEmail ?? '-',
                $status
            ));
        }

        $this->line(sprintf(
            '--> Read %d message(s): %d processed, %d skipped, %d failed; %d attachment(s) saved.',
            count($results),
            $processed,
            $skipped,
            count($errors),
            $attachments
        ));
        $this->log($args, $errors);

        return $errors === [] ? self::EXIT_OK : self::EXIT_MESSAGE_ERRORS;
    }

    /**
     * @param array<string, string> $args
     * @param list<string> $errors
     */
    private function log(array $args, array $errors): void
    {
        if ($errors === []) {
            return;
        }
        $file = $args['errorLog'] ?? dirname(ConfigLoader::defaultConfigFile(), 2) . '/logs/errors.txt';
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return;
        }
        $timestamp = date('Y-m-d H:i:s');
        $lines = array_map(static fn(string $error): string => $timestamp . ' - ' . $error . PHP_EOL, $errors);
        @file_put_contents($file, implode('', $lines), FILE_APPEND | LOCK_EX);
    }

    private function help(): void
    {
        $help = <<<TXT
            Usage: fetch-mail [options]

              --credentials <key>        Key of the mailbox in login/config.php (default: 0)
              --config <file>            Alternative config file
              --inputDir <dir>           Output directory for .eml files; attachments go to <dir>/attachments/
              --limit <n>                Max. number of messages, 0 = unlimited (default: 100)
              --sort asc|desc            Process oldest or newest messages first (default: desc)
              --allowedFileExt <list>    Only save attachments with these extensions, e.g. pdf,png
              --saveToFile 0|1           Save messages as .eml file (default: 1)
              --attachmentsRequired 0|1  Only process messages with at least one allowed attachment
              --unseen                   Only fetch unread messages and mark processed ones as read
              --maxMessageSize <size>    Skip larger messages without downloading them, e.g. 25M (default: no limit)
              --maxAttachmentSize <size> Do not save larger attachments, e.g. 10M (default: no limit)
              --mailTargetFolder <name>  Move processed messages to this folder (alias: --targetFolder)
              --delete 0|1               Delete processed messages (cannot be combined with moving)
              --listFolders              List all folders of the mailbox
              --errorLog <file>          Error log file (default: logs/errors.txt)
              --help                     Show this help

            Exit codes: 0 = ok, 1 = some messages failed, 2 = invalid options/config, 3 = connection error
            TXT;
        foreach (explode("\n", $help) as $line) {
            $this->line($line);
        }
    }

    /**
     * @param array<string, string> $args
     */
    private static function bool(array $args, string $name, bool $default): bool
    {
        if (!isset($args[$name])) {
            return $default;
        }

        return self::parseBool($args[$name])
            ?? throw new ConfigurationException(sprintf('--%s must be 0 or 1.', $name));
    }

    private static function parseBool(string $value): ?bool
    {
        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off', '' => false,
            default => null,
        };
    }

    private function line(string $text): void
    {
        ($this->writer)($this->html
            ? htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "<br>\n"
            : $text . PHP_EOL);
    }
}
