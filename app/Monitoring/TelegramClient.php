<?php

namespace App\Monitoring;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin Telegram Bot API client. Never throws; never lets the bot token reach a log or exception text.
 */
class TelegramClient
{
    public function configured(): bool
    {
        return filled(config('monitoring.telegram.bot_token')) && filled(config('monitoring.telegram.chat_id'));
    }

    /**
     * Send one HTML message, retrying network errors, 429 and 5xx.
     *
     * @param  int  $maxWait  longest Telegram "retry_after" we are willing to sleep (seconds)
     * @return array{ok: bool, retryable: bool, error: ?string}
     */
    public function send(string $html, int $maxWait = 5): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'retryable' => false, 'error' => 'Telegram is not configured (TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID)'];
        }

        $attempts = max(1, (int) config('monitoring.telegram.attempts', 3));
        $payload = [
            'chat_id' => config('monitoring.telegram.chat_id'),
            'text' => $html,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        $error = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $response = $this->call('sendMessage', $payload);

            if ($response === null) {
                $error = 'network error / timeout';
            } elseif ($response->successful() && $response->json('ok')) {
                return ['ok' => true, 'retryable' => false, 'error' => null];
            } else {
                $status = $response->status();
                $error = 'HTTP '.$status.': '.$this->scrub((string) $response->json('description', 'no description'));

                // Bad markup: try once more as plain text rather than lose the alert.
                if ($status === 400 && isset($payload['parse_mode']) && str_contains(strtolower($error), 'parse')) {
                    unset($payload['parse_mode']);
                    $payload['text'] = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
                    $attempt--;

                    continue;
                }
                // Wrong token / chat / permissions: retrying cannot help.
                if ($status >= 400 && $status < 500 && $status !== 429) {
                    return ['ok' => false, 'retryable' => false, 'error' => $error];
                }
                if ($status === 429) {
                    $wait = (int) $response->json('parameters.retry_after', 1);
                    if ($wait > $maxWait) {
                        return ['ok' => false, 'retryable' => true, 'error' => $error];
                    }
                    sleep(max(1, $wait));

                    continue;
                }
            }

            if ($attempt < $attempts) {
                usleep($attempt * 500_000); // 0.5 s, 1 s, …
            }
        }

        return ['ok' => false, 'retryable' => true, 'error' => $error];
    }

    /** Raw Bot API call (getMe, getChat…), or null on a network error. */
    public function call(string $method, array $payload = []): ?Response
    {
        try {
            return Http::timeout(max(1, (int) config('monitoring.telegram.timeout', 5)))
                ->connectTimeout(3)
                ->asJson()
                ->post(rtrim((string) config('monitoring.telegram.api_url'), '/').'/bot'.config('monitoring.telegram.bot_token').'/'.$method, $payload);
        } catch (\Throwable) {
            // The exception text contains the request URL, which contains the token: drop it.
            return null;
        }
    }

    /** Remove the bot token from any text before it is logged or shown. */
    public function scrub(string $text): string
    {
        $token = (string) config('monitoring.telegram.bot_token');

        return $token === '' ? $text : str_replace($token, '[token]', $text);
    }
}
