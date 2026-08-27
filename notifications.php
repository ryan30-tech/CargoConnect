<?php
// ─────────────────────────────────────────────
//  CargoConnect – notifications.php
//  All notification functions. Include this
//  file wherever you need to fire an email.
//
//  Functions
//  ──────────
//  cc_notify_booking_confirmed($booking, $customer, $driver)
//  cc_notify_driver_assigned($booking, $customer, $driver)
//  cc_notify_status_in_transit($booking, $customer, $driver)
//  cc_notify_status_delivered($booking, $customer, $driver)
//  cc_notify_rating_received($rating, $driver, $customer)
//  cc_notify_welcome($user)
//  cc_notify_password_reset_confirm($user)
//  cc_notify_otp_code($recipient, $otp, $purpose)
// ─────────────────────────────────────────────

require_once __DIR__ . '/mailer.php';

// ── 1. Booking confirmed (customer + driver) ──────────────────────────────

/**
 * Fire after a booking is saved in booking.php.
 *
 * @param array      $booking  Row from bookings table + recipient fields
 * @param array      $customer Row from users table
 * @param array|null $driver   Row from drivers table, or null if unassigned
 */
function cc_notify_booking_confirmed(array $booking, array $customer, ?array $driver): void
{
    // ── Email to customer ──────────────────────────────────────────────────
    if (!empty($customer['email'])) {
        $driverBlock = $driver
            ? cc_info_box(
                cc_detail_row('Driver', htmlspecialchars($driver['full_name'])) .
                cc_detail_row('Phone', htmlspecialchars($driver['phone'])) .
                cc_detail_row('Vehicle', htmlspecialchars($driver['vehicle_type'] . ' · ' . $driver['vehicle_plate'])),
                '🚛 Your driver has been assigned'
              )
            : cc_alert_box('⏳ A driver will be assigned shortly. We\'ll email you as soon as one is confirmed.');

        $priceRow = !empty($booking['price_kes'])
            ? cc_detail_row('AI price estimate', 'KES ' . number_format((float)$booking['price_kes'], 0))
            : '';

        $body = cc_greeting($customer['full_name'])
            . cc_heading('Your booking is confirmed! 🎉')
            . cc_para('Thanks for choosing CargoConnect. Here\'s a summary of your shipment:')
            . cc_ref_pill(htmlspecialchars($booking['ref_number']))
            . cc_info_box(
                cc_detail_row('From', htmlspecialchars($booking['origin'])) .
                cc_detail_row('To', htmlspecialchars($booking['destination'])) .
                cc_detail_row('Pickup date', htmlspecialchars($booking['pickup_date'])) .
                cc_detail_row('Cargo', htmlspecialchars($booking['cargo_type'])) .
                cc_detail_row('Priority', htmlspecialchars($booking['priority'])) .
                cc_detail_row('Recipient', htmlspecialchars($booking['recipient_name'] . ' · ' . $booking['recipient_phone'])) .
                $priceRow,
                '📦 Shipment details'
              )
            . $driverBlock
            . cc_button('Track your shipment →', CC_APP_URL . '/bookings.html')
            . cc_divider()
            . cc_para('Questions? Reply to this email or visit your <a href="' . CC_APP_URL . '/bookings.html" style="color:#f97316;">shipments dashboard</a>.');

        cc_send_email(
            $customer['email'],
            $customer['full_name'],
            '✅ Booking confirmed – ' . $booking['ref_number'],
            cc_email_shell($body, 'Your CargoConnect shipment ' . $booking['ref_number'] . ' is confirmed!')
        );
    }

    // ── Email to recipient ─────────────────────────────────────────────────
    // Only sent if the recipient has an email address on record.
    if (!empty($booking['recipient_email'])) {
        $body = cc_greeting($booking['recipient_name'])
            . cc_heading('A shipment is on its way to you! 📦')
            . cc_para(
                htmlspecialchars($customer['full_name']) .
                ' has booked a CargoConnect delivery addressed to you. Here are the details:'
              )
            . cc_ref_pill(htmlspecialchars($booking['ref_number']))
            . cc_info_box(
                cc_detail_row('From',        htmlspecialchars($booking['origin'])) .
                cc_detail_row('To',          htmlspecialchars($booking['destination'])) .
                cc_detail_row('Pickup date', htmlspecialchars($booking['pickup_date'])) .
                cc_detail_row('Cargo type',  htmlspecialchars($booking['cargo_type'])) .
                cc_detail_row('Priority',    htmlspecialchars($booking['priority'])),
                '📦 Shipment details'
              )
            . ($driver
                ? cc_info_box(
                    cc_detail_row('Driver',  htmlspecialchars($driver['full_name'])) .
                    cc_detail_row('Phone',   htmlspecialchars($driver['phone'])) .
                    cc_detail_row('Vehicle', htmlspecialchars($driver['vehicle_type'] . ' · ' . $driver['vehicle_plate'])),
                    '🚛 Your delivery driver'
                  )
                : cc_alert_box('⏳ A driver is being assigned and will be on the way shortly.'))
            . cc_alert_box(
                '📞 <strong>Questions about your delivery?</strong> Contact the sender: ' .
                htmlspecialchars($customer['full_name']) .
                (!empty($customer['phone']) ? ' · ' . htmlspecialchars($customer['phone']) : ''),
                '#fff8f0', '#fde3c2', '#6b3f1a'
              )
            . cc_divider()
            . cc_para('Please ensure someone is available to receive the delivery at the destination address.');

        cc_send_email(
            $booking['recipient_email'],
            $booking['recipient_name'],
            '📦 Incoming delivery – ' . $booking['ref_number'],
            cc_email_shell($body, 'A CargoConnect shipment is heading your way — ' . $booking['ref_number'])
        );
    }

    // ── Email to driver ────────────────────────────────────────────────────
    if ($driver && !empty($driver['email'])) {
        // Expected payout: use pre-calculated value if available,
        // otherwise derive 90% of the booking price.
        $expectedPayout = !empty($booking['driver_payout_kes'])
            ? (float)$booking['driver_payout_kes']
            : (!empty($booking['price_kes'])
                ? round((float)$booking['price_kes'] * 0.90, 2)
                : null);

        $paymentBlock = $expectedPayout !== null
            ? cc_info_box(
                cc_detail_row('Total fare',          'KES ' . number_format((float)$booking['price_kes'], 2)) .
                cc_detail_row('Platform fee (10%)',  'KES ' . number_format((float)$booking['price_kes'] - $expectedPayout, 2)) .
                cc_detail_row('Your expected payout','<strong style="color:#16a34a;font-size:15px;">KES ' . number_format($expectedPayout, 2) . '</strong>'),
                '💰 Expected payment'
              )
            : '';

        $body = cc_greeting($driver['full_name'])
            . cc_heading('New delivery job assigned 🚛')
            . cc_para('You\'ve been matched to a new shipment. Here are the details:')
            . cc_ref_pill(htmlspecialchars($booking['ref_number']))
            . cc_info_box(
                cc_detail_row('Pickup',   htmlspecialchars($booking['origin'])) .
                cc_detail_row('Delivery', htmlspecialchars($booking['destination'])) .
                cc_detail_row('Date',     htmlspecialchars($booking['pickup_date'])) .
                cc_detail_row('Cargo',    htmlspecialchars($booking['cargo_type'])) .
                cc_detail_row('Priority', htmlspecialchars($booking['priority'])),
                '📋 Job details'
              )
            . cc_info_box(
                cc_detail_row('Recipient name',  htmlspecialchars($booking['recipient_name'])) .
                cc_detail_row('Recipient phone', htmlspecialchars($booking['recipient_phone'])),
                '📞 Delivery contact'
              )
            . $paymentBlock
            . cc_alert_box('⏰ Please confirm you have received this job and will be at the pickup location on time.')
            . cc_divider()
            . cc_para('Log in to the driver portal to start the trip and update the delivery status.');

        cc_send_email(
            $driver['email'],
            $driver['full_name'],
            '🚛 New job – ' . $booking['ref_number'],
            cc_email_shell($body, 'New delivery job: ' . $booking['origin'] . ' → ' . $booking['destination'])
        );
    }
}

