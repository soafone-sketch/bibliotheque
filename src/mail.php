<?php
declare(strict_types=1);

/**
 * Envoi d'e-mails par SMTP (STARTTLS, SSL ou sans chiffrement), sans dépendance.
 * Si SMTP_HOST est vide, le message est écrit dans data/mail.log et la fonction renvoie false.
 */
function mail_last_error(?string $set = null): string { static $e = ''; if ($set !== null) $e = $set; return $e; }

function send_mail(string $to, string $subject, string $text, string $html = ''): bool {
    mail_last_error('');
    $host = env('SMTP_HOST');
    $fromAddr = env('MAIL_FROM', env('SMTP_USER', 'no-reply@localhost'));
    $fromName = env('MAIL_FROM_NAME', APP_NAME);

    $boundary = 'b' . bin2hex(random_bytes(8));
    $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: =?UTF-8?B?' . base64_encode($fromName) . "?= <$fromAddr>",
        "To: <$to>",
        "Subject: $encSubject",
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (parse_url(APP_URL, PHP_URL_HOST) ?: 'localhost') . '>',
        'MIME-Version: 1.0',
    ];
    if ($html !== '') {
        $headers[] = "Content-Type: multipart/alternative; boundary=\"$boundary\"";
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html)) . "--$boundary--\r\n";
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body = chunk_split(base64_encode($text));
    }
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;

    if ($host === '') {
        @file_put_contents(DATA_DIR . '/mail.log', '[' . date('c') . "] (SMTP non configuré) À: $to — $subject\n$text\n\n", FILE_APPEND);
        mail_last_error("l'envoi d'e-mails n'est pas configuré (SMTP_HOST vide)");
        return false;
    }
    $pass = env('SMTP_PASS');
    if (preg_match('/(^|\.)(gmail|googlemail)\.com$/i', $host)) $pass = str_replace(' ', '', $pass); // mot de passe d'application Google : espaces facultatifs
    try {
        smtp_send($host, (int)env('SMTP_PORT', '587'), strtolower(env('SMTP_SECURE', 'tls')), env('SMTP_USER'), $pass, $fromAddr, $to, $message);
        return true;
    } catch (Throwable $e) {
        mail_last_error($e->getMessage());
        @file_put_contents(DATA_DIR . '/mail.log', '[' . date('c') . "] ÉCHEC envoi à $to : " . $e->getMessage() . "\n", FILE_APPEND);
        return false;
    }
}

function smtp_send(string $host, int $port, string $secure, string $user, string $pass, string $from, string $to, string $message): void {
    $ctx = stream_context_create(['ssl' => ['verify_peer' => env('SMTP_VERIFY', '1') === '1', 'verify_peer_name' => env('SMTP_VERIFY', '1') === '1']]);
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port";
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("connexion à $host:$port impossible ($errstr)");
    stream_set_timeout($fp, 20);

    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
        return $out;
    };
    $cmd = function (string $c, array $ok) use ($fp, $read): string {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('SMTP: ' . trim($r ?: 'pas de réponse') . ' (après ' . (str_starts_with($c, 'AUTH') || $c === '' ? 'connexion/auth' : strtok($c, ' ')) . ')');
        return $r;
    };
    $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
    $cmd('', [220]);
    $caps = $cmd($ehlo, [250]);
    if ($secure === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('échec STARTTLS');
        $caps = $cmd($ehlo, [250]);
    }
    if ($user !== '') {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($user), [334]);
        fwrite($fp, base64_encode($pass) . "\r\n");
        $r = $read();
        if ((int)substr($r, 0, 3) !== 235) throw new RuntimeException('SMTP: identifiants refusés (' . trim($r) . ')');
    }
    $cmd("MAIL FROM:<$from>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    $cmd('DATA', [354]);
    $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $message));
    $cmd($data . "\r\n.", [250]);
    $cmd('QUIT', [221]);
    fclose($fp);
}

/* gabarit des e-mails de l'application */
function mail_link(string $to, string $subject, string $intro, string $button, string $url, string $outro): bool {
    $text = "$intro\n\n$button : $url\n\n$outro\n\n— " . APP_NAME;
    $html = '<div style="font-family:Georgia,serif;max-width:520px;margin:auto;padding:24px;color:#1f1d1a">'
        . '<h2 style="font-weight:600;margin:0 0 16px">' . e(APP_NAME) . '</h2>'
        . '<p style="font:16px/1.55 Georgia,serif">' . nl2br(e($intro)) . '</p>'
        . '<p style="margin:28px 0"><a href="' . e($url) . '" style="background:#1f1d1a;color:#fbfaf7;padding:12px 22px;border-radius:999px;text-decoration:none;font:500 15px sans-serif">' . e($button) . '</a></p>'
        . '<p style="font:13px/1.5 sans-serif;color:#77726a">' . nl2br(e($outro)) . '<br><br>Si le bouton ne marche pas, copiez ce lien :<br><a href="' . e($url) . '" style="color:#b4532a;word-break:break-all">' . e($url) . '</a></p></div>';
    return send_mail($to, $subject, $text, $html);
}
