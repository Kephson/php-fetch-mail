<?php

/*
 * Copy this file to login/config.php and add your IMAP mailboxes.
 * Select a mailbox on the command line with --credentials <key>.
 */
return [
    0 => [
        /* IMAP server */
        'host' => 'imap.example.com',
        /* 993 for "ssl", 143 for "starttls" or "" (unencrypted) */
        'port' => 993,
        /* "ssl" (implicit TLS), "starttls" or "" (unencrypted, only for local testing) */
        'encryption' => 'ssl',
        /* set to false only for self-signed certificates */
        'validateCert' => true,
        /* folder to read from */
        'folder' => 'INBOX',
        'username' => '',
        'password' => '',
    ],
    'oldFormat' => [
        /*
         * The old ext-imap format is still supported and converted automatically:
         * "/ssl" = implicit TLS, "/tls" = STARTTLS, "/notls" = unencrypted, "/novalidate-cert"
         */
        'hostname' => '{imap.example.com:993/imap/ssl}',
        'defaultFolder' => 'INBOX',
        'username' => '',
        'password' => '',
    ],
];