// ── 2. Driver assigned (customer only — triggered if driver is matched later) ─

function cc_notify_driver_assigned(array $booking, array $customer, array $driver): void
{
    // ── Customer email ─────────────────────────────────────────────────────
    if (!empty($customer['email'])) {
        $body = cc_greeting($customer['full_name'])
            . cc_heading('Your driver has been assigned 🚛')
            . cc_para('Great news! A driver has been matched to your shipment ' . cc_badge($booking['ref_number']) . '.')
            . cc_info_box(
                cc_detail_row('Driver',  htmlspecialchars($driver['full_name'])) .
                cc_detail_row('Phone',   htmlspecialchars($driver['phone'])) .
                cc_detail_row('Vehicle', htmlspecialchars($driver['vehicle_type'] . ' · ' . $driver['vehicle_plate'])) .
                (!empty($driver['avg_rating']) ? cc_detail_row('Rating', number_format((float)$driver['avg_rating'], 1) . ' / 5.0 ⭐') : ''),
                '🚛 Driver details'
              )
            . cc_button('Track your shipment →', CC_APP_URL . '/bookings.html')
            . cc_divider()
            . cc_para('Your driver will contact you before pickup if they need any clarification.');

        cc_send_email(
            $customer['email'],
            $customer['full_name'],
            '🚛 Driver assigned – ' . $booking['ref_number'],
            cc_email_shell($body, 'Your driver ' . $driver['full_name'] . ' is on the way!')
        );
    }

    // ── Driver email — mirrors booking_confirmed driver email ──────────────
    if (!empty($driver['email'])) {
        $expectedPayout = !empty($booking['driver_payout_kes'])
            ? (float)$booking['driver_payout_kes']
            : (!empty($booking['price_kes'])
                ? round((float)$booking['price_kes'] * 0.90, 2)
                : null);

        $paymentBlock = $expectedPayout !== null
            ? cc_info_box(
                cc_detail_row('Total fare',          'KES ' . number_format((float)$booking['price_kes'], 2)) .
                cc_detail_row('Platform fee (10%)',  'KES ' . number_format((float)$booking['price_kes'] - $expectedPayout, 2)) .
                cc_detail_row('Your expected payout','<strong style="color:#16a34a;font-size:15px;">KES ' . number_format($expectedPayout, 2) . '</strong>'),
                '💰 Expected payment'
              )
            : '';

        $body = cc_greeting($driver['full_name'])
            . cc_heading('New delivery job assigned 🚛')
            . cc_para('A job has been assigned to you by the admin. Here are the details:')
            . cc_ref_pill(htmlspecialchars($booking['ref_number']))
            . cc_info_box(
                cc_detail_row('Pickup',   htmlspecialchars($booking['origin'])) .
                cc_detail_row('Delivery', htmlspecialchars($booking['destination'])) .
                cc_detail_row('Date',     htmlspecialchars($booking['pickup_date'])) .
                cc_detail_row('Cargo',    htmlspecialchars($booking['cargo_type'])) .
                cc_detail_row('Priority', htmlspecialchars($booking['priority'])),
                '📋 Job details'
              )
            . cc_info_box(
                cc_detail_row('Recipient name',  htmlspecialchars($booking['recipient_name'])) .
                cc_detail_row('Recipient phone', htmlspecialchars($booking['recipient_phone'])),
                '📞 Delivery contact'
              )
            . $paymentBlock
            . cc_alert_box('⏰ Please confirm you have received this job and will be at the pickup location on time.')
            . cc_divider()
            . cc_para('Log in to the driver portal to start the trip and update the delivery status.');

        cc_send_email(
            $driver['email'],
            $driver['full_name'],
            '🚛 New job – ' . $booking['ref_number'],
            cc_email_shell($body, 'New delivery job assigned: ' . $booking['origin'] . ' → ' . $booking['destination'])
        );
    }
}

