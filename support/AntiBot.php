<?php
class AntiBot
{
    private const MINIMUM_FORM_AGE = 2;
    private const TOKEN_LIFETIME = 1800;
    private const MAX_ACTIVE_TOKENS = 5;
    private const FRIENDLY_CAPTCHA_VERIFY_URL = 'https://global.frcapi.com/api/v2/captcha/siteverify';

    /** Render anti-bot form fields and issue a one-time form token. */
    public static function field(string $form): string
    {
        $config = self::friendlyCaptchaConfig();
        $now = time();
        $tokens = $_SESSION['anti_bot_tokens'] ?? [];
        if (!is_array($tokens)) {
            $tokens = [];
        }

        foreach ($tokens as $formName => $formTokens) {
            if (!is_array($formTokens)) {
                unset($tokens[$formName]);
                continue;
            }

            foreach ($formTokens as $token => $issuedAt) {
                if (!is_int($issuedAt) || $issuedAt < $now - self::TOKEN_LIFETIME) {
                    unset($tokens[$formName][$token]);
                }
            }
        }

        $token = bin2hex(random_bytes(32));
        $tokens[$form][$token] = $now;
        if (count($tokens[$form]) > self::MAX_ACTIVE_TOKENS) {
            asort($tokens[$form]);
            $tokens[$form] = array_slice($tokens[$form], -self::MAX_ACTIVE_TOKENS, null, true);
        }
        $_SESSION['anti_bot_tokens'] = $tokens;

        return '<input type="hidden" name="_anti_bot_token" value="'
            . htmlspecialchars($token, ENT_QUOTES, 'UTF-8')
            . '"><div class="anti-bot-field anti-bot-invisible" aria-hidden="true"><div class="anti-bot-captcha"><div class="frc-captcha" data-start="auto" data-sitekey="'
            . htmlspecialchars($config['site_key'], ENT_QUOTES, 'UTF-8')
            . '"></div></div>'
            . '</div>'
            . '<script type="module" src="https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@1.1.5/site.min.js" async defer></script>'
            . '<script nomodule src="https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@1.1.5/site.compat.min.js" async defer></script>'
            . '<div class="anti-bot-trap" aria-hidden="true">'
            . '<label for="_anti_bot_website">Leave this field empty</label>'
            . '<input type="text" id="_anti_bot_website" name="_anti_bot_website" value="" tabindex="-1" autocomplete="off">'
            . '</div>';
    }

    /** Validate the honeypot, form token, timing, and CAPTCHA response. */
    public static function verify(string $form): bool
    {
        $token = $_POST['_anti_bot_token'] ?? null;
        $honeypot = $_POST['_anti_bot_website'] ?? null;
        $captchaResponse = $_POST['frc-captcha-response'] ?? null;
        $tokens = $_SESSION['anti_bot_tokens'] ?? [];

        if (
            !is_string($token)
            || !is_string($honeypot)
            || $honeypot !== ''
            || !is_string($captchaResponse)
            || $captchaResponse === ''
            || strlen($captchaResponse) > 16384
            || !is_array($tokens)
            || !isset($tokens[$form])
            || !is_array($tokens[$form])
            || !isset($tokens[$form][$token])
            || !is_int($tokens[$form][$token])
        ) {
            return false;
        }

        $issuedAt = $tokens[$form][$token];
        unset($_SESSION['anti_bot_tokens'][$form][$token]);
        $elapsed = time() - $issuedAt;

        return $elapsed >= self::MINIMUM_FORM_AGE
            && $elapsed <= self::TOKEN_LIFETIME
            && self::verifyFriendlyCaptcha($captchaResponse);
    }

    /** Verify a CAPTCHA response with Friendly Captcha. */
    private static function verifyFriendlyCaptcha(string $response): bool
    {
        $config = self::friendlyCaptchaConfig();
        if (
            $config['site_key'] === 'FRIENDLY_CAPTCHA_SITE_KEY'
            || $config['api_key'] === 'FRIENDLY_CAPTCHA_API_KEY'
        ) {
            error_log('Friendly Captcha credentials are not configured.');
            return false;
        }

        if (!function_exists('curl_init')) {
            error_log('Friendly Captcha verification requires the PHP cURL extension.');
            return false;
        }

        $requestBody = json_encode([
            'response' => $response,
            'sitekey' => $config['site_key'],
        ]);
        if (!is_string($requestBody)) {
            error_log('Friendly Captcha request could not be encoded.');
            return false;
        }

        $curl = curl_init(self::FRIENDLY_CAPTCHA_VERIFY_URL);
        if ($curl === false) {
            error_log('Friendly Captcha verification request could not be initialized.');
            return false;
        }

        $configured = curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $requestBody,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-API-Key: ' . $config['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        if (!$configured) {
            error_log('Friendly Captcha verification request could not be configured.');
            curl_close($curl);
            return false;
        }

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($body === false) {
            error_log('Friendly Captcha verification request failed: ' . curl_error($curl));
            curl_close($curl);
            return false;
        }
        curl_close($curl);

        if ($status !== 200) {
            error_log('Friendly Captcha verification returned HTTP status ' . $status . '.');
            return false;
        }

        $verification = json_decode($body);
        if (!is_object($verification) || json_last_error() !== JSON_ERROR_NONE) {
            error_log('Friendly Captcha verification returned an invalid response.');
            return false;
        }

        return isset($verification->success) && $verification->success === true;
    }

    /** Load and validate the Friendly Captcha configuration. */
    private static function friendlyCaptchaConfig(): array
    {
        $config = require __DIR__ . '/FriendlyCaptchaConfig.php';
        if (
            !is_array($config)
            || !isset($config['site_key'], $config['api_key'])
            || !is_string($config['site_key'])
            || !is_string($config['api_key'])
        ) {
            throw new UnexpectedValueException(
                'FriendlyCaptchaConfig.php must return string site_key and api_key values.'
            );
        }

        return $config;
    }
}
