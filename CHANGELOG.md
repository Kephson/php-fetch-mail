# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [2.0.1] - 2026-11-29

### Fixed

- Installed as a dependency (`composer require`), the default config file `login/config.php` and the
  error log `logs/errors.txt` were expected inside `vendor/ehaerer/php-fetch-mail/`, where they would be
  lost on the next `composer update`. They are now looked up in the current working directory.
  Used as root project (cloned repository), nothing changes.
- The error message for a missing config file now mentions the `--config <file>` option.

### Changed

- Requires `composer-runtime-api` ^2.0 (Composer 2).

## [2.0.0] - 2026-11-29

Version 2 is a rewrite with the help of Claude Code with Opus 5.5. It no longer needs `ext-imap`, runs on PHP 8.2 to 8.5 and fixes several bugs,
including a security issue. Existing `login/config.php` files and CLI calls keep working;
see "Upgrading from version 1" in the README.

### Breaking changes

- PHP 8.2 or newer is required; PHP 7.4 – 8.1 are no longer supported.
- `ext-imap` is replaced by [DirectoryTree/ImapEngine](https://github.com/DirectoryTree/ImapEngine).
  `ext-imap` was removed from PHP core in PHP 8.4 and cannot be built on current Linux distributions
  such as Debian 13.
- The class `EHAERER\FetchMail\Imap` was removed. Use `MailFetcher`, `FetchOptions` and `MailboxConfig` instead.
- Web requests to `public/index.php` and `public/list_folders.php` are refused (HTTP 403) unless the
  environment variable `FETCH_MAIL_WEB_ENABLED=1` is set. In web mode, files are written to `input/`
  outside of the document root.
- Unknown CLI options now cause an error (exit code 2) instead of being ignored.
- Using `--delete 1` together with a target folder is rejected. Before, the message was deleted and the move failed.
- Attached e-mails (`message/rfc822`) are no longer saved as one file; their attachments are extracted instead.
- `.eml` files are named `<date>_<uid>_<sender>.eml` and contain the unmodified original message.
  `templates/template.eml` was removed.
- The library no longer calls `exit()` or `die()`; errors are reported with exceptions.

### Added

- CLI entry point `bin/fetch-mail`, also installed as a Composer binary.
- `--maxMessageSize <size>`: messages over the limit are filtered by the server (IMAP `SEARCH SMALLER`)
  and never downloaded. They are listed as skipped with a reason and stay in the mailbox.
- `--maxAttachmentSize <size>`: attachments over the limit are not saved. Sizes can be given as
  `500K`, `20M`, `1.5G` or in bytes.
- `--unseen`: only fetch unread messages and mark processed ones as read.
- `--sort asc|desc`, `--listFolders`, `--config <file>`, `--errorLog <file>` and `--help`.
- Options can be written as `--key value` or `--key=value`; `--targetFolder` is accepted as an alias
  for `--mailTargetFolder`.
- Exit codes: `0` ok, `1` some messages failed, `2` invalid options or configuration, `3` connection error.
- New config format with `host`, `port`, `encryption` (`ssl`, `starttls` or none), `validateCert`
  and `folder`. The old c-client format (`'hostname' => '{imap.example.com:993/imap/ssl}'`) is still
  read and converted automatically.
- The result of each message (`FetchedMessage`) reports skipped attachments, the reason a message was
  skipped (`skipReason`), its size and any error.
- Unit and integration tests (PHPUnit, GreenMail), PHPStan at level max, PHP-CS-Fixer with PER-CS 3.0.
- GitHub Actions CI for PHP 8.2 – 8.5, including a run with the lowest allowed dependency versions.
- `.gitattributes` with fixed line endings (LF, CRLF only for `.bat`) and a smaller Composer dist package.

### Changed

- Messages are loaded in batches of 10; attachments are streamed to disk instead of being held in memory.
- Processed messages are moved or deleted in batches after all messages were handled, with a single expunge.
- Messages are only moved or deleted after they were stored successfully. Skipped and failed messages
  stay untouched in the mailbox.
- A missing target folder is reported before any message is processed.
- If one message fails, the files already written for it are removed and the other messages are still processed.
- Directories are created with permissions `0775` instead of `0777`.
- `composer.json`: package type `library`, no more `minimum-stability: dev`, dependencies resolved for PHP 8.2.

### Fixed

- **Security:** attachment file names such as `../../public/shell.php` could write files outside the
  attachment directory, possibly into the web root. File names are now sanitized.
- **Security:** mail subjects and senders were printed unescaped to the browser (XSS).
- Attachments with the same name overwrote each other (`report.pdf` instead of `report_2.pdf`).
- Character sets written in lower case (`iso-8859-1`, `windows-1252`) were treated as UTF-8, which broke umlauts.
- MIME-encoded attachment file names (`=?UTF-8?B?…?=`) were saved without decoding.
- Text, HTML and raw body of the previous message could end up in the next message or its `.eml` file.
- Messages without a sender caused a fatal `TypeError`.
- Inline images (`cid:`) in the HTML part were never replaced with the saved files.
- The `--allowedFileExt` list was case-sensitive and did not allow spaces (`PDF, png`).
- Without `--inputDir`, attachments could be written to the file system root `/`.
- CLI values containing `--` were treated as option names.
- Two messages from the same sender within the same minute overwrote each other's `.eml` file.
- The examples in `execution_examples.bat` used `--targetFolder`, which version 1 did not support.

## [1.0.4] and earlier

Version 1 was based on `ext-imap` and supported PHP 7.4 – 8.x.

[2.0.1]: https://github.com/Kephson/php-fetch-mail/compare/2.0.0...2.0.1
[2.0.0]: https://github.com/Kephson/php-fetch-mail/compare/1.0.4...2.0.0
[1.0.4]: https://github.com/Kephson/php-fetch-mail/releases/tag/1.0.4