// ── 3. Shipment in transit ────────────────────────────────────────────────

function cc_notify_status_in_transit(array $booking, array $customer, ?array $driver): void
{
    if (empty($customer['email'])) return;

    $driverName = $driver ? htmlspecialchars($driver['full_name']) : 'Your driver';

    $body = cc_greeting($customer['full_name'])
        . cc_heading('Your shipment is on the move! 🛣️')
        . cc_para("{$driverName} has picked up your cargo and is heading to the destination.")
        . cc_ref_pill(htmlspecialchars($booking['ref_number']))
        . cc_info_box(
            cc_detail_row('From', htmlspecialchars($booking['origin'])) .
            cc_detail_row('To', htmlspecialchars($booking['destination'])) .
            cc_detail_row('Cargo', htmlspecialchars($booking['cargo_type'])) .
            cc_detail_row('Priority', htmlspecialchars($booking['priority'])) .
            cc_detail_row('Status', '🟡 In transit'),
            '🗺️ Shipment status'
          )
        . ($driver
            ? cc_info_box(
                cc_detail_row('Driver', htmlspecialchars($driver['full_name'])) .
                cc_detail_row('Phone', htmlspecialchars($driver['phone'])) .
                cc_detail_row('Vehicle', htmlspecialchars($driver['vehicle_type'] . ' · ' . $driver['vehicle_plate'])),
                '🚛 Driver on the road'
              )
            : '')
        . cc_button('Track your shipment →', CC_APP_URL . '/bookings.html')
        . cc_alert_box('💡 You can call or text your driver directly if you need to coordinate delivery.')
        . cc_divider()
        . cc_para('We\'ll send another email when the delivery is complete.');

    cc_send_email(
        $customer['email'],
        $customer['full_name'],
        '🛣️ Your shipment is in transit – ' . $booking['ref_number'],
        cc_email_shell($body, 'Your cargo is on the way — ' . $booking['origin'] . ' → ' . $booking['destination'])
    );
}

