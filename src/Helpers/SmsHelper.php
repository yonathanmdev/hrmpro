<?php
// SMS delivery helper used by the password reset OTP workflow in UserController/AuthController.
namespace App\Helpers;

class SmsHelper
{
    /** Convert 09xxxxxxxx / 9xxxxxxxx / +2519xxxxxxxx to 2519xxxxxxxx */
    // Normalize the phone string for the SMS provider.
    public static function normalize(string $phone): ?string
    {
        $p = preg_replace('/\D+/', '', $phone);
        if (preg_match('/^(?:0|251)?([79]\d{8})$/', $p, $m)) {
            return '251' . $m[1];
        }
        return null;
    }
// Submit the message through the configured SMS delivery service.
public static function send(string $phoneNumber, string $message): bool
{
    $to = self::normalize($phoneNumber);
    if (!$to) {
        error_log('SMS failed: invalid phone number');
        return false;
    }

    if (empty($_ENV['SMS_API_URL']) || empty($_ENV['SMS_API_KEY'])) {
        error_log('SMS failed: SMS_API_URL or SMS_API_KEY missing in .env');
        return false;
    }

    $ch = curl_init($_ENV['SMS_API_URL']);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'KEY: ' . $_ENV['SMS_API_KEY'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode([
            'msisdn' => $to,
            'text'   => $message,
        ]),
    ]);

    $response = curl_exec($ch);
    $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    // curl_close() removed: no-op since PHP 8.0, deprecated in 8.5

    if ($response === false || $code < 200 || $code >= 300) {
        error_log("SMS gateway request failed (HTTP {$code}): {$error}");
        return false;
    }

    // Many gateways return 200 even on failure, so check the body too.
    $json = json_decode($response, true);
    if (is_array($json)) {
        $status = strtolower((string)($json['status'] ?? $json['success'] ?? ''));
        if (in_array($status, ['error', 'failed', 'fail', 'false', '0'], true)) {
            error_log('SMS gateway rejected the message.');
            return false;
        }
    }
    return true;
}
}
