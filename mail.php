<?php
// ================================================================
//  Mail &mdash; SMTP sender + compact email templates
// ================================================================

function sendMail(string $to, string $toName, string $subject, string $html): bool {
    $log = [];
    $log[] = date('[Y-m-d H:i:s]')." TO=$to SUB=$subject";

    try {
        // 1. Connect
        $sock = @stream_socket_client('tcp://'.SMTP_HOST.':'.SMTP_PORT, $errno, $errstr, 20);
        if (!$sock) {
            error_log("[Mail] CONNECT FAILED: ".SMTP_HOST.":".SMTP_PORT." &mdash; $errstr ($errno)");
            return false;
        }
        stream_set_timeout($sock, 20);

        // Read a full multi-line SMTP response
        $read = function() use ($sock, &$log): string {
            $out = '';
            while (!feof($sock)) {
                $line = fgets($sock, 1024);
                if ($line === false) break;
                $out .= $line;
                $log[] = 'S: '.rtrim($line);
                if (strlen($line) >= 4 && $line[3] === ' ') break;
            }
            return $out;
        };

        // Send a command
        $send = function(string $cmd) use ($sock, &$log) {
            $safe = (stripos($cmd, 'AUTH') !== false) ? 'C: AUTH LOGIN' : 'C: '.$cmd;
            $log[] = $safe;
            fwrite($sock, $cmd."\r\n");
        };

        // Check code
        $ok = fn(string $r, string $c): bool => strpos($r, $c) === 0;

        // 2. Greeting
        $r = $read();
        if (!$ok($r, '220')) { error_log("[Mail] BAD GREETING | ".implode(' | ',$log)); fclose($sock); return false; }

        // 3. EHLO
        $domain = defined('APP_URL') ? (parse_url(APP_URL, PHP_URL_HOST) ?: 'localhost') : 'localhost';
        $send("EHLO $domain");
        $r = $read();
        if (!$ok($r, '250')) { error_log("[Mail] EHLO FAILED | ".implode(' | ',$log)); fclose($sock); return false; }

        // 4. STARTTLS
        $send('STARTTLS');
        $r = $read();
        if (!$ok($r, '220')) { error_log("[Mail] STARTTLS FAILED | ".implode(' | ',$log)); fclose($sock); return false; }

        $tls = @stream_socket_enable_crypto($sock, true,
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLS_CLIENT
        );
        if (!$tls) { error_log("[Mail] TLS HANDSHAKE FAILED | ".implode(' | ',$log)); fclose($sock); return false; }
        $log[] = 'TLS: negotiated';

        // 5. EHLO after TLS
        $send("EHLO $domain");
        $r = $read();
        if (!$ok($r, '250')) { error_log("[Mail] EHLO(2) FAILED | ".implode(' | ',$log)); fclose($sock); return false; }

        // 6. AUTH LOGIN
        $send('AUTH LOGIN');
        $r = $read();
        if (!$ok($r, '334')) { error_log("[Mail] AUTH LOGIN REJECTED | ".implode(' | ',$log)); fclose($sock); return false; }

        fwrite($sock, base64_encode(SMTP_USER)."\r\n");
        $log[] = 'C: [username b64]';
        $r = $read();
        if (!$ok($r, '334')) { error_log("[Mail] AUTH USERNAME REJECTED | ".implode(' | ',$log)); fclose($sock); return false; }

        fwrite($sock, base64_encode(SMTP_PASS)."\r\n");
        $log[] = 'C: [password b64]';
        $r = $read();
        if (!$ok($r, '235')) {
            error_log("[Mail] AUTH FAILED (wrong password / app-password required?) | ".implode(' | ',$log));
            fclose($sock); return false;
        }
        $log[] = 'AUTH: OK';

        // 7. Envelope
        $send('MAIL FROM:<'.SMTP_FROM.'>');
        $r = $read();
        if (!$ok($r, '250')) { error_log("[Mail] MAIL FROM REJECTED | ".implode(' | ',$log)); fclose($sock); return false; }

        $send('RCPT TO:<'.$to.'>');
        $r = $read();
        if (!$ok($r, '250')) { error_log("[Mail] RCPT TO REJECTED for $to | ".implode(' | ',$log)); fclose($sock); return false; }

        // 8. DATA
        $send('DATA');
        $r = $read();
        if (!$ok($r, '354')) { error_log("[Mail] DATA REJECTED | ".implode(' | ',$log)); fclose($sock); return false; }

        // 9. Build message
        $b   = 'joma_'.md5(uniqid('',true));
        $mid = '<'.uniqid('joma.',true).'@'.$domain.'>';
        $plain = strip_tags(preg_replace('#<br\s*/?>#i', "\n", $html));

        $msg = "Message-ID: $mid\r\n"
             . "Date: ".date('r')."\r\n"
             . "From: ".SMTP_NAME." <".SMTP_FROM.">\r\n"
             . "To: $toName <$to>\r\n"
             . "Subject: =?UTF-8?B?".base64_encode($subject)."?=\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: multipart/alternative; boundary=\"$b\"\r\n"
             . "X-Mailer: JomashoApp/1.0\r\n\r\n"
             . "--$b\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($plain))."\r\n"
             . "--$b\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($html))."\r\n"
             . "--$b--";

        fwrite($sock, $msg."\r\n.\r\n");
        $log[] = 'C: [message '.strlen($msg).' bytes]';

        $r = $read();
        if (!$ok($r, '250')) { error_log("[Mail] MESSAGE REJECTED | ".implode(' | ',$log)); fclose($sock); return false; }

        // 10. QUIT
        $send('QUIT');
        $read();
        fclose($sock);

        error_log("[Mail] OK | ".implode(' | ',$log));
        return true;

    } catch (Throwable $ex) {
        error_log("[Mail] EXCEPTION: ".$ex->getMessage()." @ ".$ex->getFile().":".$ex->getLine()." | ".implode(' | ',$log));
        return false;
    }
}