// ── 4. Shipment delivered ─────────────────────────────────────────────────

function cc_notify_status_delivered(array $booking, array $customer, ?array $driver): void
{
    if (empty($customer['email'])) return;

    $rateUrl = CC_APP_URL . '/bookings.html';
    $priceRow = !empty($booking['price_kes'])
        ? cc_detail_row('Total charged', 'KES ' . number_format((float)$booking['price_kes'], 0))
        : '';

    $body = cc_greeting($customer['full_name'])
        . cc_heading('Your shipment has been delivered! ✅')
        . cc_para('Excellent news — your cargo has been successfully delivered to the recipient.')
        . cc_ref_pill(htmlspecialchars($booking['ref_number']))
        . cc_info_box(
            cc_detail_row('From', htmlspecialchars($booking['origin'])) .
            cc_detail_row('To', htmlspecialchars($booking['destination'])) .
            cc_detail_row('Delivered to', htmlspecialchars($booking['recipient_name'])) .
            cc_detail_row('Status', '🟢 Delivered') .
            $priceRow,
            '✅ Delivery complete'
          );

    if ($driver) {
        $body .= cc_alert_box(
            '⭐ <strong>Rate your driver, ' . htmlspecialchars($driver['full_name']) . '</strong><br>'
            . 'Your feedback helps us maintain service quality and supports our drivers.',
            '#fff3e8', '#fde3c2', '#c2410c'
        )
        . cc_button('Rate this trip ⭐', $rateUrl);
    }

    $body .= cc_button('View booking details →', $rateUrl)
        . cc_divider()
        . cc_para('Thank you for choosing CargoConnect. We look forward to serving you again!');

    cc_send_email(
        $customer['email'],
        $customer['full_name'],
        '✅ Delivered – ' . $booking['ref_number'],
        cc_email_shell($body, 'Your shipment ' . $booking['ref_number'] . ' has been delivered!')
    );
}

