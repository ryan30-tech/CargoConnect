<?php
// ─────────────────────────────────────────────
//  CargoConnect – mailer.php
//  Central email dispatcher.
//
//  HOW TO CONFIGURE
//  ─────────────────
//  Set the constants below (or override via environment variables for production).
//
//  Option A – SMTP (Gmail / Zoho / Mailgun / SendGrid etc.)
//    CC_MAIL_DRIVER=smtp
//    CC_SMTP_HOST, CC_SMTP_PORT, CC_SMTP_USER, CC_SMTP_PASS, CC_SMTP_SECURE (tls|ssl)
//
//  Option B – PHP mail() fallback (works on most shared hosts with no extra libs)
//    CC_MAIL_DRIVER=mail
//
//  DEPENDENCIES (SMTP only)
//  ─────────────────────────
//    composer require phpmailer/phpmailer
//  or drop PHPMailer's src/ folder next to this file and adjust the require below.
// ─────────────────────────────────────────────

// ── Config (override with environment variables in production) ─────────────
define('CC_MAIL_DRIVER',    getenv('CC_MAIL_DRIVER')    ?: 'smtp');   // 'smtp' or 'mail'
define('CC_SMTP_HOST',      getenv('CC_SMTP_HOST')      ?: 'smtp.gmail.com');
define('CC_SMTP_PORT',      getenv('CC_SMTP_PORT')      ?: 587);
define('CC_SMTP_SECURE',    getenv('CC_SMTP_SECURE')    ?: 'tls');    // 'tls' or 'ssl'
define('CC_SMTP_USER',      getenv('CC_SMTP_USER')      ?: 'peaceamani880@gmail.com');
define('CC_SMTP_PASS',      getenv('CC_SMTP_PASS')      ?: 'zygufjthkeighdyc');
define('CC_MAIL_FROM_ADDR', getenv('CC_MAIL_FROM_ADDR') ?: 'noreply@cargoconnect.co.ke');
define('CC_MAIL_FROM_NAME', getenv('CC_MAIL_FROM_NAME') ?: 'CargoConnect');
define('CC_APP_URL',        getenv('CC_APP_URL')        ?: 'http://localhost/cargoconnect');

/**
 * Send an HTML email.
 *
 * @param string      $to      Recipient email address
 * @param string      $toName  Recipient display name
 * @param string      $subject Email subject line
 * @param string      $html    Full HTML body (use cc_render_template() below)
 * @return bool                true on success, false on failure
 */
function cc_send_email(string $to, string $toName, string $subject, string $html): bool
{
    // Strip tags to produce a plain-text fallback.
    $plain = wordwrap(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $html)), 76, "\n", false);

    if (CC_MAIL_DRIVER === 'smtp') {
        return _cc_send_smtp($to, $toName, $subject, $html, $plain);
    }

    // Fallback: native mail()
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: " . CC_MAIL_FROM_NAME . " <" . CC_MAIL_FROM_ADDR . ">\r\n";
    $headers .= "Reply-To: " . CC_MAIL_FROM_ADDR . "\r\n";
    $headers .= "X-Mailer: CargoConnect\r\n";

    return @mail($to, $subject, $html, $headers);
}

/**
 * Send via PHPMailer (SMTP).
 * Requires: composer require phpmailer/phpmailer
 */