// ?? Compact template builder ??????????????????????????????????

function mail_build(string $accent, string $icon, string $title, string $rows_html, ?string $note, string $btn_url, string $btn_label): string {
    $app  = defined('APP_NAME') ? APP_NAME : 'Jomashop';
    $url  = defined('APP_URL')  ? APP_URL  : '';
    $year = date('Y');
    $note_block = $note ? '<div style="background:#f5f5f5;border-left:3px solid '.$accent.';padding:10px 14px;margin:12px 0;font-size:13px;color:#444;border-radius:0 6px 6px 0;line-height:1.5">'.nl2br(h($note)).'</div>' : '';

    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#f2f4f7;font-family:Arial,Helvetica,sans-serif;color:#1a1d2e}</style>
</head><body>
<div style="background:#f2f4f7;padding:28px 16px">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08)">

  <!-- Header -->
  <div style="background:'.$accent.';padding:18px 24px;display:flex;align-items:center;gap:10px">
    <span style="font-size:20px;line-height:1">'.$icon.'</span>
    <div>
      <div style="font-size:10px;font-weight:700;color:rgba(255,255,255,.65);text-transform:uppercase;letter-spacing:.8px">'.$app.'</div>
      <div style="font-size:16px;font-weight:700;color:#fff;line-height:1.2;margin-top:2px">'.$title.'</div>
    </div>
  </div>

  <!-- Details table -->
  <table style="width:100%;border-collapse:collapse;border-top:none">'.$rows_html.'</table>

  '.$note_block.'

  <!-- CTA -->
  <div style="padding:16px 24px 20px;text-align:center">
    <a href="'.$btn_url.'" style="display:inline-block;padding:10px 28px;background:'.$accent.';color:#fff;border-radius:8px;font-size:13px;font-weight:700;text-decoration:none">'.$btn_label.'</a>
  </div>

  <!-- Footer -->
  <div style="border-top:1px solid #eee;padding:10px 24px;text-align:center;background:#fafafa">
    <p style="font-size:10px;color:#aaa">Automated notification &bull; '.$app.' &bull; &copy;'.$year.'</p>
  </div>

</div>
</div>
</body></html>';
}

function mail_row(string $label, string $value, bool $last = false): string {
    $border = $last ? '' : 'border-bottom:1px solid #f0f0f0;';
    return '<tr>
      <td style="padding:9px 24px 9px 24px;font-size:11px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.4px;width:36%;'.$border.'">'.$label.'</td>
      <td style="padding:9px 24px 9px 8px;font-size:13px;color:#212529;font-weight:500;'.$border.'">'.$value.'</td>
    </tr>';
}

function mail_ticket(string $t): string {
    return '<span style="font-family:monospace;background:#EDF2FF;color:#3B5BDB;padding:2px 7px;border-radius:4px;font-weight:700;font-size:12px">#'.$t.'</span>';
}

