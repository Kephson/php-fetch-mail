# PHP fetch mail

PHP library and command line tool to fetch e-mails from an IMAP mailbox and store them as `.eml` files
together with their attachments. Processed mails can be moved to another folder or deleted.

Since version 2 it is based on [DirectoryTree/ImapEngine](https://github.com/DirectoryTree/ImapEngine) and
**no longer needs `ext-imap`**, which was removed from PHP core in PHP 8.4 and can no longer be built on
current Linux distributions (e.g. Debian 13).

## Requirements

* PHP 8.2 – 8.5 (tested on 8.2, 8.3, 8.4 and 8.5)
* ext-mbstring, ext-ctype, ext-iconv, ext-openssl, ext-fileinfo (part of nearly every PHP build)

## Installation

```
composer require ehaerer/php-fetch-mail
```

or clone the repository and run `composer install`.

## Configuration

Copy `login/config.sample.php` to `login/config.php` and add your mailbox(es):

```php
return [
    0 => [
        'host' => 'imap.example.com',
        'port' => 993,
        'encryption' => 'ssl',      // "ssl", "starttls" or "" (unencrypted)
        'validateCert' => true,
        'folder' => 'INBOX',
        'username' => 'me@example.com',
        'password' => '…',
    ],
];
```

When the package is installed as a dependency (`composer require`), `login/config.php` and
`logs/errors.txt` are looked up in the current working directory instead of inside `vendor/`.
Alternatively pass the config file with `--config <file>`.

The old format of version 1 (`'hostname' => '{imap.example.com:993/imap/ssl}'`, `'defaultFolder'`) is still
supported and converted automatically.

## Command line

```
php bin/fetch-mail --credentials 0 --inputDir /path/to/input --allowedFileExt pdf,png --mailTargetFolder "INBOX/Processed"
```

On Windows see `execution_examples.bat`. `public/index.php` and `public/list_folders.php` accept the same
options for backward compatibility.

| Option | Description | Default |
|---|---|---|
| `--credentials <key>` | Key of the mailbox in `login/config.php` | `0` |
| `--config <file>` | Alternative config file | `login/config.php` |
| `--inputDir <dir>` | Directory for `.eml` files; attachments are saved to `<dir>/attachments/` | `./input` |
| `--limit <n>` | Max. number of messages, `0` = unlimited | `100` |
| `--sort asc\|desc` | Process oldest or newest messages first | `desc` |
| `--allowedFileExt <list>` | Only save attachments with these extensions, e.g. `pdf,png` | all |
| `--saveToFile 0\|1` | Save each processed message as `.eml` file | `1` |
| `--attachmentsRequired 0\|1` | Only process messages with at least one allowed attachment | `0` |
| `--unseen` | Only fetch unread messages and mark processed ones as read | off |
| `--maxMessageSize <size>` | Skip larger messages without downloading them (e.g. `25M`); they are listed as skipped and stay in the mailbox | no limit |
| `--maxAttachmentSize <size>` | Do not save larger attachments (e.g. `10M`) | no limit |
| `--mailTargetFolder <name>` | Move processed messages to this folder (alias `--targetFolder`) | – |
| `--delete 0\|1` | Delete processed messages (cannot be combined with moving) | `0` |
| `--listFolders` | List all folders of the mailbox | – |
| `--errorLog <file>` | Error log file | `logs/errors.txt` |
| `--help` | Show all options | – |

Exit codes: `0` ok, `1` some messages failed, `2` invalid options or configuration, `3` connection error.

Messages are only moved or deleted after they were stored successfully. Skipped messages
(`--attachmentsRequired`) and failed messages stay untouched in the mailbox.

## Usage as library

```php
use EHAERER\FetchMail\FetchOptions;
use EHAERER\FetchMail\MailboxConfig;
use EHAERER\FetchMail\MailFetcher;

$fetcher = new MailFetcher(new MailboxConfig(
    host: 'imap.example.com',
    username: 'me@example.com',
    password: getenv('IMAP_PASSWORD'),
));
// or with a key from login/config.php: $fetcher = MailFetcher::fromConfigFile(0);

$messages = $fetcher->fetch(new FetchOptions(
    outputDir: '/var/data/mail-input',
    allowedExtensions: ['pdf'],
    targetFolder: 'INBOX/Processed',
    attachmentsRequired: true,
));
$fetcher->disconnect();

foreach ($messages as $message) {
    // $message->uid, ->subject, ->fromEmail, ->date, ->text, ->html,
    // ->attachments (saved paths), ->emlPath, ->processed, ->error
}
```

Errors are reported with exceptions (`ConfigurationException`, ImapEngine connection exceptions) – the library
never calls `exit()`.

## Web server

Running the fetcher via web server is **disabled by default**: every request would read and possibly move or
delete mails, and saved attachments must never be reachable through the document root.
For a protected local environment (e.g. [DDEV](https://ddev.com/)) it can be enabled with the environment
variable `FETCH_MAIL_WEB_ENABLED=1`; files are then stored in `input/` outside of `public/`.

## Security notes

* Attachment file names are sanitized (no path components, no reserved characters) and existing files are
  never overwritten (`report.pdf`, `report_1.pdf`, …).
* Restrict saved attachments with `--allowedFileExt` and keep the input directory outside of any web root.

## Development

```
composer install
composer test        # unit tests; integration tests need an IMAP server, see below
composer analyse     # PHPStan, level max
composer cs-check    # code style (PER-CS), fix with: composer cs-fix
```

Integration tests against [GreenMail](https://greenmail-mail-test.github.io/greenmail/):

```
docker run -d --name greenmail -p 3143:3143 \
  -e GREENMAIL_OPTS="-Dgreenmail.setup.test.imap -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.auth.disabled" \
  greenmail/standalone
IMAP_TEST_HOST=localhost IMAP_TEST_PORT=3143 vendor/bin/phpunit
```

## Upgrading from version 1

* The class `EHAERER\FetchMail\Imap` was replaced by `MailFetcher`, `FetchOptions` and `MailboxConfig`.
* `ext-imap` is no longer required; existing `login/config.php` files keep working.
* CLI options are unchanged; unknown options now cause an error instead of being ignored.
* `--delete 1` together with a target folder is rejected (previously the move silently failed).
* Attached e-mails (`message/rfc822`) are no longer saved as one file; their attachments are extracted instead.
* `public/index.php` refuses web requests unless `FETCH_MAIL_WEB_ENABLED=1` is set.