// ── 5. Rating received (notify driver) ───────────────────────────────────

/**
 * @param array $rating  Keys: score (int 1–5), comment (string)
 * @param array $driver  Driver row
 * @param array $customer Customer row (the rater)
 */
function cc_notify_rating_received(array $rating, array $driver, array $customer): void
{
    if (empty($driver['email'])) return;

    $score   = (int)($rating['score'] ?? 0);
    $comment = trim($rating['comment'] ?? '');

    $sentiment = match(true) {
        $score >= 5 => ['🌟 Excellent job!', 'Another 5-star rating!'],
        $score >= 4 => ['👍 Great job!', 'You received a great rating!'],
        $score >= 3 => ['Rating received', 'You received a 3-star rating.'],
        default     => ['Rating received', 'A customer has left you a review.'],
    };

    $body = cc_greeting($driver['full_name'])
        . cc_heading($sentiment[0])
        . cc_para($sentiment[1] . ' Here\'s the feedback from your recent delivery:')
        . "<div style='text-align:center;margin:0 0 20px;'>" . cc_stars($score) . "<br><span style='font-size:13px;color:#9a6b3a;margin-top:4px;display:block;'>{$score} out of 5 stars</span></div>"
        . ($comment
            ? cc_alert_box('"' . htmlspecialchars($comment) . '"', '#fff8f0', '#fde3c2', '#6b3f1a')
            : '')
        . cc_info_box(
            cc_detail_row('Customer', htmlspecialchars($customer['full_name'])) .
            cc_detail_row('Your rating', number_format((float)($driver['avg_rating'] ?? $score), 2) . ' / 5.00 ⭐'),
            '📊 Your performance'
          )
        . cc_divider()
        . cc_para('Keep up the great work! Consistently high ratings help you get matched to more jobs.');

    cc_send_email(
        $driver['email'],
        $driver['full_name'],
        $sentiment[1],
        cc_email_shell($body, 'You received a ' . $score . '-star rating from a recent delivery')
    );
}

// ── 6. Welcome email (new customer registration) ──────────────────────────

function cc_notify_welcome(array $user): void
{
    if (empty($user['email'])) return;

    $body = cc_greeting($user['full_name'])
        . cc_heading('Welcome to CargoConnect! 🎉')
        . cc_para('Your account is ready. You can now book shipments, track deliveries, and manage your address book.')
        . cc_info_box(
            cc_detail_row('Name', htmlspecialchars($user['full_name'])) .
            cc_detail_row('Email', htmlspecialchars($user['email'])),
            '👤 Your account'
          )
        . cc_button('Book your first shipment →', CC_APP_URL . '/index.html')
        . cc_divider()
        . cc_para('Need help? Visit our <a href="' . CC_APP_URL . '" style="color:#f97316;">dashboard</a> anytime.')
        . cc_para('<strong>What you can do with CargoConnect:</strong><br>'
            . '📦 Book any cargo type — from general goods to cold chain &amp; hazardous<br>'
            . '🗺️ Live route mapping with estimated drive times<br>'
            . '🤖 AI-powered price quotes based on distance, load &amp; live demand<br>'
            . '🚛 Auto-matched drivers with real-time status updates<br>'
            . '⭐ Rate your drivers and build a saved address book');

    cc_send_email(
        $user['email'],
        $user['full_name'],
        'Welcome to CargoConnect 🚛',
        cc_email_shell($body, 'Welcome aboard! Your CargoConnect account is ready.')
    );
}

// ── 7. Password reset confirmation ───────────────────────────────────────