function mail_status(string $s): string {
    $map=[
        'pending'     =>['#FFF9DB','#e67700','Pending'],
        'in_progress' =>['#E3F2FD','#1565C0','In Progress'],
        'completed'   =>['#EBFBEE','#2f9e44','Completed'],
        'rejected'    =>['#FFF5F5','#e03131','Rejected'],
        'cancelled'   =>['#F1F3F5','#868E96','Cancelled'],
    ];
    [$bg,$fg,$lbl]=$map[$s]??['#EEE','#666',ucfirst($s)];
    return '<span style="background:'.$bg.';color:'.$fg.';padding:2px 8px;border-radius:20px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px">'.$lbl.'</span>';
}

// ?? 1. New Request &rarr; Admins + Member confirmation ????????????
function notifyNewRequest(array $req, array $member): void {
    $type   = $req['type']==='get_item' ? '[Get Item] Get Item' : '[Fill Order] Fill Order';
    $ticket = h($req['ticket_number']);

    $rows = mail_row('Ticket',    mail_ticket($ticket))
          . mail_row('Type',      $type)
          . mail_row('Item',      '<strong>'.h($req['item_name']).'</strong>')
          . ($req['order_number']    ? mail_row('Order #',    h($req['order_number'])) : '')
          . ($req['estimated_price'] ? mail_row('Est. Price', h($req['estimated_price'])) : '')
          . ($req['zendesk_id']      ? mail_row('Zendesk',    h($req['zendesk_id'])) : '')
          . ($req['customer_name']   ? mail_row('Customer',   h($req['customer_name']), true) : '');

    // ?? A. Notify admins ??????????????????????????????????????
    $admins = rows("SELECT full_name,email FROM users WHERE (role='admin' OR role='superadmin') AND can_manage_requests=1 AND is_active=1");
    if ($admins) {
        $adminRows = mail_row('From', '<strong>'.h($member['full_name']).'</strong> @'.h($member['username'] ?? ''))
                   . $rows;
        $adminHtml = mail_build('#3B5BDB','?','New Request Submitted', $adminRows, $req['notes']??null,
                        APP_URL.'/admin/requests.php', 'Review Request &rarr;');
        $adminSubj = "[New Request] #{$ticket} &mdash; ".h($req['item_name']);
        foreach ($admins as $a) sendMail($a['email'], $a['full_name'], $adminSubj, $adminHtml);
    }

    // ?? B. Confirmation to the member who submitted ???????????
    $memberRows = mail_row('Ticket',  mail_ticket($ticket))
                . mail_row('Status',  mail_status('pending'))
                . $rows;
    $memberHtml = mail_build('#3B5BDB','[OK]','Request Received!', $memberRows,
                    "Your request has been submitted and is now pending review. We'll notify you when the status changes.",
                    APP_URL.'/member/?tab=requests', 'View My Requests &rarr;');
    $memberSubj = "[Request Received] #{$ticket} &mdash; ".h($req['item_name']);
    sendMail($member['email'], $member['full_name'], $memberSubj, $memberHtml);
}