function _cc_send_smtp(string $to, string $toName, string $subject, string $html, string $plain): bool
{
    // Try Composer autoload first, then a local src/ drop-in.
    $autoload = __DIR__ . '/vendor/autoload.php';
    $srcFile  = __DIR__ . '/PHPMailer/src/PHPMailer.php';

    if (file_exists($autoload)) {
        require_once $autoload;
    } elseif (file_exists($srcFile)) {
        require_once $srcFile;
        require_once __DIR__ . '/PHPMailer/src/SMTP.php';
        require_once __DIR__ . '/PHPMailer/src/Exception.php';
    } else {
        // PHPMailer not installed — fall back to mail().
        error_log('[CargoConnect] PHPMailer not found; falling back to mail()');
        $headers  = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: " . CC_MAIL_FROM_NAME . " <" . CC_MAIL_FROM_ADDR . ">\r\n";
        return @mail($to, $subject, $html, $headers);
    }

    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = CC_SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = CC_SMTP_USER;
        $mail->Password   = CC_SMTP_PASS;
        $mail->SMTPSecure = CC_SMTP_SECURE === 'ssl'
            ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = (int)CC_SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(CC_MAIL_FROM_ADDR, CC_MAIL_FROM_NAME);
        $mail->addAddress($to, $toName);
        $mail->addReplyTo(CC_MAIL_FROM_ADDR, CC_MAIL_FROM_NAME);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $plain;

        $mail->send();
        return true;
    } catch (\Exception $e) {
        error_log('[CargoConnect] Mailer error: ' . $e->getMessage());
        return false;
    }
}

// ─────────────────────────────────────────────
//  Template helpers
// ─────────────────────────────────────────────

/**
 * Wrap content in the shared branded email shell.
 *
 * @param string $bodyContent  Inner HTML — use cc_row() / cc_divider() helpers below
 * @param string $preheader    Short preview text shown in email clients before opening
 */
