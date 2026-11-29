<?php

declare(strict_types=1);

/*
 * Fetches mails. Kept for backward compatibility: the preferred CLI entry point is bin/fetch-mail.
 *
 * CLI: php public/index.php --credentials 0 --inputDir /path/to/input --allowedFileExt pdf
 * Web: disabled by default, because every request would read (and possibly move/delete) mails.
 *      Enable it only in a protected environment by setting the env variable FETCH_MAIL_WEB_ENABLED=1.
 */

use EHAERER\FetchMail\Cli\FetchCommand;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (PHP_SAPI === 'cli') {
    exit((new FetchCommand())->run($argv));
}

if (getenv('FETCH_MAIL_WEB_ENABLED') !== '1') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Web access is disabled. Use the command line (bin/fetch-mail) or set FETCH_MAIL_WEB_ENABLED=1.';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
// output directory outside of the document root, so saved attachments can never be executed by the web server
$command = new FetchCommand(html: true, defaultInputDir: $root . '/input');
$exitCode = $command->run(['index.php', '--credentials', '0', '--limit', '100']);
if ($exitCode !== FetchCommand::EXIT_OK) {
    http_response_code(500);
}
