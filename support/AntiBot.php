<?php
class AntiBot
{
    private const MINIMUM_FORM_AGE = 2;
    private const TOKEN_LIFETIME = 1800;
    private const MAX_ACTIVE_TOKENS = 5;

    public static function field(string $form): string
    {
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
            . '">'
            . '<div class="anti-bot-trap" aria-hidden="true">'
            . '<label for="_anti_bot_website">Leave this field empty</label>'
            . '<input type="text" id="_anti_bot_website" name="_anti_bot_website" value="" tabindex="-1" autocomplete="off">'
            . '</div>';
    }

    public static function verify(string $form): bool
    {
        $token = $_POST['_anti_bot_token'] ?? null;
        $honeypot = $_POST['_anti_bot_website'] ?? null;
        $tokens = $_SESSION['anti_bot_tokens'] ?? [];

        if (
            !is_string($token)
            || !is_string($honeypot)
            || $honeypot !== ''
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

        return $elapsed >= self::MINIMUM_FORM_AGE && $elapsed <= self::TOKEN_LIFETIME;
    }
}
