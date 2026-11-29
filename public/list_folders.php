<?php

declare(strict_types=1);

/*
 * Lists all folders of a mailbox. Kept for backward compatibility: prefer "bin/fetch-mail --listFolders".
 * Web access: see public/index.php (FETCH_MAIL_WEB_ENABLED=1).
 */

use EHAERER\FetchMail\Cli\FetchCommand;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI === 'cli') {
    exit((new FetchCommand())->run([...$argv, '--listFolders']));
}

if (getenv('FETCH_MAIL_WEB_ENABLED') !== '1') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Web access is disabled. Use the command line (bin/fetch-mail --listFolders) or set FETCH_MAIL_WEB_ENABLED=1.';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
(new FetchCommand(html: true))->run(['list_folders.php', '--credentials', '0', '--listFolders']);