// ?? 2. Status Change &rarr; Member (only on COMPLETED) ????????????
function notifyStatusChange(array $req, array $adminUser, string $oldStatus, string $newStatus, ?string $response=null): void {
    // Only send email when request is completed
    if ($newStatus !== 'completed') return;

    $member = row("SELECT full_name,email FROM users WHERE id=?", [$req['user_id']]);
    if (!$member) return;

    $ticket  = h($req['ticket_number']);
    $subject = "[OK] Request #{$ticket} Completed &mdash; ".h($req['item_name']);
    $reqUrl  = APP_URL.'/member/?tab=history&open='.(int)$req['id'];
    $app     = defined('APP_NAME') ? APP_NAME : 'Jomashop';
    $year    = date('Y');

    // ?? Build full-detail completed email ?????????????????????
    // Collect all available fields
    $typeLabel = $req['type']==='get_item' ? '[Get Item] Get Item' : '[Fill Order] Fill Order';

    $detailRows = mail_row('Ticket',  mail_ticket($ticket))
                . mail_row('Type',    $typeLabel)
                . mail_row('Status',  mail_status('completed'))
                . mail_row('Item',    '<strong>'.h($req['item_name']).'</strong>');

    if (!empty($req['order_number']))    $detailRows .= mail_row('Order #',   h($req['order_number']));
    if (!empty($req['estimated_price'])) $detailRows .= mail_row('Est. Price',h($req['estimated_price']));
    if (!empty($req['zendesk_id']))      $detailRows .= mail_row('Zendesk',   h($req['zendesk_id']));
    if (!empty($req['customer_name']))   $detailRows .= mail_row('Customer',  h($req['customer_name']));
    if (!empty($req['item_url']))        $detailRows .= mail_row('Link',      '<a href="'.h($req['item_url']).'" style="color:#3B5BDB">'.h($req['item_url']).'</a>');
    if (!empty($req['notes']))           $detailRows .= mail_row('Notes',     '<em>'.nl2br(h($req['notes'])).'</em>');
    $detailRows .= mail_row('Completed by', h($adminUser['full_name']), true);

    // Admin response block
    $responseBlock = '';
    if ($response) {
        $responseBlock = '<div style="background:#EBFBEE;border-left:4px solid #2f9e44;border-radius:0 8px 8px 0;
            padding:12px 16px;margin:4px 0 8px;font-size:13px;color:#1a3a1a;line-height:1.6">
            <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;
                color:#2f9e44;margin-bottom:6px">[Note] Admin Response</div>
            '.nl2br(h($response)).'
        </div>';
    }

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#f2f4f7;font-family:Arial,Helvetica,sans-serif;color:#1a1d2e}</style>
</head><body>
<div style="background:#f2f4f7;padding:28px 16px">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08)">

  <!-- Header -->
  <div style="background:#2f9e44;padding:20px 24px">
    <div style="font-size:10px;font-weight:700;color:rgba(255,255,255,.65);text-transform:uppercase;letter-spacing:.8px;margin-bottom:4px">'.$app.' &middot; Request Completed</div>
    <div style="font-size:22px;font-weight:800;color:#fff;line-height:1.2">[OK] Your request is done!</div>
    <div style="font-size:13px;color:rgba(255,255,255,.8);margin-top:5px">All details are below &mdash; no need to log in unless you have questions.</div>
  </div>

  <!-- Details table -->
  <table style="width:100%;border-collapse:collapse">'.$detailRows.'</table>

  '.$responseBlock.'

  <!-- CTA button -->
  <div style="padding:16px 24px;text-align:center;border-top:1px solid #f0f0f0">
    <a href="'.h($reqUrl).'" style="display:inline-block;padding:12px 28px;background:#2f9e44;color:#fff;
       border-radius:8px;font-size:14px;font-weight:700;text-decoration:none;letter-spacing:.2px">
      Open Request in App &rarr;
    </a>
    <div style="font-size:11px;color:#adb5bd;margin-top:8px">
      Only works if you\'re already logged in &nbsp;&middot;&nbsp;
      <a href="'.h(APP_URL).'/login.php" style="color:#3B5BDB">Sign in</a>
    </div>
  </div>

  <!-- Footer -->
  <div style="border-top:1px solid #eee;padding:10px 24px;text-align:center;background:#fafafa">
    <p style="font-size:10px;color:#aaa">'.$app.' Request System &bull; &copy;'.$year.'<br>
    This email was sent because your request #'.$ticket.' was completed.</p>
  </div>
</div>
</div>
</body></html>';

    $r = sendMail($member['email'], $member['full_name'], $subject, $html);
    error_log('[Welcome] to=' . $member['email'] . ' sent=' . ($r?'yes':'no'));
    return $r;
}

// ?? 3. New Comment ????????????????????????????????????????????
function notifyNewComment(array $req, array $author, string $message): void {
    $isAdmin = in_array($author['role'], ['superadmin','admin']);
    $ticket  = h($req['ticket_number']);
    $subject = "[Request #{$ticket}] New Comment";

    $rows = mail_row('Ticket', mail_ticket($ticket))
          . mail_row('Item',   h($req['item_name']))
          . mail_row('From',   h($author['full_name']).($isAdmin?' <span style="background:#F3F0FF;color:#7950F2;font-size:10px;padding:1px 5px;border-radius:3px;font-weight:700">ADMIN</span>':''), true);

    if ($isAdmin) {
        $member = row("SELECT full_name,email FROM users WHERE id=?", [$req['user_id']]);
        if (!$member) return;
        $html = mail_build('#7950F2','[Comment]','New Comment on Your Request', $rows, $message, APP_URL.'/member/', 'View & Reply &rarr;');
        sendMail($member['email'], $member['full_name'], $subject, $html);
    } else {
        $admins = rows("SELECT full_name,email FROM users WHERE (role='admin' OR role='superadmin') AND can_manage_requests=1 AND is_active=1");
        if (!$admins) return;
        $html = mail_build('#7950F2','[Comment]','New Comment on a Request', $rows, $message, APP_URL.'/admin/requests.php?id='.(int)$req['id'], 'View & Reply &rarr;');
        foreach ($admins as $a) sendMail($a['email'], $a['full_name'], $subject, $html);
    }
}

