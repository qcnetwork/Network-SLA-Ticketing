/**
 * Penerima data SN modem dari aplikasi Network SLA Ticketing: backup per toko asal.
 *
 * Isinya: satu tab per toko (mis. "Toko A"), satu baris per SN modem. Baris diperbarui setiap kali modem
 * itu berubah (masuk gudang, dikirim ke teknisi, dipasang di pelanggan, retur...), jadi toko asal tetap
 * terlihat walau modem sudah terpasang. Modem lama yang belum dicatat tokonya ada di tab "Tanpa Toko".
 * Kalau toko sebuah SN dikoreksi di aplikasi, barisnya pindah ke tab toko yang benar.
 *
 * Cara pasang (sekali saja):
 *  1. Buat Google Spreadsheet BARU khusus modem (mis. "Modem QC NET - Per Toko"),
 *     terpisah dari spreadsheet gudang.
 *  2. Menu Ekstensi → Apps Script. Hapus isi Code.gs, tempel seluruh file ini.
 *  3. Di aplikasi (login SPV): Pengaturan → Spreadsheet Modem → klik Simpan walau URL masih kosong,
 *     agar kode rahasia muncul. Salin kode itu ke SECRET di bawah.
 *  4. Simpan skrip, lalu Deploy → New deployment → Select type: Web app
 *       Execute as: Me    ·    Who has access: Anyone
 *     Izinkan aksesnya, lalu salin "Web app URL" (berakhiran /exec).
 *  5. Tempel URL itu di Pengaturan aplikasi, Simpan, lalu klik "Tes & Kirim Semua Modem".
 *
 * Kalau skrip ini diubah, buat versi baru: Deploy → Manage deployments → Edit → Version: New version.
 * URL tetap sama.
 */
const SECRET = 'TEMPEL_KODE_RAHASIA_DARI_APLIKASI';

const HEADER = ['SN', 'MAC', 'Kode', 'Tipe Modem', 'Tanggal Masuk', 'Catatan Batch', 'Status', 'Posisi Sekarang', 'Teknisi / Pemegang', 'Tiket', 'Tanggal Keluar', 'Keterangan', 'Diperbarui'];
const KEYS = ['sn', 'mac', 'kode', 'tipe', 'masuk', 'catatan', 'status', 'posisi', 'teknisi', 'tiket', 'keluar', 'keterangan'];
const TEXT = ['SN', 'MAC', 'Kode', 'Tiket', 'Tanggal Masuk', 'Tanggal Keluar'];

function doPost(e) {
  const lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    const body = JSON.parse(e.postData.contents);
    if (body.secret !== SECRET) {
      return reply({ ok: false, error: 'Kode rahasia tidak cocok' });
    }
    if (body.ping) {
      return reply({ ok: true });
    }
    if (body.units) {
      writeUnits(SpreadsheetApp.getActiveSpreadsheet(), body.units);
    }
    return reply({ ok: true });
  } catch (err) {
    return reply({ ok: false, error: String(err) });
  } finally {
    lock.releaseLock();
  }
}

// Each SN has one row, on its shop's tab: updated where it is, added when new, moved when the shop changed.
function writeUnits(book, units) {
  const now = new Date();
  const where = indexSerials(book);
  const removals = new Map(); // sheet name → row numbers to delete
  const added = new Map(); // sheet name → rows to append

  units.forEach((u) => {
    const values = KEYS.map((k) => cell(u[k])).concat([now]);
    const found = where.get(String(u.sn));
    if (found && found.sheet === u.toko) {
      book.getSheetByName(found.sheet).getRange(found.row, 1, 1, HEADER.length).setValues([values]);
      return;
    }
    if (found) {
      if (!removals.has(found.sheet)) removals.set(found.sheet, []);
      removals.get(found.sheet).push(found.row);
    }
    if (!added.has(u.toko)) added.set(u.toko, []);
    added.get(u.toko).push(values);
  });

  // Bottom rows first, so the row numbers above stay right.
  removals.forEach((rows, name) => {
    const sheet = book.getSheetByName(name);
    rows.sort((a, b) => b - a).forEach((row) => sheet.deleteRow(row));
  });
  added.forEach((rows, name) => {
    const sheet = tab(book, name);
    sheet.getRange(sheet.getLastRow() + 1, 1, rows.length, HEADER.length).setValues(rows);
  });
}

// Where every SN already sits, across the shop tabs (any tab whose header starts with SN, MAC).
function indexSerials(book) {
  const where = new Map();
  book.getSheets().forEach((sheet) => {
    const last = sheet.getLastRow();
    if (last < 1 || sheet.getLastColumn() < 2) return;
    const head = sheet.getRange(1, 1, 1, 2).getValues()[0];
    if (head[0] !== 'SN' || head[1] !== 'MAC') return;
    if (last > 1) {
      sheet.getRange(2, 1, last - 1, 1).getValues().forEach((r, i) => where.set(String(r[0]), { sheet: sheet.getName(), row: i + 2 }));
    }
  });
  return where;
}

function tab(book, name) {
  let sheet = book.getSheetByName(name);
  if (!sheet) {
    sheet = book.insertSheet(name);
    // A sheet starts with one empty "Sheet1"; drop it once there is a real tab.
    const blank = book.getSheetByName('Sheet1') || book.getSheetByName('Sheet 1');
    if (blank && blank.getLastRow() === 0 && book.getSheets().length > 1) {
      book.deleteSheet(blank);
    }
  }
  if (sheet.getLastRow() === 0) {
    sheet.appendRow(HEADER);
    sheet.setFrozenRows(1);
    sheet.getRange(1, 1, 1, HEADER.length).setFontWeight('bold').setBackground('#ede9fe');
    // SNs, MACs and dates stay text, so "0012", "1E10" or a date are not changed by the sheet.
    TEXT.forEach((h) => sheet.getRange(1, HEADER.indexOf(h) + 1, sheet.getMaxRows(), 1).setNumberFormat('@'));
  }
  return sheet;
}

// Text typed in the app that starts like a formula is kept as plain text.
function cell(value) {
  if (value === null || value === undefined) {
    return '';
  }
  return typeof value === 'string' && /^[=+\-@]/.test(value) ? "'" + value : value;
}

function reply(data) {
  return ContentService.createTextOutput(JSON.stringify(data)).setMimeType(ContentService.MimeType.JSON);
}
