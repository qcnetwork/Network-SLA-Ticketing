<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public const DEFAULTS = [
        'bot_token' => '',
        'chat_id' => '',
        // Forum topic (message_thread_id) for ticket notifications; blank posts to the group's general chat.
        'log_topic_id' => '',
        // Forum topic for the daily master list; blank turns the list off.
        'list_topic_id' => '',
        // Today's master list message, kept by TelegramTicketList.
        'ticket_list_message_id' => '',
        'ticket_list_date' => '',
        // Bot commands: Telegram sends the secret with every webhook call so the endpoint can tell it apart from anyone else.
        'webhook_secret' => '',
        'webhook_url' => '',
        'notify_on_new_ticket' => '1',
        'notify_on_status_change' => '1',
        'cs_phone' => '6281234567890',
        // Google Sheet mirror of the warehouse: the Apps Script web app URL and the secret it checks.
        'sheets_url' => '',
        'sheets_secret' => '',
        // The modem spreadsheet: a Google Sheet of its own, one tab per shop, one row per modem SN.
        'modem_sheets_url' => '',
        'modem_sheets_secret' => '',
        // Standing text of the technicians' daily work assignment, edited on its own page.
        'assignment_notice' => 'All Tim wajib mengirim RESUME pekerjaan di grup resume pekerjaan',
        // The teams on the team board, as JSON; see WorkAssignmentService.
        'assignment_teams' => '[]',
        'assignment_notes' => "1. Jangan lupa untuk Absen Pagi-Sore dan dokumentasi sesuai sop.\n2. Jika visit pencabutan alat sekalian ditawarkan promo terbaru.\n3. Untuk aktivasi kembali update di Grup PSB",
    ];

    /**
     * @return array<string, string>
     */
    public static function values(): array
    {
        return array_merge(self::DEFAULTS, static::query()->pluck('value', 'key')->all());
    }

    public static function read(string $key): ?string
    {
        return static::query()->find($key)?->value ?? self::DEFAULTS[$key] ?? null;
    }

    public static function write(array $values): void
    {
        foreach ($values as $key => $value) {
            static::query()->updateOrCreate(['key' => $key], ['value' => (string) $value]);
        }
    }
}