// ?? 4. 48h Inactivity Reminder &rarr; Admins ??????????????????????
function notifyReminder(array $stale): void {
    $admins = rows("SELECT full_name,email FROM users WHERE (role='admin' OR role='superadmin') AND can_manage_requests=1 AND is_active=1");
    if (!$admins) return;

    $n    = count($stale);
    $hrs  = REMINDER_HOURS;
    $subj = "[Reminder] {$n} Request".($n>1?'s':'')." Need Attention ({$hrs}h+)";

    // Build a mini table of stale requests
    $tbl = '<table style="width:100%;border-collapse:collapse;margin:12px 0;font-size:12px">'
         . '<tr style="background:#f8f9fa"><td style="padding:7px 12px;font-weight:700;color:#666;font-size:10px;text-transform:uppercase">Ticket</td><td style="padding:7px 12px;font-weight:700;color:#666;font-size:10px;text-transform:uppercase">Member</td><td style="padding:7px 12px;font-weight:700;color:#666;font-size:10px;text-transform:uppercase">Item</td><td style="padding:7px 12px;font-weight:700;color:#666;font-size:10px;text-transform:uppercase">Idle</td></tr>';
    foreach ($stale as $r) {
        $idle  = max(1, round((time()-strtotime($r['last_activity']))/3600));
        $color = $idle >= 72 ? '#e03131' : '#e67700';
        $tbl  .= '<tr style="border-top:1px solid #f0f0f0">'
               . '<td style="padding:7px 12px"><span style="font-family:monospace;background:#EDF2FF;color:#3B5BDB;padding:2px 6px;border-radius:4px;font-weight:700;font-size:11px">#'.h($r['ticket_number']).'</span></td>'
               . '<td style="padding:7px 12px;color:#495057">'.h($r['member']).'</td>'
               . '<td style="padding:7px 12px;color:#495057">'.h(mb_strimwidth($r['item_name'],0,35,'...')).'</td>'
               . '<td style="padding:7px 12px;font-weight:700;color:'.$color.'">'.$idle.'h</td>'
               . '</tr>';
    }
    $tbl .= '</table>';

    // Use mail_build but inject the table as the note
    $rows = mail_row('Requests', '<strong>'.$n.'</strong> pending without response', false)
          . mail_row('Threshold', $hrs.' hours', true);

    $app    = defined('APP_NAME') ? APP_NAME : 'Jomashop';
    $appUrl = defined('APP_URL')  ? APP_URL  : '';
    $year   = date('Y');
    $accent = '#e67700';

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">
<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#f2f4f7;font-family:Arial,Helvetica,sans-serif}</style>
</head><body>
<div style="background:#f2f4f7;padding:28px 16px">
<div style="max-width:540px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08)">
  <div style="background:#e67700;padding:18px 24px;display:flex;align-items:center;gap:10px">
    <span style="font-size:20px">[Reminder]</span>
    <div>
      <div style="font-size:10px;font-weight:700;color:rgba(255,255,255,.65);text-transform:uppercase;letter-spacing:.8px">'.$app.'</div>
      <div style="font-size:16px;font-weight:700;color:#fff;line-height:1.2;margin-top:2px">'.$n.' Request'.($n>1?'s':'').' Need Attention</div>
    </div>
  </div>
  <div style="padding:14px 24px 4px;font-size:13px;color:#555">These requests have had no activity for <strong>'.$hrs.'+ hours</strong>:</div>
  '.$tbl.'
  <div style="padding:12px 24px 20px;text-align:center">
    <a href="'.$appUrl.'/admin/requests.php?status=pending" style="display:inline-block;padding:10px 28px;background:#e67700;color:#fff;border-radius:8px;font-size:13px;font-weight:700;text-decoration:none">Review Pending Requests &rarr;</a>
  </div>
  <div style="border-top:1px solid #eee;padding:10px 24px;text-align:center;background:#fafafa">
    <p style="font-size:10px;color:#aaa">Automated reminder &bull; '.$app.' &bull; &copy;'.$year.'</p>
  </div>
</div>
</div>
</body></html>';

    foreach ($admins as $a) sendMail($a['email'], $a['full_name'], $subj, $html);
}