function cc_notify_password_reset_confirm(array $user): void
{
    if (empty($user['email'])) return;

    $body = cc_greeting($user['full_name'])
        . cc_heading('Password updated successfully 🔐')
        . cc_para('Your CargoConnect account password has just been changed.')
        . cc_alert_box(
            '⚠️ If you did not make this change, please contact us immediately by replying to this email.',
            '#fff5f5', '#f87171', '#991b1b'
          )
        . cc_info_box(
            cc_detail_row('Account', htmlspecialchars($user['email'])) .
            cc_detail_row('Changed at', date('D j M Y, g:i A')),
            '🔐 Security notice'
          )
        . cc_button('Log in now →', CC_APP_URL . '/auth.html')
        . cc_divider()
        . cc_para('If you have questions, reply to this email and our team will assist you.');

    cc_send_email(
        $user['email'],
        $user['full_name'],
        '🔐 Password changed – CargoConnect',
        cc_email_shell($body, 'Your CargoConnect password has been updated.')
    );
}

// ── 7b. OTP code (registration or password reset) ────────────────────────

/**
 * Fire from otp.php whenever a fresh OTP is generated.
 *
 * @param array  $recipient Row with at least full_name, email
 * @param string $otp       6-digit code, plaintext (never stored this way)
 * @param string $purpose   'register' or 'password_reset'
 * @return bool             true if the email was sent
 */
function cc_notify_otp_code(array $recipient, string $otp, string $purpose): bool
{
    if (empty($recipient['email'])) return false;

    $isRegister = $purpose === 'register';
    $heading    = $isRegister ? 'Verify your email 📧' : 'Reset your password 🔐';
    $intro      = $isRegister
        ? 'Enter this code to confirm your email address and finish creating your CargoConnect account.'
        : 'Enter this code to confirm it\'s really you before resetting your password.';
    $subject    = $isRegister ? 'Your CargoConnect verification code' : 'Your CargoConnect password reset code';

    $codeBlock = "<div style='text-align:center;margin:0 0 20px;'>"
        . "<span style='display:inline-block;font-size:34px;font-weight:800;letter-spacing:10px;color:#f97316;background:#fff8f0;border:1.5px solid #fde3c2;border-radius:14px;padding:14px 20px;'>"
        . htmlspecialchars($otp)
        . "</span></div>";

    $body = cc_greeting($recipient['full_name'] ?? '')
        . cc_heading($heading)
        . cc_para($intro)
        . $codeBlock
        . cc_para('This code expires in 10 minutes.')
        . cc_alert_box(
            '⚠️ Never share this code with anyone. CargoConnect staff will never ask you for it.',
            '#fff5f5', '#f87171', '#991b1b'
          );

    return cc_send_email(
        $recipient['email'],
        $recipient['full_name'] ?? '',
        $subject,
        cc_email_shell($body, 'Your CargoConnect verification code is ' . $otp)
    );
}

// ── 8. Driver payment authorised (notify driver) ─────────────────────────

/**
 * Fired by admin/complete_trip.php when admin authorises driver payment.
 *
 * @param array $booking       Booking row (ref_number, origin, destination, etc.)
 * @param array $driver        Driver row (must include email, full_name)
 * @param float $driver_payout KES amount being paid to the driver (90%)
 * @param float $platform_fee  KES retained by CargoConnect (10%)
 */
