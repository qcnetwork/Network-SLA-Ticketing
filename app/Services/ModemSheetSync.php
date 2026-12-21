<?php

namespace App\Services;

use App\Models\ItemCategory;
use App\Models\SerialUnit;
use App\Models\Setting;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the modem spreadsheet (a Google Sheet of its own, apart from the warehouse one) as a backup of every
 * modem SN: one tab per shop it was bought at, one row per SN, rewritten whenever the unit changes (received,
 * sent to a technician, installed at a customer, returned...). The sheet side is a small Apps Script web app
 * (docs/google-sheets-modem.gs) that checks the shared secret and moves a row when its shop is corrected.
 *
 * A unit is marked once its row is in the sheet; any later change to it clears the mark (see SerialUnit), so
 * nothing is lost while Google or the internet is down: the next push, every few minutes, sends what is left.
 */
class ModemSheetSync
{
    private const BATCH = 300;

    public function enabled(): bool
    {
        return filled(Setting::read('modem_sheets_url')) && filled(Setting::read('modem_sheets_secret'));
    }

    /**
     * Send what is pending once the response has gone out, so the page does not wait for Google.
     */
    public function queue(): void
    {
        if ($this->enabled()) {
            defer(fn () => $this->push(), 'modem-sheet-sync', always: true);
        }
    }

    /**
     * Send every modem whose row is out of date. Returns how many were sent.
     */
    public function push(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $lock = Cache::lock('modem-sheet-sync', 120);
        if (! $lock->get()) {
            return 0;
        }

        $sent = 0;
        try {
            $modems = ItemCategory::modemIds();
            // Walk forward by id: a unit changed while it was being sent stays pending for the next push.
            $after = 0;
            while (($units = $this->pending($modems)->where('serial_units.id', '>', $after)->limit(self::BATCH)->get())->isNotEmpty()) {
                $after = $units->last()->id;
                $this->post(['units' => $units->map(fn (SerialUnit $unit) => $this->row($unit))->all()]);
                // Only the rows sent as they were: a unit changed meanwhile keeps its newer state pending.
                foreach ($units as $unit) {
                    SerialUnit::query()->whereKey($unit->id)->where('updated_at', $unit->updated_at)->update(['modem_sheet_synced_at' => now()]);
                }
                $sent += $units->count();
            }

            return $sent;
        } catch (Throwable $e) {
            Log::warning('Sinkron Spreadsheet Modem gagal, dicoba lagi nanti', ['error' => $e->getMessage()]);

            return $sent;
        } finally {
            $lock->release();
        }
    }

    /**
     * Mark every modem as out of date so the next push rewrites all their rows, e.g. after the sheet was set up
     * or rows were deleted by hand.
     */
    public function resendAll(): int
    {
        return $this->modems(ItemCategory::modemIds())->update(['modem_sheet_synced_at' => null]);
    }

    /** A test call: the script answers without touching the sheet. */
    public function ping(): void
    {
        $this->post(['ping' => true]);
    }

    public function pendingCount(): int
    {
        return $this->pending(ItemCategory::modemIds())->count();
    }

    /**
     * The tab a unit's row lives on: its shop's name, made safe for a sheet name.
     */
    public static function tabName(?Supplier $supplier): string
    {
        $name = trim(preg_replace('/[\[\]*?\/\\\\:]+/', ' ', (string) $supplier?->name));

        return mb_substr(preg_replace('/\s+/', ' ', $name), 0, 90) ?: Supplier::NO_SUPPLIER;
    }

    private function modems(array $categoryIds): Builder
    {
        return SerialUnit::query()->whereHas('item', fn (Builder $item) => $item->whereIn('item_category_id', $categoryIds));
    }

    private function pending(array $categoryIds): Builder
    {
        return $this->modems($categoryIds)->whereNull('modem_sheet_synced_at')
            ->with(['item', 'supplier', 'warehouse.user', 'ticket', 'usage', 'sale', 'convertedTo'])
            ->oldest('id');
    }

    private function post(array $payload): array
    {
        $response = Http::timeout(30)->acceptJson()
            ->post((string) Setting::read('modem_sheets_url'), ['secret' => (string) Setting::read('modem_sheets_secret')] + $payload);
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ($body['ok'] ?? false) !== true) {
            throw new \RuntimeException(is_array($body) && isset($body['error'])
                ? "Spreadsheet Modem menolak: {$body['error']}"
                : "Spreadsheet Modem tidak merespons dengan benar (HTTP {$response->status()}). Cek URL Web App dan aksesnya (Anyone).");
        }

        return $body;
    }

    /**
     * One modem as its sheet row: what it is, where it was bought, and where it is now.
     *
     * @return array<string, string>
     */
    public function row(SerialUnit $unit): array
    {
        $idle = $unit->warehouse_id !== null;
        $destination = $unit->destination();

        return [
            'toko' => self::tabName($unit->supplier),
            'sn' => $unit->serial_number,
            'mac' => $unit->formattedMac() ?? '',
            'kode' => $unit->item->code,
            'tipe' => $unit->item->name,
            'masuk' => ($unit->received_at ?? $unit->created_at)?->format('Y-m-d') ?? '',
            'catatan' => $unit->purchase_note ?? '',
            'status' => match (true) {
                $idle && $unit->warehouse?->isMain() => 'Di Gudang Utama',
                $idle => 'Dipegang teknisi',
                default => SerialUnit::DESTINATIONS[$destination] ?? '',
            },
            'posisi' => $unit->placeName(),
            'teknisi' => ($idle ? $unit->warehouse?->user?->name : $unit->holder_name) ?? '',
            'tiket' => $unit->ticket?->ticket_number ?? '',
            'keluar' => $idle ? '' : ($unit->taken_at?->format('Y-m-d') ?? ''),
            'keterangan' => collect([$destination === 'retur' ? $unit->condition : null, $unit->notes])->filter()->implode(' · '),
        ];
    }
}
