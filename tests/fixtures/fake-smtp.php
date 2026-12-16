<?php
// Minimal SMTP server for tests: one session, AUTH PLAIN, records the transcript to a file.
// Usage: php fake-smtp.php <port-file> <transcript-file> [reject-auth]
declare(strict_types=1);

[$_, $portFile, $outFile] = $argv;
$rejectAuth = ($argv[3] ?? '') === 'reject-auth';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
file_put_contents($portFile, (string)parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT));
$conn = @stream_socket_accept($server, 20);
if ($conn === false) {
    exit(1);
}
$log = '';
$say = function (string $line) use ($conn): void {
    fwrite($conn, $line . "\r\n");
};
$say('220 fake.smtp ESMTP');
$inData = false;
while (($line = fgets($conn)) !== false) {
    $log .= $line;
    if ($inData) {
        if (rtrim($line, "\r\n") === '.') {
            $inData = false;
            $say('250 OK queued');
        }
        continue;
    }
    $cmd = strtoupper(substr(trim($line), 0, 4));
    switch ($cmd) {
        case 'EHLO':
            fwrite($conn, "250-fake.smtp\r\n250-AUTH PLAIN\r\n250 8BITMIME\r\n");
            break;
        case 'HELO':
            $say('250 fake.smtp');
            break;
        case 'AUTH':
            if (count(preg_split('/\s+/', trim($line))) < 3) {
                $say('334 '); // ask for the credentials on the next line
                $log .= (string)fgets($conn);
            }
            $say($rejectAuth ? '535 5.7.8 Authentication credentials invalid' : '235 2.7.0 Authentication successful');
            break;
        case 'MAIL':
        case 'RCPT':
        case 'RSET':
        case 'NOOP':
            $say('250 OK');
            break;
        case 'DATA':
            $inData = true;
            $say('354 End data with <CR><LF>.<CR><LF>');
            break;
        case 'QUIT':
            $say('221 Bye');
            file_put_contents($outFile, $log);
            exit(0);
        default:
            $say('502 Command not implemented');
    }
}
file_put_contents($outFile, $log);
