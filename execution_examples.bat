REM Note: PHP options like "-c php.ini" belong BEFORE the script path.
REM bin\fetch-mail is the CLI entry point; public\index.php and public\list_folders.php still work the same way.

REM show all options
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --help

REM example listing of mailbox folders
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --credentials 1 --listFolders

REM example without writing mail to eml file and only saving pdf attachments
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --credentials 1 --allowedFileExt pdf --inputDir "C:\my-path-to-input-folder\input-test\with spaces" --saveToFile 0

REM example with writing email to eml file, saving only pdf and png attachments, moving mails to given target folder
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --credentials 1 --allowedFileExt pdf,png --inputDir "C:\my-path-to-input-folder\input-test\with spaces" --saveToFile 1 --mailTargetFolder "INBOX/Processed"

REM example without writing email to eml file, saving only pdf attachments, moving mails to given target folder and process only emails with attachment
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --credentials 1 --allowedFileExt pdf --inputDir "C:\my-path-to-input-folder\input-test\with spaces" --saveToFile 0 --mailTargetFolder "INBOX/Processed" --attachmentsRequired 1

REM example: only unread mails, mark processed ones as read (no moving/deleting)
C:\mypath-to-php\php-8.2.36\php.exe -c C:\mypath-to-php\php-8.2.36\php.ini C:\mypath-to-fetch-mail\fetch-mail\bin\fetch-mail --credentials 1 --unseen --allowedFileExt pdf --inputDir "C:\my-path-to-input-folder\input-test"
