<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerMaterial;
use App\Models\SerialUnit;
use App\Models\UnassignedOnu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Puts the modem SNs registered on the OLTs ("SN ALL OLT ZTE.xlsx", sheet "Semua ONU") at their customers in
 * Gudang Pelanggan. The OLT only knows a typed name, so an SN is recorded by itself only when that name is
 * exactly one customer's (ignoring letter case, spaces and punctuation). Names that are merely alike often are
 * different people in the same village, so those go to a review list with the closest customers.
 *
 * The review list, once checked, is imported the same way: it has an "ID Pelanggan" column, and each row with
 * an ID there is recorded at that customer; rows left empty are skipped. Running either file again is safe.
 */
class OnuImport
{
    private const SURE_SCORE = 93;

    private const SURE_LEAD = 5;

    private const REVIEW_HEADER = ['ID Pelanggan', 'Nama', 'SN', 'Alasan', 'Dasar Saran', 'Kandidat 1', 'Kandidat 2', 'Kandidat 3', 'OLT', 'PON', 'No ONU', 'Status', 'Merk'];

    /** @var array<string, Customer> by lower-case ID */
    private array $byCode = [];

    /** @var array<string, list<Customer>> by name key */
    private array $byName = [];

    private CustomerNameMatcher $names;

    public function __construct(private CustomerMaterialService $materials) {}

    /**
     * @param  bool  $listOnly  only fill the list of SNs to pair by hand; record nothing at customers
     * @return array{rows: int, invalid: int, stale: int, already: int, imported: int, empty: int, listed: int, reviewed: bool, review: list<array<string, mixed>>}
     */
    public function import(string $file, bool $dryRun = false, ?Carbon $date = null, bool $listOnly = false): array
    {
        [$rows, $unsure] = $this->rows($file);
        $reviewed = array_key_exists('ID Pelanggan', $rows[0] ?? []);
        $report = ['rows' => count($rows), 'invalid' => 0, 'stale' => 0, 'already' => 0, 'imported' => 0, 'empty' => 0, 'listed' => 0, 'reviewed' => $reviewed, 'review' => []];

        $directory = Customer::query()->get(['id', 'code', 'name', 'address']);
        $this->byCode = $directory->keyBy(fn (Customer $customer) => mb_strtolower(trim($customer->code)))->all();
        $this->names = new CustomerNameMatcher($directory);
        $installed = CustomerMaterial::query()->installed()->whereNotNull('serial_number')->get(['customer_code', 'serial_number']);
        $holderOf = $installed->mapWithKeys(fn ($m) => [SerialUnit::normalizeSerial($m->serial_number) => mb_strtolower($m->customer_code)])->all();
        $deviceOf = $installed->mapWithKeys(fn ($m) => [mb_strtolower($m->customer_code) => $m->serial_number])->all();
        $units = SerialUnit::query()->with('item')->get()->keyBy(fn (SerialUnit $unit) => SerialUnit::normalizeSerial($unit->serial_number));

        $bySerial = [];
        foreach ($rows as $row) {
            $row['SN'] = SerialUnit::normalizeSerial((string) ($row['SN'] ?? ''));
            if ($reviewed && trim((string) $row['ID Pelanggan']) === '') {
                $report['empty']++;
            } elseif (! preg_match('/^[A-Z0-9]{8,20}$/', $row['SN'])) {
                $report['invalid']++;
            } else {
                $bySerial[$row['SN']][] = $row;
            }
        }

        $matched = [];
        foreach ($bySerial as $sn => $same) {
            $sn = (string) $sn;
            $who = fn (array $row) => $reviewed ? mb_strtolower(trim((string) $row['ID Pelanggan'])) : $this->names->key($row['Nama']);
            // One modem is in one place: where it is online now; its other registrations are left-overs.
            $online = $reviewed ? [] : array_values(array_filter($same, $this->online(...)));
            $candidates = $online ?: $same;
            if (count(array_unique(array_map($who, $candidates))) > 1) {
                foreach ($candidates as $row) {
                    $report['review'][] = $this->review($row, 'SN sama dipakai lebih dari satu nama');
                }
                $report['stale'] += count($same) - count($candidates);

                continue;
            }
            $report['stale'] += count($same) - 1;
            $row = $candidates[0];

            $customers = $reviewed ? array_filter([$this->byCode[$who($row)] ?? null]) : $this->names->exact($row['Nama']);
            $customer = count($customers) === 1 ? reset($customers) : null;
            $code = $customer ? mb_strtolower(trim($customer->code)) : null;

            if (isset($holderOf[$sn])) {
                if ($code === null || $holderOf[$sn] === $code) {
                    $report['already']++;
                } else {
                    $report['review'][] = $this->review($row, "SN sudah tercatat di pelanggan {$holderOf[$sn]}");
                }
            } elseif ($units->get($sn)?->warehouse_id !== null) {
                $report['review'][] = $this->review($row, 'SN masih tercatat di stok gudang / teknisi');
            } elseif (! $customer) {
                $report['review'][] = $this->review($row, match (true) {
                    $reviewed => "ID Pelanggan {$row['ID Pelanggan']} tidak ada",
                    $customers !== [] => 'Nama ini dimiliki lebih dari satu pelanggan',
                    default => 'Nama tidak sama persis',
                }, suggest: ! $reviewed);
            } elseif (isset($deviceOf[$code])) {
                // Known from a ticket or an earlier import: whether this is a second modem is for a person to say.
                $report['review'][] = $this->review($row, "Pelanggan sudah punya SN {$deviceOf[$code]}");
            } else {
                $matched[$code][] = $row;
            }
        }

        $install = [];
        foreach ($matched as $code => $devices) {
            $code = (string) $code;
            if (! $reviewed && count($devices) > 1) {
                $online = array_filter($devices, $this->online(...));
                foreach ($devices as $row) {
                    if (count($online) === 1 && $row === reset($online)) {
                        $install[] = [$code, $row];
                    } else {
                        $report['review'][] = $this->review($row, 'Pelanggan ini punya lebih dari satu SN di OLT');
                    }
                }

                continue;
            }
            foreach ($devices as $row) {
                $install[] = [$code, $row];
            }
        }
        if ($listOnly) {
            $install = [];
        }
        $report['imported'] = count($install);
        $this->prefill($report['review'], array_fill_keys(array_column($install, 0), true) + $deviceOf);

        // What no customer could be told for is paired by hand in the application.
        $list = $this->toPair([...$unsure, ...$report['review']]);
        $report['listed'] = count($list);

        if (! $dryRun) {
            $date ??= today();
            DB::transaction(function () use ($install, $units, $date, $list) {
                foreach (array_chunk($list, 300) as $batch) {
                    UnassignedOnu::query()->upsert($batch, ['serial_number'], ['name', 'olt', 'pon', 'onu_number', 'status', 'online', 'brand', 'suggested_code', 'reason']);
                }
                foreach ($install as [$code, $row]) {
                    $merk = trim((string) ($row['Merk'] ?? ''));
                    $this->materials->recordFromOlt($this->byCode[$code], $row['SN'], trim("Modem / ONT {$merk}"),
                        trim("{$row['OLT']} {$row['PON']}:{$row['No ONU']}"), $units->get($row['SN']), $date);
                }
            });
        }

        return $report;
    }

