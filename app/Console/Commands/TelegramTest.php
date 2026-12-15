<?php

namespace App\Console\Commands;

use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\AlertSpool;
use App\Monitoring\Severity;
use App\Monitoring\TelegramClient;
use Illuminate\Console\Command;

/** Checks the bot token and channel, and sends a test message. */
class TelegramTest extends Command
{
    protected $signature = 'telegram:test {--samples : Also send one sample of each severity and a recovery}';

    protected $description = 'Verify the Telegram bot can post to the alert channel';

    public function handle(TelegramClient $telegram, AlertManager $alerts, AlertSpool $spool): int
    {
        if (! $telegram->configured()) {
            $this->error('TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID must be set in .env (then php artisan config:cache).');

            return self::FAILURE;
        }

        $me = $telegram->call('getMe');
        if (! $me?->json('ok')) {
            $this->error('Bot token rejected or Telegram unreachable: '.$telegram->scrub((string) ($me?->json('description') ?? 'network error')));

            return self::FAILURE;
        }
        $this->info('Bot: @'.$me->json('result.username'));

        $chat = $telegram->call('getChat', ['chat_id' => config('monitoring.telegram.chat_id')]);
        if (! $chat?->json('ok')) {
            $this->error('Channel not found or the bot is not a member: '.$telegram->scrub((string) ($chat?->json('description') ?? 'network error')));
            $this->line('Add the bot to the channel as an administrator with "Post messages", then try again.');

            return self::FAILURE;
        }
        $this->info('Channel: '.($chat->json('result.title') ?? $chat->json('result.username')).' ('.$chat->json('result.type').')');

        $test = Alert::make('system.test', Severity::Info, 'Test message: Telegram alerts are working', 'console')
            ->field('Server', config('monitoring.server.hostname'))
            ->field('Environment', app()->environment());
        $result = $telegram->send($alerts->format($test));
        if (! $result['ok']) {
            $this->error('Sending failed: '.$result['error']);

            return self::FAILURE;
        }
        $this->info('Test message sent.');

        if ($this->option('samples')) {
            foreach ([Severity::Info, Severity::Warning, Severity::Critical] as $severity) {
                $telegram->send($alerts->format(Alert::make('system.test', $severity, 'Sample '.$severity->value.' alert', 'console')->field('Note', 'Formatting preview only')));
            }
            $telegram->send($alerts->format(Alert::make('system.test', Severity::Info, 'Sample recovery', 'console')->field('Was', 'CRITICAL for 12 min')->asRecovery()));
            $this->info('Samples sent.');
        }

        $this->line('Alerts waiting in spool: '.$spool->count().'   Log: storage/logs/telegram-*.log');

        return self::SUCCESS;
    }
}