function cc_email_shell(string $bodyContent, string $preheader = ''): string
{
    $year = date('Y');
    $appUrl = CC_APP_URL;
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<meta http-equiv="X-UA-Compatible" content="IE=edge"/>
<title>CargoConnect</title>
<!--[if mso]>
<noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript>
<![endif]-->
<style>
  body,table,td,a{-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}
  body{margin:0;padding:0;background:#fff8f0;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif}
  img{border:0;height:auto;line-height:100%;outline:none;text-decoration:none}
  table{border-collapse:collapse!important}
  .mobile-full{width:100%!important}
  @media only screen and (max-width:600px){
    .email-container{width:100%!important;margin:0!important}
    .mobile-pad{padding:24px 16px!important}
    .mobile-stack{display:block!important;width:100%!important}
    .hide-mobile{display:none!important}
  }
</style>
</head>
<body style="margin:0;padding:0;background:#fff8f0;">
<!-- Preheader (hidden) -->
<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">{$preheader}&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#fff8f0;">
<tr><td align="center" style="padding:32px 16px;">

  <!-- Email container -->
  <table class="email-container" role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"
         style="max-width:600px;background:#ffffff;border-radius:20px;border:1.5px solid #fde3c2;overflow:hidden;">

    <!-- Header -->
    <tr>
      <td style="background:#f97316;padding:24px 32px;text-align:left;">
        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
          <tr>
            <td style="vertical-align:middle;padding-right:12px;">
              <div style="width:44px;height:44px;background:rgba(255,255,255,0.25);border-radius:12px;text-align:center;line-height:44px;font-size:22px;">🚛</div>
            </td>
            <td style="vertical-align:middle;">
              <span style="font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;font-size:22px;font-weight:900;color:#ffffff;letter-spacing:-0.5px;">Cargo<span style="color:rgba(255,255,255,0.75);">Connect</span></span><br>
              <span style="font-size:11px;color:rgba(255,255,255,0.8);letter-spacing:1px;text-transform:uppercase;">Smart goods transport</span>
            </td>
          </tr>
        </table>
      </td>
    </tr>

    <!-- Body -->
    <tr>
      <td class="mobile-pad" style="padding:32px;">
        {$bodyContent}
      </td>
    </tr>

    <!-- Footer -->
    <tr>
      <td style="background:#fff8f0;border-top:1.5px solid #fde3c2;padding:20px 32px;text-align:center;">
        <p style="margin:0 0 6px;font-size:12px;color:#9a6b3a;">
          <a href="{$appUrl}" style="color:#f97316;text-decoration:none;font-weight:600;">Track your shipment</a>
          &nbsp;·&nbsp;
          <a href="{$appUrl}/profile.html" style="color:#9a6b3a;text-decoration:none;">Manage account</a>
        </p>
        <p style="margin:0;font-size:11px;color:#c4a882;">
          &copy; {$year} CargoConnect &mdash; Nairobi, Kenya.<br>
          This is an automated notification. Please do not reply to this email.
        </p>
      </td>
    </tr>

  </table><!-- /email container -->

</td></tr>
</table>
</body>
</html>
HTML;
}

/** Greeting line */
function cc_greeting(string $name): string
{
    $first = explode(' ', trim($name))[0];
    return "<p style='margin:0 0 20px;font-size:16px;color:#1a0f00;'>Hi <strong>{$first}</strong>,</p>";
}

/** Section heading */
function cc_heading(string $text): string
{
    return "<h2 style='margin:0 0 16px;font-size:20px;font-weight:800;color:#1a0f00;letter-spacing:-0.3px;'>{$text}</h2>";
}

/** Body paragraph */
function cc_para(string $text): string
{
    return "<p style='margin:0 0 16px;font-size:14px;color:#6b3f1a;line-height:1.7;'>{$text}</p>";
}

/** Horizontal rule */
function cc_divider(): string
{
    return "<hr style='border:none;border-top:1.5px solid #fde3c2;margin:24px 0;'/>";
}

/** Key–value detail row inside the info box */
function cc_detail_row(string $label, string $value): string
{
    return <<<HTML
<tr>
  <td style="padding:8px 0;border-bottom:1px solid #fde3c2;font-size:12px;color:#9a6b3a;width:40%;vertical-align:top;">{$label}</td>
  <td style="padding:8px 0;border-bottom:1px solid #fde3c2;font-size:13px;color:#1a0f00;font-weight:600;vertical-align:top;">{$value}</td>
</tr>
HTML;
}

/** Info box wrapper containing detail rows */
function cc_info_box(string $rows, string $title = ''): string
{
    $titleHtml = $title
        ? "<p style='margin:0 0 12px;font-size:10px;font-weight:700;color:#f97316;text-transform:uppercase;letter-spacing:1.5px;'>{$title}</p>"
        : '';
    return <<<HTML
<div style="background:#fff8f0;border:1.5px solid #fde3c2;border-radius:14px;padding:16px 20px;margin:0 0 20px;">
  {$titleHtml}
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
    {$rows}
  </table>
</div>
HTML;
}

/** Orange CTA button */
function cc_button(string $label, string $url): string
{
    return <<<HTML
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 20px;">
  <tr>
    <td style="background:#f97316;border-radius:12px;text-align:center;">
      <a href="{$url}" style="display:inline-block;padding:13px 28px;font-size:14px;font-weight:700;color:#ffffff;text-decoration:none;letter-spacing:0.3px;">{$label}</a>
    </td>
  </tr>
</table>
HTML;
}

/** Status badge pill */
function cc_badge(string $text, string $color = '#f97316'): string
{
    return "<span style='display:inline-block;background:{$color};color:#fff;font-size:11px;font-weight:700;padding:4px 12px;border-radius:20px;letter-spacing:0.5px;'>{$text}</span>";
}

/** Star rating display */
function cc_stars(int $score): string
{
    $filled = str_repeat('★', max(0, min(5, $score)));
    $empty  = str_repeat('☆', max(0, 5 - $score));
    return "<span style='color:#f97316;font-size:20px;'>{$filled}</span><span style='color:#fde3c2;font-size:20px;'>{$empty}</span>";
}

/** Reference number pill */
function cc_ref_pill(string $ref): string
{
    return "<div style='display:inline-block;background:#fff3e8;border:1.5px solid #fde3c2;border-radius:8px;padding:6px 16px;font-size:13px;font-weight:700;color:#f97316;margin:8px 0 20px;'>{$ref}</div>";
}

/** Alert / highlight box */
function cc_alert_box(string $text, string $bg = '#fff3e8', string $border = '#fde3c2', string $color = '#c2410c'): string
{
    return "<div style='background:{$bg};border:1.5px solid {$border};border-radius:10px;padding:12px 16px;margin:0 0 20px;font-size:13px;color:{$color};line-height:1.6;'>{$text}</div>";
}