    /**
     * The review list as a workbook: fill or correct "ID Pelanggan", then import that file.
     *
     * @param  list<array<string, mixed>>  $review
     */
    public function writeReview(array $review, string $path): void
    {
        // Filled in suggestions first, then the likeliest.
        usort($review, fn ($a, $b) => [$b['ID Pelanggan'] !== '', $b['score']] <=> [$a['ID Pelanggan'] !== '', $a['score']]);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Cek Nama');
        foreach ([self::REVIEW_HEADER, ...array_map(fn ($row) => array_map(fn ($column) => $row[$column] ?? '', self::REVIEW_HEADER), $review)] as $y => $cells) {
            foreach ($cells as $x => $value) {
                // As text: an ID such as 2026.10 must not turn into a number.
                $sheet->setCellValueExplicit([$x + 1, $y + 1], (string) $value, DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:M1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach ([20, 34, 18, 40, 24, 60, 60, 60, 18, 10, 9, 12, 14] as $x => $width) {
            $sheet->getColumnDimensionByColumn($x + 1)->setWidth($width);
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private function online(array $row): bool
    {
        return mb_strtolower(trim((string) ($row['Status'] ?? ''))) === 'working';
    }

    /** @return array<string, mixed> */
    private function review(array $row, string $reason, bool $suggest = false): array
    {
        $found = $this->names->closest((string) $row['Nama']);
        $review = ['ID Pelanggan' => '', 'Alasan' => $reason, 'score' => $found[0][0] ?? 0, 'suggest' => null, 'basis' => '', 'Dasar Saran' => ''] + $row;
        foreach ($found as $i => [$score, $customer]) {
            $review['Kandidat '.($i + 1)] = "{$customer->code} | {$customer->name} | {$score}%".($customer->address ? " | {$customer->address}" : '');
        }
        if ($suggest) {
            $alike = $found && $found[0][0] >= self::SURE_SCORE && $found[0][0] - ($found[1][0] ?? 0) >= self::SURE_LEAD ? $found[0][1] : null;
            $same = $this->names->withSameWords((string) $row['Nama']);
            $worded = count($same) === 1 ? $same[0] : null;
            // When the two ways of looking point at different people, neither is worth suggesting.
            if (! $alike || ! $worded || $alike->is($worded)) {
                $review['suggest'] = ($worded ?? $alike)?->code;
                $review['basis'] = $worded ? 'Semua kata cocok dengan nama / alamat' : 'Ejaan nama hampir sama';
            }
            if ($review['suggest'] !== null && $worded && ! ($found && $found[0][1]->is($worded))) {
                // Show who is suggested first, also when others are spelled more alike.
                $others = array_values(array_filter($found, fn ($candidate) => ! $candidate[1]->is($worded)));
                $review['Kandidat 1'] = trim("{$worded->code} | {$worded->name} | {$worded->address}", ' |');
                foreach (array_slice($others, 0, 2) as $i => [$score, $customer]) {
                    $review['Kandidat '.($i + 2)] = "{$customer->code} | {$customer->name} | {$score}%".($customer->address ? " | {$customer->address}" : '');
                }
            }
        }

        return $review;
    }

    /**
     * Fill in the ID where one customer is clearly the closest, unless they have a modem already or two rows
     * point at them. Still only a suggestion: nothing is recorded until the checked file is imported.
     *
     * @param  list<array<string, mixed>>  $review
     * @param  array<string, mixed>  $taken
     */
    private function prefill(array &$review, array $taken): void
    {
        $times = array_count_values(array_map(mb_strtolower(...), array_filter(array_column($review, 'suggest'))));
        foreach ($review as &$row) {
            $code = mb_strtolower((string) $row['suggest']);
            if ($code !== '' && ! isset($taken[$code]) && $times[$code] === 1) {
                $row['ID Pelanggan'] = $row['suggest'];
                $row['Dasar Saran'] = $row['basis'];
            }
        }
    }

    /**
     * Rows as the list of SNs to pair keeps them, one per SN: the registration that is online when there is one.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function toPair(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $sn = SerialUnit::normalizeSerial((string) $row['SN']);
            if (! preg_match('/^[A-Z0-9]{8,20}$/', $sn) || (isset($list[$sn]) && ! $this->online($row))) {
                continue;
            }
            $suggested = trim((string) ($row['ID Pelanggan'] ?? '')) ?: trim((string) ($row['ID Pelanggan Saran'] ?? ''));
            $list[$sn] = [
                'serial_number' => $sn,
                'name' => mb_substr(trim((string) $row['Nama']), 0, 191),
                'olt' => trim((string) $row['OLT']) ?: null,
                'pon' => trim((string) $row['PON']) ?: null,
                'onu_number' => trim((string) $row['No ONU']) ?: null,
                'status' => trim((string) ($row['Status'] ?? '')) ?: null,
                'online' => $this->online($row),
                'brand' => trim((string) ($row['Merk'] ?? '')) ?: null,
                'suggested_code' => ($this->byCode[mb_strtolower($suggested)] ?? null)?->code,
                'reason' => mb_substr((string) ($row['Alasan'] ?? $row['Kenapa Ragu'] ?? ''), 0, 191) ?: null,
            ];
        }

        return array_values($list);
    }

    /**
     * The rows to match, and those already known to be unsure: the "Ragu" and "Tidak Ketemu" sheets of a matching
     * result. A "Ragu" row marked YA has been checked by a person, so its suggestion counts as its ID.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function rows(string $file): array
    {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $book = $reader->load($file);
        $rows = $this->sheetRows($book->getSheetByName('Semua ONU') ?? $book->getSheet(0), $file);
        $unsure = [];
        foreach (['Ragu', 'Tidak Ketemu'] as $name) {
            foreach (($sheet = $book->getSheetByName($name)) ? $this->sheetRows($sheet, $file) : [] as $row) {
                if (mb_strtoupper(trim((string) ($row['Benar? (isi YA)'] ?? ''))) === 'YA') {
                    $rows[] = ['ID Pelanggan' => $row['ID Pelanggan Saran']] + $row;
                } else {
                    $unsure[] = $row;
                }
            }
        }

        return [$rows, $unsure];
    }

    /** @return list<array<string, mixed>> */
    private function sheetRows(Worksheet $sheet, string $file): array
    {
        $grid = $sheet->toArray(null, false, false, false);
        $header = array_map(fn ($cell) => trim((string) $cell), array_shift($grid) ?? []);
        if (array_diff(['Nama', 'SN', 'OLT', 'PON', 'No ONU'], $header)) {
            throw new RuntimeException('Kolom Nama / SN / OLT / PON / No ONU tidak ditemukan di '.basename($file));
        }

        return array_values(array_map(fn ($cells) => array_combine($header, $cells),
            array_filter($grid, fn ($cells) => array_filter($cells, fn ($cell) => $cell !== null && $cell !== '') !== [])));
    }
}