// ?? 5. Welcome Email &rarr; New Member ????????????????????????????
function notifyWelcome(array $member, string $plainPassword): bool {
    $app    = defined('APP_NAME') ? APP_NAME : 'Jomashop';
    $url    = defined('APP_URL')  ? APP_URL  : '';
    $year   = date('Y');
    $accent = '#3B5BDB';

    $subject = "Welcome to {$app} &mdash; Your Account Details";

    $rows = mail_row('Full Name', '<strong>'.h($member['full_name']).'</strong>')
          . mail_row('Username',  '<span style="font-family:monospace;font-size:14px;font-weight:700;color:#3B5BDB">'.h($member['username']).'</span>')
          . mail_row('Email',     h($member['email']))
          . mail_row('Password',  '<span style="font-family:monospace;font-size:15px;font-weight:700;letter-spacing:1px;background:#FFF9DB;color:#e67700;padding:2px 8px;border-radius:4px">'.h($plainPassword).'</span>', true);

    $note = "You've been added to the {$app} team. Use the credentials above to sign in for the first time. We strongly recommend changing your password immediately after logging in.";

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#f2f4f7;font-family:Arial,Helvetica,sans-serif;color:#1a1d2e}</style>
</head><body>
<div style="background:#f2f4f7;padding:28px 16px">
<div style="max-width:520px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,.08)">

  <!-- Header -->
  <div style="background:linear-gradient(135deg,#3B5BDB,#5c4ac7);padding:22px 24px">
    <div style="font-size:10px;font-weight:700;color:rgba(255,255,255,.65);text-transform:uppercase;letter-spacing:.8px;margin-bottom:4px">'.$app.'</div>
    <div style="font-size:22px;font-weight:800;color:#fff;line-height:1.2">Welcome aboard! </div>
    <div style="font-size:13px;color:rgba(255,255,255,.75);margin-top:5px">Your account is ready. Here are your login details.</div>
  </div>

  <!-- Credentials table -->
  <table style="width:100%;border-collapse:collapse">'.$rows.'</table>

  <!-- Warning box -->
  <div style="margin:0 24px 4px;padding:12px 14px;background:#FFF9DB;border:1px solid #ffe066;border-radius:8px;font-size:12px;color:#7a4f00;line-height:1.5">
    <strong>[!] Important:</strong> This password was set by an administrator. Please change it after your first login using <em>My Profile &rarr; Change Password</em>.
  </div>

  <!-- Steps -->
  <div style="padding:16px 24px">
    <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#868e96;margin-bottom:10px">How to get started</div>
    <div style="display:flex;flex-direction:column;gap:8px">
      <div style="display:flex;align-items:flex-start;gap:10px">
        <div style="width:22px;height:22px;border-radius:50%;background:#3B5BDB;color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0">1</div>
        <div style="font-size:13px;color:#495057;line-height:1.4">Visit <a href="'.$url.'" style="color:#3B5BDB;font-weight:600">'.$url.'</a> and click Sign In</div>
      </div>
      <div style="display:flex;align-items:flex-start;gap:10px">
        <div style="width:22px;height:22px;border-radius:50%;background:#3B5BDB;color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0">2</div>
        <div style="font-size:13px;color:#495057;line-height:1.4">Enter your <strong>username</strong> and the <strong>password</strong> shown above</div>
      </div>
      <div style="display:flex;align-items:flex-start;gap:10px">
        <div style="width:22px;height:22px;border-radius:50%;background:#3B5BDB;color:#fff;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0">3</div>
        <div style="font-size:13px;color:#495057;line-height:1.4">Go to <strong>Profile &rarr; Change Password</strong> to set your own password</div>
      </div>
    </div>
  </div>

  <!-- CTA -->
  <div style="padding:4px 24px 20px;text-align:center">
    <a href="'.$url.'" style="display:inline-block;padding:12px 32px;background:#3B5BDB;color:#fff;border-radius:8px;font-size:14px;font-weight:700;text-decoration:none;letter-spacing:.2px">Sign In Now &rarr;</a>
  </div>

  <!-- Footer -->
  <div style="border-top:1px solid #eee;padding:10px 24px;text-align:center;background:#fafafa">
    <p style="font-size:10px;color:#aaa">This is an automated message from '.$app.' &bull; &copy;'.$year.'<br>If you received this by mistake, please ignore it.</p>
  </div>

</div>
</div>
</body></html>';

    $r = sendMail($member['email'], $member['full_name'], $subject, $html);
    error_log('[Welcome] to=' . $member['email'] . ' sent=' . ($r?'yes':'no'));
    return $r;
}