function cc_notify_driver_payment(array $booking, array $driver, float $driver_payout, float $platform_fee): void
{
    if (empty($driver['email'])) return;

    $total      = $driver_payout + $platform_fee;
    $appUrl     = CC_APP_URL;
    $driverPortal = rtrim($appUrl, '/') . '/driver/index.html';

    $body = cc_greeting($driver['full_name'])
        . cc_heading('Payment authorised! 💰')
        . cc_para('The admin has confirmed and authorised your payment for the following delivery. Your earnings have been recorded.')
        . cc_ref_pill(htmlspecialchars($booking['ref_number']))
        . cc_info_box(
            cc_detail_row('Route',        htmlspecialchars($booking['origin']) . ' → ' . htmlspecialchars($booking['destination'])) .
            cc_detail_row('Cargo',        htmlspecialchars($booking['cargo_type'])) .
            cc_detail_row('Delivered on', htmlspecialchars($booking['delivered_at'] ?? date('D j M Y'))),
            '🚛 Trip details'
          )
        . cc_info_box(
            cc_detail_row('Total fare',     'KES ' . number_format($total, 2)) .
            cc_detail_row('Platform fee (10%)', 'KES ' . number_format($platform_fee, 2)) .
            cc_detail_row('Your earnings (90%)', '<strong style="color:#16a34a;font-size:15px;">KES ' . number_format($driver_payout, 2) . '</strong>'),
            '💰 Payment breakdown'
          )
        . cc_alert_box(
            '✅ KES ' . number_format($driver_payout, 2) . ' has been recorded to your driver account.',
            '#d1f7e0', '#22c55e', '#15803d'
          )
        . cc_button('View your earnings →', $driverPortal)
        . cc_divider()
        . cc_para('Thank you for your great service! Keep up the excellent work.');

    cc_send_email(
        $driver['email'],
        $driver['full_name'],
        '💰 Payment confirmed – KES ' . number_format($driver_payout, 2) . ' · ' . $booking['ref_number'],
        cc_email_shell($body, 'Your payment of KES ' . number_format($driver_payout, 2) . ' has been authorised!')
    );
}

// ── 9. Driver of the month (admin-triggered) ──────────────────────────────

/**
 * Fire when an admin sends recognition emails from the Top Performers page.
 *
 * @param array $driver Driver row (must include email, full_name)
 * @param array $stats  ['trips' => int, 'avg_rating' => float, 'earnings' => float, 'month_label' => string]
 */
function cc_notify_driver_of_month(array $driver, array $stats): void
{
    if (empty($driver['email'])) return;

    $body = cc_greeting($driver['full_name'])
        . cc_heading('You\'re our Driver of the Month! 🏆')
        . cc_badge('🏆 Driver of the Month · ' . htmlspecialchars($stats['month_label']))
        . cc_para('Your dedication and great service stood out this month. Thank you for being one of CargoConnect\'s most reliable drivers!')
        . cc_info_box(
            cc_detail_row('Trips completed', $stats['trips']) .
            cc_detail_row('Average rating',  cc_stars((int)round($stats['avg_rating']))) .
            cc_detail_row('Earnings this month', 'KES ' . number_format($stats['earnings'], 2)),
            '📊 This month\'s performance'
          )
        . cc_alert_box(
            '🎉 Keep it up — top-performing drivers get priority when we auto-match new bookings.',
            '#d1f7e0', '#22c55e', '#15803d'
          )
        . cc_button('View your dashboard →', rtrim(CC_APP_URL, '/') . '/driver/index.html')
        . cc_divider()
        . cc_para('Thank you for driving CargoConnect forward. Here\'s to another great month!');

    cc_send_email(
        $driver['email'],
        $driver['full_name'],
        '🏆 You\'re our Driver of the Month – CargoConnect',
        cc_email_shell($body, 'Congratulations — you\'re CargoConnect\'s Driver of the Month!')
    );
}

// ── 10. Customer of the month (admin-triggered) ───────────────────────────

/**
 * Fire when an admin sends recognition emails from the Top Performers page.
 *
 * @param array $customer Row from users table (must include email, full_name)
 * @param array $stats    ['bookings' => int, 'spent' => float, 'month_label' => string, 'discount_percent' => int]
 */
