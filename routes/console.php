<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tickets:auto-close')->hourly()->withoutOverlapping();
Schedule::command('tickets:remind-confirmations')->twiceDaily(9, 21);
// Start each day's master list message even before the first ticket changes.
Schedule::command('tickets:telegram-list')->dailyAt('00:01');
Schedule::command('db:backup')->dailyAt('23:30')->withoutOverlapping();
// Catches up stock movements the Google Sheet missed while it or the internet was down.
Schedule::command('inventory:sync-sheet')->everyFiveMinutes()->withoutOverlapping();
// The same for the modem spreadsheet (one row per modem SN, a tab per shop).
Schedule::command('inventory:sync-modem-sheet')->everyFiveMinutes()->withoutOverlapping();
// Removed devices still with a technician past the deadline: the warehouse is reminded, once a day per device.
Schedule::command('removed-devices:remind')->hourly()->withoutOverlapping();
// Catches up customer changes the GIS missed while it was down.
Schedule::command('customers:push-gis')->everyMinute()->withoutOverlapping();
// Retries ticket events the NETA Telegram bot has not accepted yet.
Schedule::command('neta:deliver')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => DB::table('neta_deliveries')->where('created_at', '<', now()->subDays(30))->delete())
    ->daily()->name('prune-neta-deliveries');
// The bell only shows the latest few; read notices older than a month are just weight.
Schedule::call(fn () => DB::table('notifications')->whereNotNull('read_at')->where('created_at', '<', now()->subDays(30))->delete())
    ->daily()->name('prune-read-notifications');
// Expired shares already grant nothing; this only keeps the table small.
Schedule::call(fn () => DB::table('ticket_shares')->where('expires_at', '<', now())->delete())
    ->daily()->name('prune-expired-ticket-shares');