function cc_notify_customer_of_month(array $customer, array $stats): void
{
    if (empty($customer['email'])) return;

    $loyaltyLine = $stats['discount_percent'] > 0
        ? cc_detail_row('Your loyalty discount', $stats['discount_percent'] . '% off every booking')
        : '';

    $body = cc_greeting($customer['full_name'])
        . cc_heading('You\'re our Customer of the Month! 👑')
        . cc_badge('👑 Customer of the Month · ' . htmlspecialchars($stats['month_label']), '#f97316')
        . cc_para('We wanted to say thank you — you\'ve been one of our most active customers this month, and we appreciate your trust in CargoConnect.')
        . cc_info_box(
            cc_detail_row('Bookings this month', $stats['bookings']) .
            cc_detail_row('Total shipped value', 'KES ' . number_format($stats['spent'], 2)) .
            $loyaltyLine,
            '📊 This month\'s activity'
          )
        . cc_button('Book your next shipment →', CC_APP_URL)
        . cc_divider()
        . cc_para('Thank you for shipping with CargoConnect. We look forward to serving you again!');

    cc_send_email(
        $customer['email'],
        $customer['full_name'],
        '👑 You\'re our Customer of the Month – CargoConnect',
        cc_email_shell($body, 'Congratulations — you\'re CargoConnect\'s Customer of the Month!')
    );
}

// ── 11. Driver welcome (on successful registration) ───────────────────────

/**
 * Fire right after a driver account is created in driver/register.php.
 *
 * @param array $driver Row with at least full_name, email
 */
function cc_notify_driver_welcome(array $driver): void
{
    if (empty($driver['email'])) return;

    $driverPortal = rtrim(CC_APP_URL, '/') . '/driver/index.html';

    $body = cc_greeting($driver['full_name'])
        . cc_heading('Welcome to the CargoConnect fleet! 🚛')
        . cc_para('Your driver account has been created successfully. You can now log in, go online, and start receiving trip requests.')
        . cc_info_box(
            cc_detail_row('Name', htmlspecialchars($driver['full_name'])) .
            cc_detail_row('Email', htmlspecialchars($driver['email'])),
            '👤 Your account'
          )
        . cc_button('Go to your driver dashboard →', $driverPortal)
        . cc_divider()
        . cc_para('<strong>Getting started:</strong><br>'
            . '🟢 Toggle yourself online whenever you\'re ready for trips<br>'
            . '📍 Accept nearby bookings matched to your vehicle &amp; services<br>'
            . '⭐ Build your rating with every completed delivery<br>'
            . '💰 Get paid automatically once a trip is confirmed delivered');

    cc_send_email(
        $driver['email'],
        $driver['full_name'],
        'Welcome to CargoConnect 🚛',
        cc_email_shell($body, 'Your CargoConnect driver account is ready — go online and start earning.')
    );
}

// ── 12. Recipient delivered notification ───────────────────────────────────

/**
 * Fire when a booking is marked delivered — notifies the person who
 * actually received the goods (not the paying customer, who gets
 * cc_notify_status_delivered separately). Recipients have no CargoConnect
 * account, so this is a plain confirmation with no login button.
 *
 * @param array $booking   Row with ref_number, origin, destination, delivered_at
 * @param array $recipient Row with full_name, email
 */
function cc_notify_recipient_delivered(array $booking, array $recipient): void
{
    if (empty($recipient['email'])) return;

    $body = cc_greeting($recipient['full_name'])
        . cc_heading('Your delivery has arrived! 📦')
        . cc_para('A shipment sent to you via CargoConnect has just been marked as delivered.')
        . cc_ref_pill(htmlspecialchars($booking['ref_number']))
        . cc_info_box(
            cc_detail_row('Route', htmlspecialchars($booking['origin']) . ' → ' . htmlspecialchars($booking['destination'])) .
            cc_detail_row('Delivered on', htmlspecialchars($booking['delivered_at'] ?? date('D j M Y, g:i A'))),
            '📦 Delivery details'
          )
        . cc_divider()
        . cc_para('If you have any concerns about this delivery, please contact the sender directly.');

    cc_send_email(
        $recipient['email'],
        $recipient['full_name'],
        '📦 Your delivery has arrived – ' . $booking['ref_number'],
        cc_email_shell($body, 'Your CargoConnect shipment ' . $booking['ref_number'] . ' has been delivered.')
    );
}