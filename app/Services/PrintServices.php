<?php

namespace App\Services;

use App\Models\BranchModel;
use App\Models\DayShiftDetailModel;
use App\Models\MasterBranchPosPrintReportSettingModel;
use App\Models\MasterTableSectionPrintCategorySettingModel;
use App\Models\MasterVisitPurposeModel;
use App\Models\SessionModel;
use App\Models\SettingModel;
use App\Models\StationModel;
use App\Models\TableModel;
use App\Models\DaySiftModel;
use App\Models\TableSectionModel;
use App\Models\TerminalModel;
use App\Models\TrOrderDetailPackageModel;
use App\Models\TrOrderModel;
use App\Models\TrPaymentModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use \Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use \Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use \Mike42\Escpos\Printer;
use \Mike42\Escpos\EscposImage;

class PrintServices
{
  // ResolveFlagInclusiveTax: flag_inclusive_tax di tr_order (invariant per order) baru ada
  // sejak migration 2026_08_09_000003 -- order yang dibuat SEBELUM itu kolomnya NULL. Buat
  // reprint order lama, fallback baca dari baris tr_order_detail pertama order itu (bukan
  // diasumsikan true/false) supaya struk lama tetap akurat.
  public static function ResolveFlagInclusiveTax($data_order): ?bool
  {
    if ($data_order->flag_inclusive_tax !== null) {
      return (bool) $data_order->flag_inclusive_tax;
    }
    $fallback = DB::table('tr_order_detail')
      ->where('order_number', $data_order->order_number)
      ->whereNull('cancel_at')
      ->value('flag_inclusive_tax');
    return $fallback === null ? null : (bool) $fallback;
  }

  // GetTaxBreakdownByType: SUM(qty*tax_amount) per tax_type (PB1/VAT/dst) buat 1 order_number,
  // gabungan tr_order_detail + tr_order_detail_package. Beda dari flag_inclusive_tax,
  // tax_type itu SUMBERNYA per-item (mr_item.tax_type) jadi 1 order bisa campur beberapa
  // tax_type -- dipakai buat breakdown pajak di struk order exclusive-tax.
  public static function GetTaxBreakdownByType(string $order_number): array
  {
    $rows = DB::select("
      SELECT tax_type, SUM(tax_amount) AS tax_amount FROM (
        SELECT trod.tax_type, trod.qty * trod.tax_amount AS tax_amount
        FROM tr_order_detail trod
        WHERE trod.order_number = ? AND trod.cancel_at IS NULL
        UNION ALL
        SELECT trodp.tax_type, (trod.qty * trodp.qty) * trodp.tax_amount AS tax_amount
        FROM tr_order_detail_package trodp
        JOIN tr_order_detail trod ON trod.ulid = trodp.tr_order_detail_ulid
        WHERE trod.order_number = ? AND trod.cancel_at IS NULL
      ) combined
      WHERE tax_type IS NOT NULL
      GROUP BY tax_type
    ", [$order_number, $order_number]);

    $breakdown = [];
    foreach ($rows as $row) {
      if ($row->tax_amount > 0) {
        $breakdown[strtoupper($row->tax_type)] = $row->tax_amount;
      }
    }
    return $breakdown;
  }

  // GetServiceChargeBreakdown: SUM(qty*service_charge_amount) per service_charge_rate buat 1
  // order_number, gabungan tr_order_detail + tr_order_detail_package -- SAMA POLA PERSIS
  // GetTaxBreakdownByType() di atas. GROUP BY service_charge_rate (BUKAN service_charge_id,
  // BUKAN JOIN ke mr_tax) -- keputusan user: label breakdown dibentuk dari rate-nya langsung
  // ("Service Charge (5%)"), gak perlu nama asli dari master, jadi gak perlu JOIN tambahan.
  // 1 order BISA punya >1 rate berbeda (misal campur visit purpose dine-in/delivery dengan rate
  // service charge beda) -- breakdown ini yang bikin itu kelihatan per baris di struk.
  public static function GetServiceChargeBreakdown(string $order_number): array
  {
    $rows = DB::select("
      SELECT service_charge_rate, SUM(service_charge_amount) AS service_charge_amount FROM (
        SELECT trod.service_charge_rate, trod.qty * trod.service_charge_amount AS service_charge_amount
        FROM tr_order_detail trod
        WHERE trod.order_number = ? AND trod.cancel_at IS NULL
        UNION ALL
        SELECT trodp.service_charge_rate, (trod.qty * trodp.qty) * trodp.service_charge_amount AS service_charge_amount
        FROM tr_order_detail_package trodp
        JOIN tr_order_detail trod ON trod.ulid = trodp.tr_order_detail_ulid
        WHERE trod.order_number = ? AND trod.cancel_at IS NULL
      ) combined
      WHERE service_charge_rate IS NOT NULL AND service_charge_rate > 0
      GROUP BY service_charge_rate
    ", [$order_number, $order_number]);

    $breakdown = [];
    foreach ($rows as $row) {
      if ($row->service_charge_amount > 0) {
        $label = 'Service Charge (' . rtrim(rtrim(number_format($row->service_charge_rate, 2), '0'), '.') . '%)';
        $breakdown[$label] = $row->service_charge_amount;
      }
    }
    return $breakdown;
  }

  // Lebar (px) logo header branch di struk -- SATU sumber untuk PrintPayment(), PrintTopup(), dan
  // PrintTest() (tes print thermal), supaya ukuran logo di tes print SELALU sama dengan yang
  // dipakai di print payment (tujuan tes: mengetahui ukuran logo sebenarnya di struk).
  public const LOGO_PRINT_WIDTH = 180;

  // resizeGambar: return TRUE kalau berhasil (2026-11-26) -- sebelumnya return null saat
  // berhasil dan string error saat gagal, dan semua pemanggil mengabaikan return-nya, jadi
  // gambar yang gagal di-resize (mis. format WebP/GIF) tetap lanjut memuat file output LAMA
  // (logo_resize.png sisa sebelumnya) dan yang tercetak logo basi. Pemanggil sekarang harus
  // mengecek `=== true`. Return string = pesan error (perilaku lama tidak berubah).
  public static function resizeGambar($source = "", $newWidth = 150, $outputPath = "logo_resize.png")
  {
    if ($source == "" || !file_exists($source)) {
      return "Gambar tidak ditemukan";
    }

    $imageInfo = @getimagesize($source);
    if ($imageInfo === false) {
      return "File bukan gambar yang valid";
    }
    list($width, $height, $type) = $imageInfo;

    switch ($type) {
      case IMAGETYPE_PNG:
        $img = imagecreatefrompng($source);
        break;
      case IMAGETYPE_JPEG:
        $img = imagecreatefromjpeg($source);
        break;
      default:
        return "Format tidak didukung";
    }

    $newHeight = max(1, (int) round(($height / $width) * $newWidth));

    $resized = imagecreatetruecolor($newWidth, $newHeight);
    $white = imagecolorallocate($resized, 255, 255, 255);
    imagefill($resized, 0, 0, $white);

    imagecopyresampled(
      $resized,
      $img,
      0,
      0,
      0,
      0,
      $newWidth,
      $newHeight,
      $width,
      $height
    );

    $saved = imagepng($resized, $outputPath);

    imagedestroy($img);
    imagedestroy($resized);

    return $saved ? true : "Gagal menyimpan gambar hasil resize";
  }

  public static function line(string $left, string $right, int $width = 0)
  {
    $leftWidth = $width - strlen($right);
    return $left . str_pad($right, $leftWidth, " ", STR_PAD_LEFT) . "\n";
  }

  public static function threeline($qty, string $item, string $harga, int $width = 0)
  {
    // bagi lebar jadi 3 bagian
    $col1Width = 6;
    $col3Width = 10;
    $col2Width = $width - ($col1Width + $col3Width);

    return
      str_pad($qty, $col1Width) .
      str_pad($item, $col2Width, ' ', STR_PAD_RIGHT) .
      str_pad($harga, $col3Width, ' ', STR_PAD_LEFT) . "\n";
  }
  static function kirikakan(string $kiri, string $kanan, int $width)
  {
    $col1Width = 6;
    $col3Width = 10;
    $col2Width = $width - ($col1Width + $col3Width);
    return
      str_pad($kiri, $col2Width + $col1Width, ' ', STR_PAD_RIGHT) .
      str_pad($kanan, $col3Width, ' ', STR_PAD_LEFT) . "\n";
  }

  // fitLabel (2026-11-24): potong NAMA supaya "<indent><nama><suffix>" muat di kolom kiri kirikakan()
  // (lebar printer - 10 kolom angka, disisakan 1 spasi pemisah) -- kirikakan() sendiri TIDAK memotong,
  // nama yang kepanjangan bikin kolom angka terdorong keluar baris. Nama dipotong dan diakhiri ".."
  // (suffix mis. " (3)" tetap utuh supaya qty tidak hilang). Sengaja fungsi terpisah, BUKAN mengubah
  // kirikakan(), supaya struk lain yang memakai kirikakan() tidak ikut berubah.
  //
  // Printer sangat sempit (mis. 20 kolom): kalau awalan + suffix saja sudah menyisakan < 3 huruf untuk
  // nama, awalan DISUSUTKAN dulu (spasi di depan dikurangi satu-satu, lalu "- " dibuang) sebelum nama
  // dipotong. Hasil akhir dijamin tidak lebih panjang dari kolom kiri (lebar - 11).
  public static function fitLabel(string $indent, string $name, string $suffix, int $width): string
  {
    $maxLabel = max(1, $width - 10 - 1);
    while ($indent !== '' && $maxLabel - strlen($indent) - strlen($suffix) < 3) {
      $indent = $indent[0] === ' ' ? substr($indent, 1) : '';
    }
    $room = max(1, $maxLabel - strlen($indent) - strlen($suffix));
    if (mb_strlen($name) > $room) {
      $name = $room > 2 ? mb_substr($name, 0, $room - 2) . '..' : mb_substr($name, 0, $room);
    }
    $label = $indent . $name . $suffix;
    return strlen($label) > $maxLabel ? substr($label, 0, $maxLabel) : $label;
  }

  public static function threeline2($qty, string $item, string $harga, int $width = 0)
  {
    // bagi lebar jadi 3 bagian
    $col1Width = 0;
    $col3Width = 12;
    $col2Width = $width - ($col1Width + $col3Width);

    return
      str_pad($qty, $col1Width) .
      str_pad($item, $col2Width, ' ', STR_PAD_LEFT) .
      str_pad($harga, $col3Width, ' ', STR_PAD_LEFT) . "\n";
  }

  public static function separator($char = '-', $width = 0)
  {
    return str_repeat($char, $width) . "\n";
  }

  // printBreakdownSection: cetak 1 section breakdown "NAMA - persen% / Qty / Total" + footer
  // "Total <label>" -- dipakai BARENG oleh 5 section report baru (SALES TYPE, ORDER SOURCE,
  // ITEM CATEGORY, STAFF SALES, PAYMENT METHOD) di PrintEndDay()/PrintReportDaysift(), biar
  // gak duplikasi loop+format 5x. Persentase dihitung dari TOTAL SECTION ITU SENDIRI (bukan
  // Gross Sales global) -- keputusan sesi 2026-09-23, tiap section persennya baseline sendiri.
  //
  // $rows: array of ["label" => string, "qty" => int, "amount" => float]. $totalLabel: teks
  // footer (mis. "Total Sales Type"). Section kosong ($rows == []) TETAP nyetak judul + footer
  // "0" -- bukan di-skip total, biar strukturnya konsisten walau lagi gak ada transaksi.
  public static function printBreakdownSection($print, string $title, array $rows, string $totalLabel, int $charPerLine)
  {
    $grandTotal = 0;
    foreach ($rows as $r) {
      $grandTotal += $r['amount'];
    }

    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis(true);
    $print->feed(1);
    $print->text($title . "\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    $print->text("\n");

    foreach ($rows as $r) {
      $percent = $grandTotal > 0 ? round(($r['amount'] / $grandTotal) * 100) : 0;
      $print->text(self::kirikakan(self::fitLabel('', (string) $r['label'], '', $charPerLine), $percent . "%", $charPerLine));
      $print->text(self::kirikakan("  - Qty", (string) $r['qty'], $charPerLine));
      $print->text(self::kirikakan("  - Total", number_format($r['amount'], 0, ',', '.'), $charPerLine));
      $print->text("\n");
    }

    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis(true);
    $print->text(self::kirikakan(self::fitLabel('', $totalLabel, '', $charPerLine), number_format($grandTotal, 0, ',', '.'), $charPerLine));
    $print->setEmphasis(false);
  }

  // printStaffPaymentSection: cetak "STAFF PAYMENT SUMMARY" versi DIKELOMPOKKAN per staf (2026-
  // 10-22, keputusan sesi -- GANTIKAN printBreakdownSection() yang sebelumnya dipakai section ini
  // dengan label datar "Nama - Metode"). Format baru per staf: 1 baris header (nama + persen dari
  // GRAND TOTAL semua staff payment), diikuti sub-baris per metode bayar ("- <Metode> (<qty>)" +
  // amount), ditutup baris "- Total" staf itu. Staf diurutkan AMOUNT TERBESAR DULU.
  //
  // $rows: array of ["staff_name" => string, "payment_method_name" => string, "qty" => int,
  // "amount" => float] -- 1 baris = 1 kombinasi staf+metode (hasil query flat, BELUM
  // dikelompokkan -- pengelompokan per staf dilakukan DI SINI, bukan di query SQL, biar query-nya
  // tetap sederhana 1 level group by staf+metode kayak sebelumnya).
  public static function printStaffPaymentSection($print, array $rows, int $charPerLine)
  {
    $grandTotal = 0;
    $byStaff = [];
    foreach ($rows as $r) {
      $grandTotal += $r['amount'];
      if (!isset($byStaff[$r['staff_name']])) {
        $byStaff[$r['staff_name']] = ['total' => 0, 'methods' => []];
      }
      $byStaff[$r['staff_name']]['total'] += $r['amount'];
      $byStaff[$r['staff_name']]['methods'][] = $r;
    }

    // urutan staf: total amount terbesar dulu.
    uasort($byStaff, fn($a, $b) => $b['total'] <=> $a['total']);

    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis(true);
    $print->feed(1);
    $print->text("STAFF PAYMENT SUMMARY\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    $print->text("\n");

    foreach ($byStaff as $staffName => $staff) {
      $percent = $grandTotal > 0 ? round(($staff['total'] / $grandTotal) * 100) : 0;
      $print->text(self::kirikakan(self::fitLabel('', (string) $staffName, '', $charPerLine), $percent . "%", $charPerLine));
      foreach ($staff['methods'] as $m) {
        $print->text(self::kirikakan(self::fitLabel("  - ", (string) $m['payment_method_name'], " (" . $m['qty'] . ")", $charPerLine), number_format($m['amount'], 0, ',', '.'), $charPerLine));
      }
      $print->text(self::kirikakan("  - Total", number_format($staff['total'], 0, ',', '.'), $charPerLine));
      $print->text("\n");
    }

    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis(true);
    $print->text(self::kirikakan(self::fitLabel('', "Total Staff Payment", '', $charPerLine), number_format($grandTotal, 0, ',', '.'), $charPerLine));
    $print->setEmphasis(false);
  }

  // printCategoryItemBreakdownSection: cetak "ITEM BY CATEGORY SUMMARY" (2026-11-23, BARU) --
  // NESTED kategori->item, BEDA dari printBreakdownSection() yang dipakai "CATEGORY SUMMARY"
  // (FLAT per kategori doang, item di dalamnya di-collapse habis). Format: 1 baris header
  // kategori (nama + persen dari GRAND TOTAL semua kategori), diikuti sub-baris per item
  // ("- <menu_name> (<qty>)" + amount), ditutup "- Total" kategori itu. Kategori diurutkan
  // AMOUNT TERBESAR DULU -- pola SAMA PERSIS printStaffPaymentSection() di atas.
  //
  // $rows: array of ["category_name" => string, "menu_name" => string, "qty" => int,
  // "amount" => float] -- 1 baris = 1 kombinasi kategori+item (hasil query FLAT
  // sales_by_category_item, DayShiftServices.php -- grouping dilakukan DI SINI, bukan di SQL).
  public static function printCategoryItemBreakdownSection($print, array $rows, int $charPerLine)
  {
    $grandTotal = 0;
    $byCategory = [];
    foreach ($rows as $r) {
      $grandTotal += $r['amount'];
      if (!isset($byCategory[$r['category_name']])) {
        $byCategory[$r['category_name']] = ['total' => 0, 'items' => []];
      }
      $byCategory[$r['category_name']]['total'] += $r['amount'];
      $byCategory[$r['category_name']]['items'][] = $r;
    }

    // urutan item dalam kategori (2026-11-24, permintaan owner): HEAD (is_body = 0) di atas, BODY/isi
    // package (is_body = 1) di bawah. usort stabil di PHP 8 -> urutan nama dari SQL tetap terjaga di tiap grup.
    foreach ($byCategory as &$cat) {
      usort($cat['items'], fn($a, $b) => ($a['is_body'] ?? 0) <=> ($b['is_body'] ?? 0));
    }
    unset($cat);

    // urutan kategori: total amount terbesar dulu.
    uasort($byCategory, fn($a, $b) => $b['total'] <=> $a['total']);

    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis(true);
    $print->feed(1);
    $print->text("ITEM BY CATEGORY SUMMARY\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    $print->text("\n");

    foreach ($byCategory as $categoryName => $category) {
      $percent = $grandTotal > 0 ? round(($category['total'] / $grandTotal) * 100) : 0;
      $print->text(self::kirikakan(self::fitLabel('', $categoryName, '', $charPerLine), $percent . "%", $charPerLine));
      foreach ($category['items'] as $item) {
        // HEAD dan BODY (isi package) dicetak RATA, awalan sama (2 spasi) -- sempat dibuat menjorok untuk
        // body (2026-11-24) lalu dibatalkan, diratakan lagi atas permintaan owner. Pembeda head/body cuma
        // urutan (head di atas, body di bawah, lihat usort di atas). Nama menu dipotong otomatis
        // (fitLabel) kalau melebihi lebar printer.
        $print->text(self::kirikakan(self::fitLabel("  - ", (string) $item['menu_name'], " (" . $item['qty'] . ")", $charPerLine), number_format($item['amount'], 0, ',', '.'), $charPerLine));
      }
      $print->text(self::kirikakan("  - Total", number_format($category['total'], 0, ',', '.'), $charPerLine));
      $print->text("\n");
    }

    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis(true);
    $print->text(self::kirikakan(self::fitLabel('', "Total Item By Category", '', $charPerLine), number_format($grandTotal, 0, ',', '.'), $charPerLine));
    $print->setEmphasis(false);
  }

  // resolvePrintConnector (2026-11-17): bikin print connector sesuai mr_station.printer_connection
  // -- 1 (Windows Printer Connection, default/legacy) pakai WindowsPrintConnector(printer_name)
  // SAMA PERSIS behavior sebelumnya (printer_name = nama printer yang terdaftar di Windows
  // Printer Settings). 2 (Network Printer Connection) pakai NetworkPrintConnector(host, port) --
  // printer_name DI-REUSE buat nyimpen hostname/IP (bukan nama printer Windows) saat connection
  // type ini, keputusan user 2026-11-17 (gak nambah kolom baru kayak printer_ip, biar gak perlu
  // migration+sync tambahan). port di-cast ke int (kolom DB-nya varchar), fallback ke 9100
  // (port standar raw/JetDirect printing) kalau kosong/bukan angka. printer_connection lain
  // (3=Android Bluetooth, 4=Android USB Printer -- lihat mr_printer_connection) BELUM
  // diimplementasikan, fallback ke WindowsPrintConnector (behavior lama) biar gak fatal error
  // kalau ada data dengan connection type itu.
  private static function resolvePrintConnector($data_station)
  {
    if ((int) $data_station->printer_connection === 2) {
      $port = (int) ($data_station->port ?: 9100);
      return new NetworkPrintConnector($data_station->printer_name, $port);
    }

    return new WindowsPrintConnector($data_station->printer_name);
  }

  // dispatchPrintJob: kirim HTTP POST self-call ke endpoint internal /internal/print/* (lihat
  // PrintJobController + routes/api.php group 'internal/print'), timeout PENDEK (1 detik) --
  // caller TIDAK nunggu print-nya beres, cuma nunggu max 1 detik buat server nerima request-nya
  // (exception setelah itu DITANGKAP, dianggap NORMAL -- bukan kegagalan sungguhan). Proses print
  // SEBENARNYA dijalankan di worker Apache LAIN yang menangani /internal/print/* itu (lihat
  // PrintJobController -- ignore_user_abort(true) di sana bikin print TETAP jalan sampai selesai
  // walau request pemanggil ini udah "pergi" karena timeout).
  //
  // REVISI 2026-11-23 dari versi sebelumnya (spawnPrintCommand() via proc_open + Artisan Command) --
  // proc_open di Windows mewarisi SEMUA handle proses pemanggil (bInheritHandles=TRUE), termasuk
  // named pipe internal Apache mpm_winnt (komunikasi parent<->worker) -- proses CLI yang di-spawn
  // dari dalam worker Apache ikut mewarisi pipe itu, dan pas proses spawn-nya exit, OS nutup
  // salinan handle yang diwarisi, bikin Apache parent salah ngira pipe worker-nya SENDIRI putus
  // ("(OS 109) The pipe has been ended", kejadian nyata di komputer POS produksi, Apache
  // mpm_winnt Windows). HTTP self-call ini GAK SPAWN PROSES OS SAMA SEKALI -- jadi masalah
  // Windows handle inheritance otomatis gak relevan, portable ke OS/web-server apa pun.
  //
  // $request YANG SEDANG DIPROSES WAJIB di-pass (bukan null) kalau caller-nya dari jalur HTTP --
  // dipakai buat ngambil scheme + port ASLI yang lagi dipakai (robust lintas instalasi, gak hardcode).
  // Caller dari background job TANPA $request HTTP (MobileOrderPullServices) pass null -- fallback
  // ke config('app.url').
  //
  // PERBAIKAN 2026-11-24 -- self-call SELALU ke 127.0.0.1 (port dari request), BUKAN ke host yang
  // dipakai browser. Sebelumnya URL dibangun dari $request->getSchemeAndHttpHost(): kalau POS dibuka
  // lewat IP LAN (mis. http://192.168.0.138/...), self-call menuju IP LAN server sendiri, sehingga
  // koneksinya datang dari IP LAN itu (BUKAN loopback) dan ditolak middleware restrict.localhost
  // (403). Http::post tidak melempar exception untuk 403, jadi gagalnya SENYAP: endpoint publik tetap
  // membalas "success" tapi tidak ada yang tercetak. Dibuka lewat localhost jalan normal.
  // Header Host tetap diteruskan (virtual host berbasis nama tetap kena yang benar). Kalau scheme
  // https, verifikasi sertifikat dimatikan KHUSUS untuk panggilan loopback ini (sertifikat tidak
  // akan cocok dengan 127.0.0.1) -- aman karena tidak keluar dari mesin ini. Middleware
  // restrict.localhost TIDAK diubah: komputer lain tetap tidak bisa memanggil /internal/print/*.
  public static function dispatchPrintJob(?Request $request, string $path, array $params): void
  {
    $client = Http::timeout(1);
    if ($request) {
      $scheme = $request->getScheme();
      $baseUrl = $scheme . '://127.0.0.1:' . $request->getPort();
      $client = $client->withHeaders(['Host' => $request->getHttpHost()]);
      if ($scheme === 'https') {
        $client = $client->withoutVerifying();
      }
    } else {
      $baseUrl = rtrim(config('app.url'), '/');
    }

    try {
      $client->post("{$baseUrl}/api/internal/print/{$path}", $params);
    } catch (\Throwable $e) {
      // timeout/connection reset DIANGGAP NORMAL -- tujuannya emang cuma nunggu sebentar,
      // print beneran dikerjakan di worker lain terlepas exception ini.
    }
  }

  // resolvePrintReportSetting (2026-11-04): ambil baris mr_branch_pos_print_report_setting
  // (singleton 1 baris per install, pola sama mr_branch_setting). Branch yang belum pernah
  // sync baris ini (lama, sebelum fitur ini ada) dianggap SEMUA section tampil (true) --
  // konsisten sama default kolom di ERP/lokal, BUKAN default false kayak mr_branch_setting.
  // Dipakai di PrintEndDay()/PrintReportDaysift() (prefix "endday_") dan
  // PrintCurrentShift()/PrintPerShiftv2() (prefix "shift_") buat skip section yang dimatikan.
  private static function resolvePrintReportSetting()
  {
    return MasterBranchPosPrintReportSettingModel::first() ?? new MasterBranchPosPrintReportSettingModel([
      'endday_sales_summary' => true,
      'endday_sales_type_summary' => true,
      'endday_order_source_summary' => true,
      'endday_item_category_summary' => true,
      'endday_staff_sales_summary' => true,
      'endday_payment_method_summary' => true,
      'endday_staff_payment_summary' => true,
      'endday_cash_flow_summary' => true,
      'endday_item_by_category_summary' => true,
      'shift_sales_summary' => true,
      'shift_sales_type_summary' => true,
      'shift_order_source_summary' => true,
      'shift_item_category_summary' => true,
      'shift_staff_sales_summary' => true,
      'shift_payment_method_summary' => true,
      'shift_staff_payment_summary' => true,
      'shift_cash_flow_summary' => true,
      'shift_item_by_category_summary' => true,
    ]);
  }

  // getLoggedInUserFullname ambil nama user yang sedang login dari bearer token request,
  // pola sama seperti OrderServices::getChasierName() -- app ini gak pakai Auth::user() Laravel,
  // login state-nya di tabel mr_session (session_id = token).
  public static function getLoggedInUserFullname($request): ?string
  {
    try {
      $token = $request?->bearerToken();
      if (!$token) return null;
      $session = SessionModel::where('session_id', $token)->first();
      if (!$session) return null;
      $user = json_decode($session->data);
      return $user->fullname ?? $user->username ?? null;
    } catch (\Throwable $e) {
      return null;
    }
  }

  // RetrieveReceiptStationIdFromSession: resolve receipt_station_id printer yang relevan buat
  // kasir YANG SEDANG LOGIN SEKARANG (2026-11-12, pengganti mr_setting.default_station global) --
  // BUKAN dari tr_order.terminal_id, karena kasir bisa reprint/cancel order dari terminal lain,
  // struk harus keluar di printer tempat dia berdiri SEKARANG, bukan ketarik ke printer terminal
  // yang dulu bikin order itu. session -> terminal_id (wajib diisi sejak AuthController::login())
  // -> mr_terminal.receipt_station_id. null di langkah manapun (token/session/terminal_id/
  // terminal/receipt_station_id gak ketemu) -- caller WAJIB guard null sama pola StationModel
  // check yang sudah ada di PrintPayment()/PrintBill() (print di-skip, bukan exception).
  public static function RetrieveReceiptStationIdFromSession($request): ?int
  {
    try {
      $token = $request?->bearerToken();
      if (!$token) return null;
      $session = SessionModel::where('session_id', $token)->first();
      if (!$session) return null;
      $user = json_decode($session->data);
      $terminalId = $user->terminal_id ?? null;
      if (!$terminalId) return null;
      $terminal = TerminalModel::where('id', $terminalId)->first();
      return $terminal->receipt_station_id ?? null;
    } catch (\Throwable $e) {
      return null;
    }
  }


  public static function PrintTableChecker2(int $table_section_id, string $order_number, $test = false)
  {
    try {


      $table_section =  TableSectionModel::where('id', $table_section_id)->first();
      if (!$table_section) {
        Log::info("table section tidak ditemukan!");
        return;
      }


      $data_station = StationModel::where('id', $table_section->tablechecker_station_id)->first();
      if (!$data_station) {
        return;
      }

      $data_order = TrOrderModel::leftJoin('mr_member', 'tr_order.member_id', '=', 'mr_member.id')
        ->select('tr_order.*', 'mr_member.name as member_name')
        ->where('tr_order.order_number', $order_number)->first();
      if (!$data_order) {
        Log::info('data order ' . $order_number . ' tidak ditemukan!');
        return;
      }


      // $done_print = 'and trod.done_print = false';
      // if ($test) {
      //   $done_print = '';
      // }
      $mbe = "
      SELECT
      trod.*,
      mi.name as menu_name
      FROM tr_order_detail trod
      JOIN mr_item_conv mic on mic.id = trod.menu_id
      JOIN mr_item mi on mi.id = mic.item_id
      WHERE trod.order_number = ? 
      ";

      $data_order_detail = DB::select($mbe, [$order_number]);
      if (count($data_order_detail) == 0) {
        Log::info('data order detail kosong jadi gak di print untuk order ' . $order_number);
        return;
      }

      // if (count($data_order_detail) > 0) {
      //   return;
      // }


      $data_visitpurpose = MasterVisitPurposeModel::where('id', $data_order->visit_purpose_id)->first();

      $konektor = self::resolvePrintConnector($data_station);
      $print = new Printer($konektor);
      $order_number = $data_order->order_number;
      $charPerLine = $data_station->line_character;
      $table_section_name = $table_section->name;
      $visitpurpose_name = $data_visitpurpose->name;
      $last_batch = $data_order->total_batch;
      $pax = $data_order->pax;
      $order_in  = $data_order->order_in;
      $order_queue = $data_order->order_queue;
      $info  = $data_order->order_name;
      if (!empty($data_order->member_name)) {
        $info = $data_order->member_name . " / " . $info;
      }
      $cashier  = $data_order->chasier_name;

      $print->setEmphasis(true);
      $print->setTextSize(2, 2);
      $print->text("TABLE CHECKER\n");
      $print->setEmphasis(FALSE);
      $print->setTextSize(1, 1);
      $print->text(self::separator("-", $charPerLine));

      $meja = TableModel::where('id', $data_order->table_id)->first();



      // $print->text("Date        : " . $data_order->order_date . "\n");
      $print->text("Date        : " . $order_in . "\n");
      $print->text("Customer    : " . $info . "\n");
      $print->text("Table       : " . $table_section->name . ($meja ? " / " . $meja->name : "") . "\n");
      $print->text("Purpose     : " . $visitpurpose_name . "\n");
      $print->text("Queue       : " . $order_queue . "\n");
      $print->text("Pax         : " . $pax . "\n");
      $print->text("Batch       : " . $last_batch . "\n");
      $print->text("Cashier     : " . $cashier . "\n");


      // $print->feed(1);
      // $print->setJustification(Printer::JUSTIFY_CENTER);
      // $print->setEmphasis(true);
      // $print->setTextSize(1, 2);
      // $print->text("Table Checker\n");
      // $print->setTextSize(1, 1);
      // $print->setEmphasis(false);
      // $print->text(self::separator("=", $charPerLine));
      // $print->setEmphasis(true);
      // $print->setTextSize(1, 2);
      // $print->text("Queue : " . $order_queue . "\n");
      // $print->setTextSize(1, 1);
      // $print->setEmphasis(false);
      // $print->text(self::separator("=", $charPerLine));
      // $print->setEmphasis(true);
      // $print->setTextSize(1, 2);
      // $print->text("Table : " . $table_section_name . "\n");
      // $print->setTextSize(1, 1);
      // $print->setEmphasis(false);
      // $print->text(self::separator("=", $charPerLine));

      // $print->setJustification(Printer::JUSTIFY_LEFT);
      // $print->text("Order       : " . $order_number . "\n");
      // $print->text("Date        : " . $order_in . "\n");
      // $print->text("Purpose     : " . $visitpurpose_name . "\n");
      // $print->text("Waiter      : " . $cashier . "\n");
      // $print->text("Sender      : " . $cashier . "\n");
      // // $print->text("Info        : " . $info . "\n");
      // $print->text("Batch       : " . $last_batch . "\n");
      // $print->text("Customer    : " . $info . "\n");

      $print->text(self::separator("-", $charPerLine));
      $print->setTextSize(1, 2);

      foreach ($data_order_detail as $itemmenu) {

        //jika selesai print lewati
        if ($itemmenu->done_print && !$test) {
          continue;
        }

        $print->text("  " . $itemmenu->qty . " " . $itemmenu->menu_name . "\n");

        $listpackagedetail = DB::select("
        SELECT
          trod.*,
          mi.name as menu_name
        FROM tr_order_detail_package trod
        JOIN mr_item_conv mic on mic.id = trod.menu_id
        JOIN mr_item mi on mi.id = mic.item_id

        WHERE tr_order_detail_ulid = ?", [$itemmenu->ulid]);

        foreach ($listpackagedetail as $itempackage) {
          if (count($listpackagedetail) > 0) {
            $print->text("    " .  $itempackage->qty . " " . $itempackage->menu_name . "\n");
            if ($itempackage->notes && $itempackage->notes != '') {
              $print->setEmphasis(true);
              $print->setTextSize(1, 1);
              $print->text("    * " . $itempackage->notes . "\n");
              $print->setTextSize(1, 2);
              $print->setEmphasis(false);
            }
          }
        }
        if ($itemmenu->notes && $itemmenu->notes != '') {
          $print->setEmphasis(true);
          $print->setTextSize(1, 1);
          $print->text("  notes : " . $itemmenu->notes . "\n");
          $print->setTextSize(1, 2);
          $print->setEmphasis(false);
        }
      }

      $print->setTextSize(1, 1);
      // $print->text(self::separator("-"),$charPerLine);
      $print->text(self::separator("-", $charPerLine));
      $print->text("\n");

      $print->cut();
      $print->close();
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }

  //ini masih fixed
  public static function PrintMainChecker2(int $table_section_id, string $order_number, $test = false)
  {
    try {

      $table_section =  TableSectionModel::where('id', $table_section_id)->first();

      if (!$table_section) {
        Log::info("table section tidak ditemukan!");
        return;
      }


      $data_station = StationModel::where('id', $table_section->mainchecker_station_id)->first();

      if (!$data_station) {
        return;
      }


      $data_order = TrOrderModel::leftJoin('mr_member', 'tr_order.member_id', '=', 'mr_member.id')
        ->select('tr_order.*', 'mr_member.name as member_name')
        ->where('tr_order.order_number', $order_number)->first();

      $data_order_detail = DB::select("
      SELECT
      trod.*,
      mi.name as menu_name
      FROM tr_order_detail trod
      JOIN mr_item_conv mic on mic.id = trod.menu_id
      JOIN mr_item mi on mi.id = mic.item_id
      WHERE trod.order_number = ? and trod.done_print = false
      ", [$order_number]);

      if (count($data_order_detail) == 0) {
        Log::info('data order detail kosong jadi gak di print untuk order ' . $order_number);
        return;
      }

      $data_visitpurpose = MasterVisitPurposeModel::where('id', $data_order->visit_purpose_id)->first();

      $konektor = self::resolvePrintConnector($data_station);
      $print = new Printer($konektor);

      $order_number = $data_order->order_number;
      // $charPerLine = 48;
      $charPerLine = $data_station->line_character;
      $table_section_name = $table_section->name;
      $visitpurpose_name = $data_visitpurpose->name;
      $last_batch = $data_order->total_batch;
      $pax = $data_order->pax;
      $order_in  = $data_order->order_in;
      $order_queue = $data_order->order_queue;
      $info  = $data_order->order_name;
      if (!empty($data_order->member_name)) {
        $info = $data_order->member_name . " / " . $info;
      }
      $cashier  = $data_order->chasier_name;

      //////////////////// end inisialisasi


      $print->setEmphasis(true);
      $print->setTextSize(2, 2);
      $print->text("MAIN CHECKER\n");
      $print->setEmphasis(FALSE);
      $print->setTextSize(1, 1);
      $print->text(self::separator("-", $charPerLine));


      $meja = TableModel::where('id', $data_order->table_id)->first();


      // $print->text("Date        : " . $data_order->order_date . "\n");
      $print->text("Date        : " . $order_in . "\n");
      $print->text("Customer    : " . $info . "\n");
      // $print->text("Table       : " . $table_section->name . "\n");
      $print->text("Table       : " . $table_section->name . ($meja ? " / " . $meja->name : "") . "\n");
      $print->text("Purpose     : " . $visitpurpose_name . "\n");
      $print->text("Queue       : " . $order_queue . "\n");
      $print->text("Pax         : " . $pax . "\n");
      $print->text("Batch       : " . $last_batch . "\n");
      $print->text("Cashier     : " . $cashier . "\n");


      // $print->feed(1);
      // $print->setJustification(Printer::JUSTIFY_LEFT);
      // $print->setEmphasis(true);
      // $print->setTextSize(2, 2);
      // $print->text($order_number . "\n");
      // $print->text($order_in . "\n");
      // $print->text("QUEUE : " . $order_queue . "\n");
      // $print->text($table_section_name . "\n");
      // $print->feed(1);
      // $print->text($visitpurpose_name . "\n");
      // $print->feed(1);
      // $print->setEmphasis(false);
      // $print->setTextSize(1, 1);

      // $print->setJustification(Printer::JUSTIFY_LEFT);
      // $print->text("Info        : " . $info . "\n");
      // $print->text("Waiter      : " . $cashier . "\n");
      // $print->text("Sender      : " . $cashier . "\n");
      // $print->text("Batch       : " . $last_batch . "\n");
      // $print->text("Pax         : " . $pax . "\n");

      // $print->text(self::separator("=", $charPerLine));
      // $print->setJustification(Printer::JUSTIFY_CENTER);
      // $print->setEmphasis(true);
      // $print->setTextSize(1, 2);
      // $print->text("MAIN CHECKER" . "\n");
      // $print->setTextSize(1, 1);
      // $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->setTextSize(1, 2);
      foreach ($data_order_detail as $itemmenu) {

        if ($itemmenu->done_print && !$test) {
          continue;
        }

        $print->text(" " . $itemmenu->qty . " " . $itemmenu->menu_name . "\n");

        $listpackagedetail = DB::select("
        SELECT
          trod.*,
          mi.name as menu_name
        FROM tr_order_detail_package trod
        JOIN mr_item_conv mic on mic.id = trod.menu_id
        JOIN mr_item mi on mi.id = mic.item_id

        WHERE tr_order_detail_ulid = ?", [$itemmenu->ulid]);

        foreach ($listpackagedetail as $itempackage) {
          if (count($listpackagedetail) > 0) {
            $print->text("  " .  $itempackage->qty . " " . $itempackage->menu_name . "\n");
            if ($itempackage->notes && $itempackage->notes != '') {
              $print->setEmphasis(true);
              $print->setTextSize(1, 1);
              $print->text("  * " . $itempackage->notes . "\n");
              $print->setTextSize(2, 2);
              $print->setEmphasis(false);
            }
          }
        }
        if ($itemmenu->notes && $itemmenu->notes != '') {
          $print->setEmphasis(true);
          $print->setTextSize(1, 1);
          $print->text(" notes : " . $itemmenu->notes . "\n");
          $print->setTextSize(1, 2);
          $print->setEmphasis(false);
        }
      }
      $print->setTextSize(1, 1);
      $print->text(self::separator("-"));
      $print->text(self::separator("-"));
      $print->feed(1);

      $print->cut();
      $print->close();
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }
  ////////////////////

  public static function PrintPriparationStation(int $table_section, string $order_number, $test = false)
  {
    try {
      // Log::info("$table_section $order_number");
      $datasubcategorystation = MasterTableSectionPrintCategorySettingModel::where('table_section_id', $table_section)
        ->get();

      if (count($datasubcategorystation) == 0) {
        Log::info("data sub category di table section kosong!");
        return;
      }


      // $data_station = StationModel::where('id', $table_section->tablechecker_station_id)->first();


      $data_order = TrOrderModel::leftJoin('mr_member', 'tr_order.member_id', '=', 'mr_member.id')
        ->select('tr_order.*', 'mr_member.name as member_name')
        ->where('tr_order.order_number', $order_number)->first();
      $data_visitpurpose = MasterVisitPurposeModel::where('id', $data_order->visit_purpose_id)->first();

      $doneprint = ' and trod.done_print = false ';

      if ($test) {
        $doneprint = '';
      }

      $data_order_detail = DB::select("
      SELECT

      trod.ulid,
      trod.menu_id,
      trod.qty,
      trod.notes,
      mi.* 
      FROM tr_order_detail trod
      JOIN mr_item_conv mic on mic.id = trod.menu_id
      JOIN mr_item mi on mi.id = mic.item_id

      WHERE trod.order_number = ? " . $doneprint, [$order_number]);


      // foreach ($data_order_detail as $order_item) {
      //   // $package = [];
      //   $listpackagedetail = DB::select("
      //           SELECT
      //           trod.ulid,
      //           trod.menu_id,
      //           trod.qty,
      //           trod.notes,
      //           mi.* 
      //           FROM tr_order_detail_package trod
      //           JOIN mr_item_conv mic on mic.id = trod.menu_id
      //           JOIN mr_item mi on mi.id = mic.item_id

      //           WHERE trod.tr_order_detail_ulid = ?", [$order_item->ulid]);
      //   $order_item->package_detail = $listpackagedetail;
      // }


      // $data_order_detail_package = TrOrderDetailPackageModel:: 

      $total_item = 0;
      $daftar_menu_mau_print = [];

      foreach ($data_order_detail as $item) {
        $total_item += $item->qty;

        $master_item = DB::select("
               SELECT
                mic.id as itemconv_id,
                mi.id as item_id,
                mi.short_name as item_name,
                mi.subcategory_id
                FROM mr_item_conv mic
                JOIN mr_item mi on mi.id = mic.item_id
                WHERE mic.id = ? ", [$item->menu_id]);

        // DISINI NGECEK ITEM SPARATE PRINT ATAU ENGGA SAAT INI BELUM IMPLEMENTASI (DARI MASTER ITEM ATAS INI) NARIK DATA MASTER ITEM NANTI ADA KOLOM SPARATE
        // SEKARANG BELUM IMPLEMENTASI JADI SEMENTARA TAK SPARATE DULU UNTUK SEKARANG IMPLEMENTASI NO DULU

        $print_tablesection_subcategory_setting = MasterTableSectionPrintCategorySettingModel::where('table_section_id', $table_section)
          ->where("sub_category_id", $master_item[0]->subcategory_id)
          ->first();

        $ddata_package = [];
        $listpackagedetail = DB::select("
                SELECT
                trod.ulid,
                trod.menu_id,
                trod.qty,
                trod.notes,
                mi.* 
                FROM tr_order_detail_package trod
                JOIN mr_item_conv mic on mic.id = trod.menu_id
                JOIN mr_item mi on mi.id = mic.item_id

                WHERE trod.tr_order_detail_ulid = ?", [$item->ulid]);

        foreach ($listpackagedetail as $package) {
          $master_item2 = DB::select("
               SELECT
                mic.id as itemconv_id,
                mi.id as item_id,
                mi.short_name as item_name,
                mi.subcategory_id
                FROM mr_item_conv mic
                JOIN mr_item mi on mi.id = mic.item_id
                WHERE mic.id = ? ", [$package->menu_id]);

          $ddata_package[] = [
            "qty" => $package->qty,
            "item_name" => $master_item2[0]->item_name,
            "item_notes" => $package->notes,
          ];
        }



        for ($i = 0; $i < $item->qty; $i++) {
          $daftar_menu_mau_print[] = [
            "item_name" => $master_item[0]->item_name,
            "station_id" => $print_tablesection_subcategory_setting->station_id,
            "item_notes" => $item->notes,
            "data_package" => $ddata_package,

          ];
        }
      }

      // lopingan daftar menu yang mau di print 
      $itungan_item = 1;

      foreach ($daftar_menu_mau_print as $itemmauprint) {
        $data_station = StationModel::where('id', $itemmauprint['station_id'])->first();
        $ngeprintasek = new GeneralLabel;
        $ngeprintasek->setMargin(0, 2);
        $ngeprintasek->setNamePrinter($data_station);
        $ngeprintasek->setText($data_order->order_in);
        $ngeprintasek->setText($data_order->order_queue . " | " . $data_order->order_name . " | $itungan_item/$total_item");
        $ngeprintasek->setText($data_visitpurpose->name);
        $ngeprintasek->setText($itemmauprint['item_name']);

        if (count($itemmauprint['data_package']) > 0) {
          foreach ($itemmauprint['data_package'] as $itempackage) {
            $ngeprintasek->setText(" " . $itempackage['qty'] . "x " . $itempackage['item_name']);
            if ($itempackage['item_notes'] && $itempackage['item_notes'] != '') {
              $ngeprintasek->setText('   * ' . $itempackage['item_notes']);
            }
          }
        }
        if ($item->notes && $item->notes != '') {
          // font "TSS24.BF2" (2026-11-13) -- font bawaan TSC yang miring, biar notes item beda
          // tampilan dari baris lain (italic), lihat GeneralLabel::setText()/sikat().
          $ngeprintasek->setText(' *' . $item->notes, "TSS24.BF2");
        }
        $ngeprintasek->sikat();
        $itungan_item = $itungan_item + 1;
      }


      // foreach ($data_order_detail as $item) {

      //   if (count($item->package_detail) == 0) {
      //     //ITEM BIASA
      //     $total_qty = $item->qty;
      //     foreach ($datasubcategorystation as $stationnary) {
      //       if ($item->subcategory_id == $stationnary->sub_category_id) {
      //         $data_station = StationModel::where('id', $stationnary->station_id)->first();
      //         if ($data_station) {
      //           for ($i = 1; $i <= $total_qty; $i++) {
      //             $ngeprint = new GeneralLabel;

      //             $ngeprint->setNamePrinter($data_station->printer_name);
      //             $ngeprint->setText($data_order->order_in);
      //             $ngeprint->setText($data_order->order_queue . " | " . $data_order->order_name . " | $itungan_item/$total_item");
      //             $ngeprint->setText($data_visitpurpose->name);
      //             $ngeprint->setText($item->name);
      //             if ($item->notes && $item->notes != '') {
      //               $ngeprint->setText(' notes : ' . $item->notes);
      //             }
      //             $ngeprint->sikat();

      //             $itungan_item++;
      //           }
      //         }
      //       }
      //     }
      //   } else {


      //     //VERSI PACKAGE
      //     $total_qty = $item->qty;
      //     foreach ($datasubcategorystation as $stationnary) {
      //       if ($item->subcategory_id == $stationnary->sub_category_id) {
      //         $data_station = StationModel::where('id', $stationnary->station_id)->first();

      //         if ($data_station) {
      //           for ($i = 1; $i <= $total_qty; $i++) {
      //             $ngeprint = new GeneralLabel;
      //             $ngeprint->setMargin(1, 5);

      //             $ngeprint->setNamePrinter($data_station->name);
      //             $ngeprint->setText($data_order->order_in);
      //             $ngeprint->setText($data_order->order_queue . " | " . $data_order->order_name . " | $i/$total_qty");
      //             $ngeprint->setText($data_visitpurpose->name);
      //             $ngeprint->setText($item->name);

      //             //itempackage
      //             $listpackagedetail = DB::select("
      //               SELECT
      //               trod.ulid,
      //               trod.menu_id,
      //               trod.qty,
      //               trod.notes,
      //               mi.* 
      //               FROM tr_order_detail_package trod
      //               JOIN mr_item_conv mic on mic.id = trod.menu_id
      //               JOIN mr_item mi on mi.id = mic.item_id

      //               WHERE trod.tr_order_detail_ulid = ?", [$item->ulid]);

      //             foreach ($listpackagedetail as $itempackage) {

      //               foreach ($datasubcategorystation as $stationnaryB) {

      //                 if ($itempackage->subcategory_id == $stationnaryB->sub_category_id) {

      //                   $data_station2 = StationModel::where('id', $stationnaryB->station_id)->first();
      //                   if ($data_station2) {
      //                     $ngeprint->setText(" " . $itempackage->qty . "x " . $itempackage->name);


      //                     if ($itempackage->notes && $itempackage->notes != '') {
      //                       $ngeprint->setText('   * ' . $itempackage->notes);
      //                     }
      //                   }
      //                 }
      //               }
      //             }
      //             if ($item->notes && $item->notes != '') {
      //               $ngeprint->setText(' notes : ' . $item->notes);
      //             }
      //             $ngeprint->sikat();
      //           }
      //         }
      //       }
      //     }
      //   }
      // }
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }


  // PrintPayment: $station_id (2026-11-12, pengganti mr_setting.default_station) WAJIB
  // di-resolve caller SEBELUM manggil ini -- POS pakai RetrieveReceiptStationIdFromSession(),
  // MobileOrderPullServices pakai $terminal->receipt_station_id langsung (gak ada session di
  // proses background itu). null -> no-op (gak print), SAMA perilaku lama kalau station gak
  // ketemu, cuma sumbernya sekarang dari parameter bukan query default_station sendiri.
  public static function PrintPayment(string $order_number, ?int $station_id)
  {
    try {

      $data_order = TrOrderModel::leftJoin('mr_member', 'tr_order.member_id', '=', 'mr_member.id')
        ->select('tr_order.*', 'mr_member.name as member_name')
        ->where('tr_order.order_number', $order_number)->first();

      $table_section =  TableSectionModel::where('id', $data_order->table_section_id)->first();
      if (!$table_section) {
        Log::info("table section tidak ditemukan!");
        return;
      }
      $data_station = StationModel::where('id', $station_id)->first();

      if (!$data_station) {
        return;
      }



      $payment_number = $data_order->payment_number;
      $detail_payment = DB::select("SELECT
      tpd.*,
      mpm.name as payment_method_name
      FROM tr_order_payment tpd
      JOIN mr_payment_method mpm on mpm.id = tpd.payment_method_id
      WHERE tpd.payment_number = ?", [$payment_number]);
      $data_order_detail = DB::select("
      SELECT
      trod.*,
      mi.name as menu_name,
      mp.name as promo_name
      FROM tr_order_detail trod
      JOIN mr_item_conv mic on mic.id = trod.menu_id
      JOIN mr_item mi on mi.id = mic.item_id
      LEFT JOIN mr_promo mp on mp.id = trod.promo_id
      WHERE trod.order_number = ? 
      ", [$order_number]);


      $data_visitpurpose = MasterVisitPurposeModel::where('id', $data_order->visit_purpose_id)->first();
      $konektor = self::resolvePrintConnector($data_station);
      $print = new Printer($konektor);
      $branch = BranchModel::first();

      $textHeader =  $branch->printing_header;
      $textFooter =  $branch->printing_footer;
      $order_number = $data_order->order_number;
      $charPerLine = $data_station->line_character;
      $table_section_name = $table_section->name;
      $visitpurpose_name = $data_visitpurpose->name;
      $last_batch = $data_order->total_batch;
      $pax = $data_order->pax;
      $order_in  = $data_order->order_in;
      $order_queue = $data_order->order_queue;
      $info  = $data_order->order_name;
      if (!empty($data_order->member_name)) {
        $info = $data_order->member_name . " / " . $info;
      }
      $cashier  = $data_order->chasier_name ?? '';

      $print->setJustification(Printer::JUSTIFY_CENTER);

      // logo header jika ada -- TANPA fallback ke logo_resize.png lagi (2026-11-17, keputusan
      // user), sama pola image_footer_src (skip total kalau branch belum pasang logo custom,
      // bukan nyetak logo default bawaan aplikasi).
      if (!empty($branch->logo_header_src)) {
        $logoSrc = public_path(ltrim($branch->logo_header_src, '/'));
        // cek hasil resize (=== true) -- kalau gagal, JANGAN muat logo_resize.png sisa lama
        // (logo basi tercetak), cukup lewati logo.
        if (file_exists($logoSrc) && self::resizeGambar($logoSrc, self::LOGO_PRINT_WIDTH, public_path('logo_resize.png')) === true) {
          $imageLogo = EscposImage::load(public_path("logo_resize.png"), false);
          $print->bitImage($imageLogo);
          $print->text("\n");
        }
      }

      $print->setEmphasis(true);
      $print->text("$textHeader\n");


      //SETINGAN ITERABLE PAID AND VOID

      //update print ke ketika ngeprint
      if ($data_order->status == "paid") {
        TrOrderModel::where('order_number', $order_number)->update(['print_ke' => $data_order->print_ke + 1]);
        //DIGINIIN DIATAS SOALNYA UPDATENYA SETELAH NGAMBILDATA 
        $ke = $data_order->print_ke + 1;
        if ($ke > 1) {
          $print->setTextSize(1, 2); // gedene
          $print->text("COPY " . $ke . "\n");
          $print->setTextSize(1, 1); // gedene
        }
      } elseif ($data_order->status == "void") {
        $print->setTextSize(1, 2); // gedene
        $print->text("VOID");
        $print->setTextSize(1, 1); // gedene

        TrOrderModel::where('order_number', $order_number)->update(['void_print_ke' => $data_order->void_print_ke + 1]);
        //DIGINIIN DIATAS SOALNYA UPDATENYA SETELAH NGAMBILDATA 
        $ke = $data_order->void_print_ke + 1;
        if ($ke > 1) {
          $print->setTextSize(1, 2); // gedene
          $print->text(" COPY " . $ke . "\n");
          $print->setTextSize(1, 1); // gedene
        }
      }

      /////////////////////////////////////////////////



      $print->setEmphasis(false);

      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text(self::separator("-", $charPerLine));

      $print->text("No          : " . $data_order->order_number . "\n");
      $print->text("Sales No    : " . $data_order->payment_number . "\n");
      // $print->text("Date        : " . $data_order->order_date . "\n");
      $print->text("Date        : " . $data_order->order_in . "\n");
      $print->text("Customer    : " . $info . "\n");
      // $print->text("Table       : " . $table_section_name . "\n");
      // $print->text("Purpose     : " . $visitpurpose_name . "\n");
      $print->text("Pax         : " . $pax . "\n");
      $print->text("Cashier     : " . $cashier . "\n");
      $print->text("Source      : " . strtoupper($data_order->order_source) . "\n");
      $print->text("Status      : ");
      $print->setEmphasis(true);
      $print->text(strtoupper($data_order->status) . "\n");
      $print->setEmphasis(false);
      if ($data_order->status === "paid") {
        $print->text("Queue       : " . $data_order->order_queue . "\n");
      }

      $print->text(self::separator("-", $charPerLine));
      $displaySubtotal = 0;
      foreach ($data_order_detail as $itemmenu) {
        // Harga per-baris item (dan Subtotal di bawah) itu SEBELUM diskon -- pakai net_price
        // (net-of-tax, sebelum diskon, kolom ini dulu bernama dpp sebelum rename 2026-11-18) x
        // (1 + tax_rate) buat balikin harga aslinya, BUKAN $itemmenu->total (yang sekarang udah
        // net-of-discount sejak restrukturisasi kolom), soalnya diskonnya sendiri udah dicetak
        // kePisah di baris "% Promo" di bawah tiap item -- kalau pakai ->total di sini, diskon
        // jadi keitung dobel secara visual.
        $displayItemPrice = $itemmenu->qty * $itemmenu->net_price * (1 + $itemmenu->tax_rate / 100);
        $displaySubtotal += $displayItemPrice;
        $print->text(self::threeline($itemmenu->qty, $itemmenu->menu_name, number_format($displayItemPrice, 0, ',', '.'), $charPerLine));
        $totalItemDiscount = $itemmenu->qty * $itemmenu->discount_amount; // discount_amount per satuan

        $listpackagedetail = DB::select("
        SELECT
          trod.*,
          mi.name as menu_name,
          mp.name as promo_name
        FROM tr_order_detail_package trod
        JOIN mr_item_conv mic on mic.id = trod.menu_id
        JOIN mr_item mi on mi.id = mic.item_id
        LEFT JOIN mr_promo mp on mp.id = trod.promo_id
        WHERE tr_order_detail_ulid = ?", [$itemmenu->ulid]);

        foreach ($listpackagedetail as $itempackage) {
          if (count($listpackagedetail) > 0) {
            $displayPackagePrice = $itemmenu->qty * $itempackage->qty * $itempackage->net_price * (1 + $itempackage->tax_rate / 100);
            $displaySubtotal += $displayPackagePrice;
            // qty yang dicetak = total terjual (qty menu x qty package per porsi), selaras dengan harganya.
            $print->text(self::threeline("", " " . ($itemmenu->qty * $itempackage->qty) . " " . $itempackage->menu_name, number_format($displayPackagePrice, 0, ',', '.'), $charPerLine));
            $totalItemDiscount += $itemmenu->qty * $itempackage->qty * $itempackage->discount_amount;

            if ($itempackage->notes != null || $itempackage->notes != '') {
              $print->text(self::threeline("", " *" . $itempackage->notes, '', $charPerLine));
            }
          }
        }

        if ($totalItemDiscount > 0) {
          $promoNameLabel = $itemmenu->promo_name ? " % " . $itemmenu->promo_name : " % Promo";
          $print->text(self::threeline("", $promoNameLabel, "-" . number_format($totalItemDiscount, 0, ',', '.'), $charPerLine));
        }
        if ($itemmenu->notes != null || $itemmenu->notes != '') {
          $print->text(self::line('notes :' . $itemmenu->notes, "",  0));
        }
      }
      $print->text(self::separator("-", $charPerLine));
      $print->text($data_order->total_item . " Items" . "\n");
      $print->setJustification(Printer::JUSTIFY_RIGHT);

      $isInclusiveTax = self::ResolveFlagInclusiveTax($data_order);
      $taxBreakdown = self::GetTaxBreakdownByType($data_order->order_number);
      $serviceChargeBreakdown = self::GetServiceChargeBreakdown($data_order->order_number);

      $print->text("\n");

      if ($data_order->total_discount > 0) {
        $print->text(self::threeline2("", "Subtotal :", number_format($displaySubtotal, 0, ',', '.'), $charPerLine));
        $print->text(self::threeline2("", "Discount :", "-" . number_format($data_order->total_discount, 0, ',', '.'), $charPerLine));
        $print->text(self::separator("-", $charPerLine));
      }

      // exclusive: breakdown pajak per tax_type DULU, baru Service Charge DI BAWAHNYA (urutan
      // tax lalu service charge, bukan sebaliknya -- keputusan user 2026-11-19). inclusive --
      // KEDUANYA gak nongol di sini, soalnya flag_inclusive_tax ngebungkus TAX_RATE +
      // SERVICE_CHARGE_RATE SEKALIGUS (CalculateLineItem(): $price / (1 + (taxRate +
      // serviceChargeRate)/100)) -- jadi kalau inclusive, harga udah termasuk DUA-DUANYA, bukan
      // cuma pajak. Masing-masing dapet baris "Price Inclusive of ..." sendiri di bawah (lihat
      // dekat Change/Grand Total di bawah), sama urutan tax-dulu-baru-service-charge.
      if ($isInclusiveTax === false) {
        foreach ($taxBreakdown as $taxTypeLabel => $taxAmount) {
          $print->text(self::threeline2("", $taxTypeLabel . " :", number_format($taxAmount, 0, ',', '.'), $charPerLine));
        }
        foreach ($serviceChargeBreakdown as $serviceChargeLabel => $serviceChargeAmount) {
          $print->text(self::threeline2("", $serviceChargeLabel . " :", number_format($serviceChargeAmount, 0, ',', '.'), $charPerLine));
        }
      }

      // Delivery Cost & Order Fee (2026-11-19, AKTIF -- sebelumnya commented-out) -- HEADER-LEVEL
      // (1 nilai per order di tr_order.delivery_cost/order_fee, BUKAN per-item kayak service
      // charge/tax), jadi baca langsung dari $data_order, gak perlu breakdown/GROUP BY apapun.
      // Posisi SENGAJA MENEMPEL LANGSUNG DI ATAS Grand Total (baris terakhir sebelum itu),
      // SELALU muncul apapun status inclusive/exclusive -- ini biaya tambahan terpisah, BUKAN
      // bagian dari flag_inclusive_tax. Skip baris kalau nilainya 0.
      if ($data_order->delivery_cost > 0) {
        $print->text(self::threeline2("", "Delivery Cost :", number_format($data_order->delivery_cost, 0, ',', '.'), $charPerLine));
      }
      if ($data_order->order_fee > 0) {
        $print->text(self::threeline2("", "Order Fee :", number_format($data_order->order_fee, 0, ',', '.'), $charPerLine));
      }

      $print->setEmphasis(true);
      $print->setTextSize(1, 2); // gedene
      $print->text(self::threeline2("", "Grand Total :", number_format($data_order->total_billing, 0, ',', '.'), $charPerLine));
      $print->setTextSize(1, 1); //normal e
      $print->setEmphasis(false);

      $print->text("\n");
      foreach ($detail_payment as $itempayment) {
        $print->text(self::threeline2("", $itempayment->payment_method_name, number_format($itempayment->payment_amount, 0, ',', '.'), $charPerLine));
      }

      // $print->text("Order Fee : 5.000"."\n");
      // $print->text("Grand Total : 57.000"."\n");
      // $print->text("Qris BCA : 57.000"."\n");

      // $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::threeline2("", "Change :", "0", $charPerLine));
      // Price Inclusive -- 1 baris PER tax_type/service_charge_rate (bukan digabung jadi 1
      // baris), soalnya label gabungan bisa lebih panjang dari charPerLine (kolom 40 cuma
      // nyisa 28 buat label di threeline2), jadi overflow/wrap gak rapi di printer thermal.
      // Dipisah per baris -- masing-masing nominalnya sendiri, aman berapa pun jumlahnya.
      // Tax DULU, baru Service Charge DI BAWAHNYA (sama urutan breakdown exclusive di atas).
      // Label "Service Charge" disingkat "SC" KHUSUS DI SINI (bukan di breakdown exclusive biasa
      // yang masih muat) -- prefix "Price Inclusive of " + "Service Charge (5%)" udah 40 karakter,
      // pas/lewat batas 28 kolom threeline2; "SC (5%)" bikin total 28 karakter, pas aman.
      if ($isInclusiveTax !== false) {
        foreach ($taxBreakdown as $taxTypeLabel => $taxAmount) {
          $print->text(self::threeline2("", "Price Inclusive of " . $taxTypeLabel . " :", number_format($taxAmount, 0, ',', '.'), $charPerLine));
        }
        foreach ($serviceChargeBreakdown as $serviceChargeLabel => $serviceChargeAmount) {
          $shortLabel = str_replace('Service Charge', 'SC', $serviceChargeLabel);
          $print->text(self::threeline2("", "Price Inclusive of " . $shortLabel . " :", number_format($serviceChargeAmount, 0, ',', '.'), $charPerLine));
        }
      }

      $print->text(self::separator("-", $charPerLine));
      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->text($textFooter);

      // footer image jika ada
      if (!empty($branch->image_footer_src)) {
        $footerSrc = public_path(ltrim($branch->image_footer_src, '/'));
        if (file_exists($footerSrc) && self::resizeGambar($footerSrc, 150, public_path('footer_resize.png')) === true) {
          $imageFooter = EscposImage::load(public_path('footer_resize.png'), false);
          $print->text("\n");
          $print->bitImage($imageFooter);
        }
      }

      $print->feed(2);
      $print->cut();
      $print->close();
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }

  // ResolveTopupPrintData: satu-satunya tempat narik data buat struk top-up, dari reference_number
  // doang -- dipakai BARENG sama PrintTopup() (server-side ESC/POS) dan
  // KioskController::GetTopupPrintData() (varian JSON buat flag_printer_frontend=true), pola sama
  // persis PrintServices::ResolveFlagInclusiveTax()/GetTaxBreakdownByType() yang direuse
  // GetPrintData() buat struk order. Data topup ditarik LIVE dari sudobridge (CheckTopupStatus,
  // stateless, Laravel gak nyimpen ulang) -- payment_method_name doang yang diresolve lokal dari
  // mr_payment_method. Return null kalau topup belum "paid" (belum ada struk buat itu).
  public static function ResolveTopupPrintData(string $reference_number): ?array
  {
    $data = (new MemberBalanceServices())->CheckTopupStatus($reference_number);
    if (($data['status'] ?? null) !== 'paid') {
      return null;
    }

    $paymentMethodName = null;
    if (!empty($data['payment_gateway_code'])) {
      $paymentMethod = DB::table('mr_payment_method')->where('payment_gateway_code', $data['payment_gateway_code'])->first();
      $paymentMethodName = $paymentMethod->name ?? null;
    }

    return [
      'reference_number' => $reference_number,
      'terminal_id' => $data['terminal_id'] ?? null,
      'amount' => $data['amount'] ?? '0',
      'member_name' => $data['member_name'] ?? '',
      'phone_number' => $data['member_phone_number'] ?? '',
      'payment_method_name' => $paymentMethodName ?? '-',
      'balance_after' => $data['balance_after'] ?? '0',
      'paid_at' => $data['paid_at'] ?? now()->toDateTimeString(),
    ];
  }

  // PrintTopup: struk top-up saldo member (dompet digital) -- Kiosk. Cuma butuh reference_number
  // (buat narik data via ResolveTopupPrintData()) + station_id (dari mana printer_name/line_character
  // diresolve) -- pemanggil (KioskController) yang nentuin station_id-nya (biasanya
  // SettingModel::first()->default_station, SAMA pola PrintPayment() struk order -- BUKAN
  // mr_terminal.receipt_station_id, field itu ada di skema tapi gak dipakai buat routing print
  // manapun di sistem ini). Disepakati 2026-08-28, direvisi jadi 2-param standar (reference_number
  // + station_id) biar konsisten & gampang dipanggil ulang (reprint) dari mana aja.
  public static function PrintTopup(string $reference_number, int $station_id)
  {
    try {
      $topupData = self::ResolveTopupPrintData($reference_number);
      if (!$topupData) {
        return;
      }

      $data_station = StationModel::where('id', $station_id)->first();
      if (!$data_station) {
        return;
      }

      $konektor = self::resolvePrintConnector($data_station);
      $print = new Printer($konektor);
      $branch = BranchModel::first();

      $textHeader = $branch->printing_header;
      $textFooter = $branch->printing_footer;
      $charPerLine = $data_station->line_character;

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->text(self::separator("=", $charPerLine));

      // logo header jika ada -- TANPA fallback ke logo_resize.png lagi (2026-11-17, keputusan
      // user), sama pola image_footer_src (skip total kalau branch belum pasang logo custom,
      // bukan nyetak logo default bawaan aplikasi).
      if (!empty($branch->logo_header_src)) {
        $logoSrc = public_path(ltrim($branch->logo_header_src, '/'));
        // cek hasil resize (=== true) -- kalau gagal, JANGAN muat logo_resize.png sisa lama
        // (logo basi tercetak), cukup lewati logo.
        if (file_exists($logoSrc) && self::resizeGambar($logoSrc, self::LOGO_PRINT_WIDTH, public_path('logo_resize.png')) === true) {
          $imageLogo = EscposImage::load(public_path("logo_resize.png"), false);
          $print->bitImage($imageLogo);
          $print->text("\n");
        }
      }

      $print->setEmphasis(true);
      $print->text("$textHeader\n");
      $print->setEmphasis(false);

      $print->setTextSize(1, 2);
      $print->text("MEMBER TOP-UP TRANSACTION\n");
      $print->setTextSize(1, 1);

      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text(self::separator("-", $charPerLine));
      $print->text("Reference No. : " . $topupData['reference_number'] . "\n");
      $print->text("Date & Time   : " . $topupData['paid_at'] . "\n");
      $print->text("Member Name   : " . $topupData['member_name'] . "\n");
      $print->text("Payment Method: " . $topupData['payment_method_name'] . "\n");
      $print->text(self::separator("-", $charPerLine));

      // Previous Balance dihitung (balance_after - amount) -- sudobridge cuma ngirim
      // balance_after, gak ada field balance_before di response check-status.
      $topUpAmount = (float) $topupData['amount'];
      $currentBalance = (float) $topupData['balance_after'];
      $previousBalance = $currentBalance - $topUpAmount;

      // kirikakan() (bukan threeline2()) -- label rata KIRI dengan lebar tetap biar titik dua
      // sejajar antar baris, threeline2() rata kanan (titik dua-nya gak sejajar).
      $print->text(self::kirikakan("Top-Up Amount   :", "Rp " . number_format($topUpAmount, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Previous Balance:", "Rp " . number_format($previousBalance, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Current Balance :", "Rp " . number_format($currentBalance, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->text($textFooter);

      if (!empty($branch->image_footer_src)) {
        $footerSrc = public_path(ltrim($branch->image_footer_src, '/'));
        if (file_exists($footerSrc) && self::resizeGambar($footerSrc, 150, public_path('footer_resize.png')) === true) {
          $imageFooter = EscposImage::load(public_path('footer_resize.png'), false);
          $print->text("\n");
          $print->bitImage($imageFooter);
        }
      }

      $print->text("\n");
      $print->text(self::separator("=", $charPerLine));

      $print->feed(2);
      $print->cut();
      $print->close();
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }

  // PrintBill: $station_id (2026-11-12, pengganti mr_setting.default_station) WAJIB di-resolve
  // caller SEBELUM manggil ini -- sama pola & alasan seperti PrintPayment() di atas.
  public static function PrintBill(string $order_number, ?int $station_id)
  {
    try {
      $data_order = TrOrderModel::leftJoin('mr_member', 'tr_order.member_id', '=', 'mr_member.id')
        ->select('tr_order.*', 'mr_member.name as member_name')
        ->where('tr_order.order_number', $order_number)->first();

      $table_section =  TableSectionModel::where('id', $data_order->table_section_id)->first();
      if (!$table_section) {
        Log::info("table section tidak ditemukan!");
        return;
      }

      $data_station = StationModel::where('id', $station_id)->first();

      if (!$data_station) {
        return;
      }

      $data_order_detail = DB::select("
      SELECT
      trod.*,
      mi.name as menu_name,
      mp.name as promo_name
      FROM tr_order_detail trod
      JOIN mr_item_conv mic on mic.id = trod.menu_id
      JOIN mr_item mi on mi.id = mic.item_id
      LEFT JOIN mr_promo mp on mp.id = trod.promo_id
      WHERE trod.order_number = ? 
      ", [$order_number]);
      $data_visitpurpose = MasterVisitPurposeModel::where('id', $data_order->visit_purpose_id)->first();

      $konektor = self::resolvePrintConnector($data_station);
      $print = new Printer($konektor);
      /////////////////////
      // self::resizeGambar(public_path("img/logo1.png"), 165);
      // $imageLogo = EscposImage::load(public_path("logo_resize.png"), false);

      $order_number = $data_order->order_number;
      $charPerLine = $data_station->line_character;
      $table_section_name = $table_section->name;
      $visitpurpose_name = $data_visitpurpose->name;
      $last_batch = $data_order->total_batch;
      $pax = $data_order->pax;

      $order_in  = $data_order->order_in;
      $order_queue = $data_order->order_queue;
      $info  = $data_order->order_name;
      if (!empty($data_order->member_name)) {
        $info = $data_order->member_name . " / " . $info;
      }
      $cashier  = $data_order->chasier_name;

      if ($data_order->status == 'cancel') {
        $print->setEmphasis(true);
        $print->setTextSize(2, 2);
        $print->text("CANCEL ORDER\n");

        if ($data_order->cancel_print_ke != 0) {
          $print->setTextSize(1, 2);
          $print->text("COPY " . ($data_order->cancel_print_ke + 1) . "\n");
        }
        $print->setTextSize(1, 1);
        TrOrderModel::where('order_number', $order_number)->update(['cancel_print_ke' => $data_order->cancel_print_ke + 1]);
        $print->setEmphasis(false);
      }

      // NOT PAID (2026-11-19, baru, permintaan owner) -- blok besar & mencolok DI ATAS
      // (PrintBill() gak pernah ambil header branch/logo sama sekali, jadi posisi paling atas
      // struk ini SEJAJAR blok CANCEL ORDER di atas, bukan nempel info order di bawahnya).
      // SELALU "NOT PAID" buat status pending MAUPUN hold (dua-duanya sama-sama "belum lunas")
      // -- beda dari baris Status kecil di bawah yang labelnya dibedain per status (NOT PAID
      // buat pending, HOLD buat hold). Baris Status kecil TETAP ada, ini TAMBAHAN terpisah,
      // bukan pengganti. Styling disamakan persis pola CANCEL ORDER (setTextSize(2,2) +
      // setEmphasis), ditambah setJustification(CENTER) eksplisit (CANCEL ORDER di atas gak
      // nyetelnya sendiri, ngandelin state sebelumnya -- biar blok baru ini gak gitu juga).
      if ($data_order->status == 'pending' || $data_order->status == 'hold') {
        $print->setJustification(Printer::JUSTIFY_CENTER);
        $print->setEmphasis(true);
        $print->setTextSize(2, 2);
        $print->text("NOT PAID\n");
        $print->setTextSize(1, 1);
        $print->setEmphasis(false);
      }

      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text(self::separator("-", $charPerLine));


      // $print->text("Sales No    : ".$salesNo."\n");
      // $print->text("Date        : " . $data_order->order_date . "\n");
      $print->text("No          : " . $order_number . "\n");
      $print->text("Time In     : " . $order_in . "\n");
      $print->text("Customer    : " . $info . "\n");
      $print->text("Table       : " . $table_section->name . "\n");
      $print->text("Purpose     : " . $visitpurpose_name . "\n");
      $print->text("Pax         : " . $pax . "\n");
      $print->text("Cashier     : " . $cashier . "\n");
      $print->text("Source      : " . strtoupper($data_order->order_source) . "\n");

      $print->text("Status      : ");
      $print->setEmphasis(true);
      if ($data_order->status == 'pending') {
        $print->text("NOT PAID" . "\n");
      } else if ($data_order->status == 'hold') {
        // hold (2026-11-19, baru) -- beda label dari pending, label ini APA ADANYA dari nilai
        // kolom status (uppercase doang), BUKAN "NOT PAID" -- beda dari blok besar di bawah
        // separator yang SELALU "NOT PAID" buat kedua status (pending & hold sama-sama belum
        // lunas, tapi label di sini sengaja dibedain biar jelas order ini lagi di-hold).
        $print->text("HOLD" . "\n");
      } else if ($data_order->status == 'cancel') {
        $print->text("CANCELED" . " / " . $data_order->cancel_notes . "\n");
      }
      $print->setEmphasis(false);

      $print->text(self::separator("-", $charPerLine));

      $displaySubtotal = 0;
      foreach ($data_order_detail as $itemmenu) {
        // Harga per-baris item (dan Subtotal di bawah) itu SEBELUM diskon -- pakai net_price
        // (net-of-tax, sebelum diskon, kolom ini dulu bernama dpp sebelum rename 2026-11-18) x
        // (1 + tax_rate) buat balikin harga aslinya, BUKAN $itemmenu->total (yang sekarang udah
        // net-of-discount sejak restrukturisasi kolom), soalnya diskonnya sendiri udah dicetak
        // kePisah di baris "% Promo" di bawah tiap item -- kalau pakai ->total di sini, diskon
        // jadi keitung dobel secara visual.
        $displayItemPrice = $itemmenu->qty * $itemmenu->net_price * (1 + $itemmenu->tax_rate / 100);
        $displaySubtotal += $displayItemPrice;
        $print->text(self::threeline($itemmenu->qty, $itemmenu->menu_name, number_format($displayItemPrice, 0, ',', '.'), $charPerLine));
        $totalItemDiscount = $itemmenu->qty * $itemmenu->discount_amount; // discount_amount per satuan
        $listpackagedetail = DB::select("
        SELECT
          trod.*,
          mi.name as menu_name,
          mp.name as promo_name
        FROM tr_order_detail_package trod
        JOIN mr_item_conv mic on mic.id = trod.menu_id
        JOIN mr_item mi on mi.id = mic.item_id
        LEFT JOIN mr_promo mp on mp.id = trod.promo_id

        WHERE tr_order_detail_ulid = ?", [$itemmenu->ulid]);

        foreach ($listpackagedetail as $itempackage) {
          if (count($listpackagedetail) > 0) {
            $displayPackagePrice = $itemmenu->qty * $itempackage->qty * $itempackage->net_price * (1 + $itempackage->tax_rate / 100);
            $displaySubtotal += $displayPackagePrice;
            // qty yang dicetak = total terjual (qty menu x qty package per porsi), selaras dengan harganya.
            $print->text(self::threeline("", " " . ($itemmenu->qty * $itempackage->qty) . " " . $itempackage->menu_name, number_format($displayPackagePrice, 0, ',', '.'), $charPerLine));
            $totalItemDiscount += $itemmenu->qty * $itempackage->qty * $itempackage->discount_amount;

            if ($itempackage->notes != null || $itempackage->notes != '') {
              $print->text(self::threeline("", " *" . $itempackage->notes, '', $charPerLine));
            }
          }
        }

        if ($totalItemDiscount > 0) {
          $promoNameLabel = $itemmenu->promo_name ? " % " . $itemmenu->promo_name : " % Promo";
          $print->text(self::threeline("", $promoNameLabel, "-" . number_format($totalItemDiscount, 0, ',', '.'), $charPerLine));
        }

        if ($itemmenu->notes != null || $itemmenu->notes != '') {
          $print->text(self::line('notes :' . $itemmenu->notes, "",  0));
        }
      }

      $print->text(self::separator("-", $charPerLine));
      $print->text($data_order->total_item . " Items" . "\n");
      $print->setJustification(Printer::JUSTIFY_RIGHT);

      $isInclusiveTax = self::ResolveFlagInclusiveTax($data_order);
      $taxBreakdown = self::GetTaxBreakdownByType($data_order->order_number);
      $serviceChargeBreakdown = self::GetServiceChargeBreakdown($data_order->order_number);

      $print->text("\n");
      if ($data_order->total_discount > 0) {
        $print->text(self::threeline2("", "Subtotal :", number_format($displaySubtotal, 0, ',', '.'), $charPerLine));
        $print->text(self::threeline2("", "Discount :", "-" . number_format($data_order->total_discount, 0, ',', '.'), $charPerLine));
        $print->text(self::separator("-", $charPerLine));
      }

      // Tax & Service Charge -- SAMA POLA PrintPayment() di atas: cuma tampil di sini kalau
      // EXCLUSIVE, urutan Tax DULU baru Service Charge DI BAWAHNYA. flag_inclusive_tax
      // ngebungkus tax_rate+service_charge_rate SEKALIGUS (CalculateLineItem() OrderServices.php),
      // jadi inclusive = dua-duanya udah termasuk harga -- makanya dua-duanya digeser ke
      // "Price Inclusive of ..." di bawah.
      if ($isInclusiveTax === false) {
        foreach ($taxBreakdown as $taxTypeLabel => $taxAmount) {
          $print->text(self::threeline2("", $taxTypeLabel . " :", number_format($taxAmount, 0, ',', '.'), $charPerLine));
        }
        foreach ($serviceChargeBreakdown as $serviceChargeLabel => $serviceChargeAmount) {
          $print->text(self::threeline2("", $serviceChargeLabel . " :", number_format($serviceChargeAmount, 0, ',', '.'), $charPerLine));
        }
      }

      // Delivery Cost & Order Fee -- SAMA POLA PrintPayment() di atas: header-level, posisi
      // SENGAJA MENEMPEL LANGSUNG DI ATAS Grand Total, SELALU muncul apapun inclusive/exclusive
      // (bukan bagian flag_inclusive_tax).
      if ($data_order->delivery_cost > 0) {
        $print->text(self::threeline2("", "Delivery Cost :", number_format($data_order->delivery_cost, 0, ',', '.'), $charPerLine));
      }
      if ($data_order->order_fee > 0) {
        $print->text(self::threeline2("", "Order Fee :", number_format($data_order->order_fee, 0, ',', '.'), $charPerLine));
      }

      $print->setEmphasis(true);
      $print->setTextSize(1, 2); // gedene
      $print->text(self::threeline2("", "Grand Total :", number_format($data_order->total_billing, 0, ',', '.'), $charPerLine));
      $print->setTextSize(1, 1); //normal e
      $print->setEmphasis(false);

      $print->text("\n");

      // Price Inclusive -- 1 baris PER tax_type/service_charge_rate, sama alasan & pola
      // PrintPayment() di atas (label gabungan berisiko overflow kolom threeline2). Tax DULU,
      // baru Service Charge DI BAWAHNYA (sama urutan breakdown exclusive di atas). Label
      // disingkat "SC" KHUSUS DI SINI, sama alasan PrintPayment() (prefix "Price Inclusive of"
      // bikin kepanjangan).
      if ($isInclusiveTax !== false) {
        foreach ($taxBreakdown as $taxTypeLabel => $taxAmount) {
          $print->text(self::threeline2("", "Price Inclusive of " . $taxTypeLabel . " :", number_format($taxAmount, 0, ',', '.'), $charPerLine));
        }
        foreach ($serviceChargeBreakdown as $serviceChargeLabel => $serviceChargeAmount) {
          $shortLabel = str_replace('Service Charge', 'SC', $serviceChargeLabel);
          $print->text(self::threeline2("", "Price Inclusive of " . $shortLabel . " :", number_format($serviceChargeAmount, 0, ',', '.'), $charPerLine));
        }
      }
      $print->text(self::separator("-", $charPerLine));
      $print->setJustification(Printer::JUSTIFY_CENTER);

      $print->feed(2);
      $print->cut();
      $print->close();
    } catch (\Throwable $e) {
      Log::info($e);
    }
  }

  // static function PrintReport($ulid, $is_dayshift_detail = false)
  // {
  //   $datareport = null;
  //   if (!$is_dayshift_detail) {
  //     try {
  //       $datareport = DayShiftServices::GetReport($ulid);
  //     } catch (\Throwable $e) {
  //       throw $e;
  //     }
  //   } else {
  //     try {
  //       $datareport = DayShiftServices::GetReportByShiftDetail($ulid);
  //     } catch (\Throwable $e) {
  //       throw $e;
  //     }
  //   }
  //   $branch = BranchModel::first();
  //   $setting = SettingModel::first();
  //   $data_station = StationModel::where('id', $setting->default_station)->first();
  //   if (!$data_station) {
  //     return;
  //   }
  //   // Log::info($datareport);

  //   $konektor = new WindowsPrintConnector($data_station->printer_name);
  //   $print = new Printer($konektor);
  //   $charPerLine = $data_station->line_character;

  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   $print->setEmphasis();
  //   $print->text("START\n");
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("*", $charPerLine));
  //   $print->setEmphasis();
  //   $print->text("DAYSHIFT REPORT\n");
  //   $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $print->text(self::separator("=", $charPerLine));


  //   $print->feed(1);
  //   $print->text("Branch Name      : " . $branch->branch_name . "\n");
  //   $print->text("Cashier          : " . "JUSE" . "\n");
  //   $print->text("Print Time       : " . now() . "\n");

  //   if ($datareport['dayshift']->start_time && $datareport['dayshift']->end_time) {
  //     $print->text("\nShift Number     : " .  $datareport['dayshift']->shift_queue . "\n");
  //     $print->text("Shift Start      : " . $datareport['dayshift']->start_time . "\n");
  //     $print->text("Shift End        : " . $datareport['dayshift']->end_time . "\n");
  //   } else {
  //     $print->text("\nShift Number     : END DAY\n");
  //     $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
  //     $print->text("Day End          : " . (($datareport['dayshift']->dayout_time != null) ? $datareport['dayshift']->dayout_time : 'RUNNING') . "\n");
  //   }


  //   $print->text(self::separator("-", $charPerLine));
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("SUMMARY REPORT\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $sales_recap = $datareport['sales_recapitulation'];

  //   $print->text(self::kirikakan("Pending             :", number_format($sales_recap[0]["amount"], 0, ',', '.'), $charPerLine));
  //   // $print->text(self::kirikakan("Sales               :", number_format($sales_total, 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Discount            :", 0, $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Net Sales           :", number_format($sales_recap[1]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->text(self::kirikakan("Delivery Cost Total :", number_format($sales_recap[2]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("OrderFee Total      :", number_format($sales_recap[3]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("SC                  :", number_format($sales_recap[4]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("PB1                 :", number_format($sales_recap[6]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("VAT                 :", number_format($sales_recap[7]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Platform Fee        :", number_format($sales_recap[5]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Voucher Sales       :", 0, $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Gross Sales         :", number_format($sales_recap[8]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->text(self::kirikakan("Number Of Pax       :", $sales_recap[9]["amount"], $charPerLine));
  //   $print->text(self::kirikakan("Avg NetSales /Pax   :", number_format($sales_recap[10]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Avg GrossSales /Pax :", number_format($sales_recap[11]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Number Of Bills     :", $sales_recap[12]["amount"], $charPerLine));
  //   $print->text(self::kirikakan("Avg NetSales /Bill  :", number_format($sales_recap[13]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Avg GrossSales /Bill:", number_format($sales_recap[14]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("PAYMENT METHOD REPORT\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $totalpayment = 0;
  //   foreach ($datareport['payment_recapitulation'] as $item) {
  //     $totalpayment += $item->payment_amount;
  //     $print->text(self::kirikakan($item->payment_method_name, number_format($item->payment_amount, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Total Payment", number_format($totalpayment, 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));

  //   // ///////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY MENU\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_menu'] as $item) {
  //     $print->text(self::threeline($item->qty, $item->menu_name, number_format($item->sub_total, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));

  //   // ////////////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY CATEGORY\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_category'] as $item) {
  //     $print->text(self::threeline($item->qty, $item->category_name, number_format($item->sub_total, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));

  //   // ////////////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY TABLE\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_table'] as $item) {
  //     $print->text(self::threeline($item->total_order, $item->table_name, number_format($item->total_amount, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));


  //   $print->feed(1);
  //   $print->text(self::separator("*", $charPerLine));
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   $print->setEmphasis();
  //   $print->text("END\n");


  //   $print->feed(2);
  //   $print->cut();
  //   $print->close();
  // }
  // PrintEndDay: $request (2026-11-12, pengganti mr_setting.default_station) dipakai resolve
  // station_id lewat RetrieveReceiptStationIdFromSession() -- caller tetap WAJIB bisa manggil ini
  // tanpa $request (fallback null -> RetrieveReceiptStationIdFromSession null-safe -> no-op).
  // $stationIdOverride (2026-11-23, BARU) -- dipakai PrintJobController::endDay() (endpoint
  // internal /internal/print/end-day, dipanggil non-blocking lewat PrintServices::dispatchPrintJob(),
  // TIDAK punya objek Request HTTP user asli) -- caller yang MASIH punya $request asli
  // (controller/service) resolve station_id duluan, kirim sebagai parameter body HTTP. Override
  // menang kalau diisi, $request tetap jadi fallback (misal dipanggil langsung tanpa override,
  // behavior lama APA ADANYA).
  static function PrintEndDay($dayshift_ulid, $request = null, ?int $stationIdOverride = null)
  {
    $datareport = null;

    try {
      $datareport = DayShiftServices::GetReportDayshiftorEndDay($dayshift_ulid);
    } catch (\Throwable $e) {
      throw $e;
    }

    // Cashier di struk End Day = yang beneran endday (tr_dayshift.dayout_user_id, udah
    // dipastikan keisi oleh DayShiftServices::EndDay()) -- data dayshift-nya udah ada di
    // $datareport, tinggal lookup nama usernya.
    $dayin_user_fullname = DB::table('mr_user')
      ->where('id', $datareport['dayshift']->dayout_user_id)
      ->value('fullname') ?? '';



    // Log::info($datareport["sales_recapitulation"]);
    // return;


    $branch = BranchModel::first();
    $station_id = $stationIdOverride ?? self::RetrieveReceiptStationIdFromSession($request);
    $data_station = StationModel::where('id', $station_id)->first();
    if (!$data_station) {
      return;
    }
    $printReportSetting = self::resolvePrintReportSetting();
    // Log::info($datareport);

    $konektor = self::resolvePrintConnector($data_station);
    $print = new Printer($konektor);
    $charPerLine = $data_station->line_character;

    $print->setJustification(Printer::JUSTIFY_CENTER);
    // $print->setEmphasis();
    // $print->text("START\n");
    // $print->setEmphasis(false);
    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis();
    $print->text("END OF DAY REPORT\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    // $print->text(self::separator("=", $charPerLine));


    $print->feed(1);
    $print->text("Branch Name      : " . $branch->branch_name . "\n");
    $print->text("Cashier          : " . $dayin_user_fullname . "\n");
    $print->text("Print Time       : " . now() . "\n");

    // $jumlahsparate = count($datareport['dayshift_detail']);
    // if ($jumlahsparate == 0) {
    // $print->text("\nShift Number     : " .  1 . "\n");
    // } else {
    // $print->text("\nShift Number     : " .  $jumlahsparate + 1 . "\n");
    // }
    // if ($jumlahsparate >= 1) {
    Log::info($datareport['dayshift_detail']);
    // $print->text("Shift Start      : " . $datareport['dayshift_detail']->last()->shift_time . "\n");
    // } else {
    $print->feed(1);

    $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
    $print->text("Day End          : " . $datareport['dayshift']->dayout_time . "\n");
    // }
    // return;
    // if($datareport['dayshift']->dayout_time)
    // $print->text("Shift End        : "  . "\n");
    // } else {
    //   $print->text("\nShift Number     : END DAY\n");
    //   $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
    //   $print->text("Day End          : " . (($datareport['dayshift']->dayout_time != null) ? $datareport['dayshift']->dayout_time : 'RUNNING') . "\n");
    // }


    $print->text(self::separator("-", $charPerLine));

    // print_report_setting (2026-11-04): tiap section di bawah dibungkus toggle
    // mr_branch_pos_print_report_setting (prefix "endday_" -- fungsi ini struk End Day). Section
    // yang di-skip gak nyetak judul/baris apa pun sama sekali, bukan cuma dikosongin isinya.
    if ($printReportSetting->endday_sales_summary) {
      $print->feed(1);
      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis();
      $print->text("SALES SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $sales_recap = $datareport['sales_recapitulation'];

      // 2026-11-24: semua nilai dibaca BY KEY lewat DayShiftServices::recapAmount(), BUKAN index
      // posisi ($sales_recap[13] dst) -- index lama bergeser 1 dari urutan array sebenarnya (PB1
      // kebaca VAT, VAT kebaca Gross Sales, Gross Sales kebaca Pax Total, Total Bills kebaca Avg
      // Netsales Per Bill). Total Bills = SUM(total_billing) order paid (AMOUNT); jumlah order paid
      // dicetak di baris "Bill Count"; Average / Bill = Total Bills / Bill Count.
      $recapAmt = fn(string $key) => DayShiftServices::recapAmount($sales_recap, $key);
      $print->text(self::kirikakan("Total Bills       :", number_format($recapAmt("Total Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Bill Count        :", number_format($recapAmt("Number Of Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Average / Bill    :", number_format($recapAmt("Avg Gross Sales Per Bill"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("On Hold           :", number_format($recapAmt("Hold Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Pending           :", number_format($recapAmt("Pending Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Other Cost        :", number_format($recapAmt("Other Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Sales (Subtotal)  :", number_format($recapAmt("Sales Subtotal"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Discount          :", number_format($recapAmt("Discount Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("DPP               :", number_format($datareport['dpp_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Service Charge    :", number_format($recapAmt("Netsales Service Charge"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Order Fee         :", number_format($recapAmt("Netsales Order Fee"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Delivery Cost     :", number_format($recapAmt("Netsales Delivery Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Rounding          :", number_format($recapAmt("Rounding"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("PB1               :", number_format($recapAmt("Netsales PB1 Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("VAT               :", number_format($recapAmt("Netsales VAT Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Total Tax         :", number_format($datareport['total_tax_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Net Sales         :", number_format($recapAmt("Net Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Gross Sales       :", number_format($recapAmt("Gross Sales"), 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
    }

    if ($printReportSetting->endday_sales_type_summary) {
      // SALES TYPE SUMMARY (baru) -- breakdown per visit_purpose (Dine In/Takeaway/dst).
      $salesTypeRows = [];
      foreach ($datareport['sales_by_visit_purpose'] as $item) {
        $salesTypeRows[] = ["label" => $item->visit_purpose_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "SALES TYPE SUMMARY", $salesTypeRows, "Total Sales Type", $charPerLine);
    }

    if ($printReportSetting->endday_order_source_summary) {
      // ORDER SOURCE SUMMARY (baru) -- 4 kategori FIXED (pos/qr/mobile/kiosk), selalu ditampilkan
      // semua walau salah satu belum ada transaksi (0), BUKAN cuma yang ada datanya doang.
      $orderSourceLabels = ["pos" => "POS", "qr" => "QR Order", "mobile" => "Mobile App", "kiosk" => "Kiosk"];
      $orderSourceByKey = [];
      foreach ($datareport['sales_by_order_source'] as $item) {
        $orderSourceByKey[$item->order_source] = $item;
      }
      $orderSourceRows = [];
      foreach ($orderSourceLabels as $key => $label) {
        $found = $orderSourceByKey[$key] ?? null;
        $orderSourceRows[] = [
          "label" => $label,
          "qty" => $found->qty ?? 0,
          "amount" => $found->total_amount ?? 0,
        ];
      }
      self::printBreakdownSection($print, "ORDER SOURCE SUMMARY", $orderSourceRows, "Total Order Source", $charPerLine);
    }

    if ($printReportSetting->endday_item_category_summary) {
      // CATEGORY SUMMARY (2026-11-23, rename dari "ITEM CATEGORY SUMMARY") -- reuse sales_by_category
      // yang UDAH ADA (dulu section ini namanya "NET SALES BY CATEGORY", di-comment-out -- sekarang
      // diaktifkan lagi dengan format baru). Kolom setting (endday_item_category_summary) TETAP NAMA
      // LAMA -- cuma teks yang tercetak yang diganti, bukan kolom DB (hindari migration).
      $itemCategoryRows = [];
      foreach ($datareport['sales_by_category'] as $item) {
        $itemCategoryRows[] = ["label" => $item->category_name, "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printBreakdownSection($print, "CATEGORY SUMMARY", $itemCategoryRows, "Total Category", $charPerLine);
    }

    // ITEM BY CATEGORY SUMMARY (2026-11-23, BARU) -- breakdown NESTED kategori->item, BEDA dari
    // CATEGORY SUMMARY di atas (itu FLAT per kategori doang).
    if ($printReportSetting->endday_item_by_category_summary) {
      $categoryItemRows = [];
      foreach ($datareport['sales_by_category_item'] as $item) {
        $categoryItemRows[] = ["category_name" => $item->category_name, "menu_name" => $item->menu_name, "is_body" => (int) ($item->is_body ?? 0), "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printCategoryItemBreakdownSection($print, $categoryItemRows, $charPerLine);
    }

    if ($printReportSetting->endday_staff_sales_summary) {
      // STAFF SALES SUMMARY (baru) -- breakdown per created_by (user yang login pas order dibuat).
      $staffRows = [];
      foreach ($datareport['sales_by_staff'] as $item) {
        $staffRows[] = ["label" => $item->staff_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "STAFF SALES SUMMARY", $staffRows, "Total Staff Sales", $charPerLine);
    }

    if ($printReportSetting->endday_payment_method_summary) {
      // PAYMENT METHOD SUMMARY -- reuse payment_recapitulation yang UDAH ADA, sekarang pakai
      // format+persentase yang sama kayak section breakdown lain (dulu formatnya beda sendiri).
      $paymentRows = [];
      foreach ($datareport['payment_recapitulation'] as $item) {
        $paymentRows[] = ["label" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->payment_amount];
      }
      self::printBreakdownSection($print, "PAYMENT METHOD SUMMARY", $paymentRows, "Total Payment", $charPerLine);
    }

    if ($printReportSetting->endday_staff_payment_summary) {
      // STAFF PAYMENT SUMMARY -- dikelompokkan PER STAF (2026-10-22, lihat printStaffPaymentSection()).
      $staffPaymentRows = [];
      foreach ($datareport['sales_by_staff_payment'] as $item) {
        $staffPaymentRows[] = ["staff_name" => $item->staff_name, "payment_method_name" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->amount];
      }
      self::printStaffPaymentSection($print, $staffPaymentRows, $charPerLine);
    }

    if ($printReportSetting->endday_cash_flow_summary) {
      // CASH FLOW SUMMARY (baru) -- starting/actual cash dari tr_dayshift (diinput manual pas
      // Start Day/End Day), cash_in dihitung on-the-fly dari tr_order_payment metode CASH. cash_out
      // HARDCODE 0 -- BELUM ada tabel pencatatan pengeluaran kas di sistem ini (fitur lanjutan,
      // di luar scope sekarang), expected/variance tetap dihitung dari cash_out=0 biar formula &
      // strukturnya udah siap begitu fitur pencatatan pengeluaran beneran ada.
      $startingCash = (float) ($datareport['dayshift']->dayin_total ?? 0);
      $cashIn = (float) ($datareport['cash_in_total'] ?? 0);
      $cashOut = 0;
      $expectedCash = $startingCash + $cashIn; // 2026-11-24 (owner): expected = cash in + starting cash
      $actualCash = (float) ($datareport['dayshift']->dayout_total ?? 0);
      $variance = $actualCash - $expectedCash;
      $closingNote = $datareport['dayshift']->dayout_notes ?? '';

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis(true);
      $print->feed(1);
      $print->text("CASH FLOW SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $print->text(self::kirikakan("Starting Cash     :", number_format($startingCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash In           :", number_format($cashIn, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash Out          :", number_format($cashOut, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Expected Cash     :", number_format($expectedCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Actual Cash       :", number_format($actualCash, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Variance (Diff)   :", number_format($variance, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
      $print->text("Closing Note      :\n");
      if ($closingNote !== '') {
        $print->text($closingNote . "\n");
      }
      $print->text(self::separator("-", $charPerLine));
    }

    $print->feed(1);
    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis();

    $print->feed(2);
    $print->cut();
    $print->close();
  }

  // PrintReportDaysift sama kayak PrintEndDay, bedanya nampilin 3 cashier sekaligus:
  // yang start day, yang end day, dan yang lagi nge-print laporan ini sekarang.
  // $stationIdOverride/$cashierPrintFullnameOverride (2026-11-23, BARU) -- dipakai
  // PrintJobController::reportDaysift() (endpoint internal, dispatchPrintJob(), gak punya
  // $request HTTP user asli), sama pola override di PrintEndDay().
  static function PrintReportDaysift($dayshift_ulid, $request = null, ?int $stationIdOverride = null, ?string $cashierPrintFullnameOverride = null)
  {
    $datareport = null;

    try {
      $datareport = DayShiftServices::GetReportDayshiftorEndDay($dayshift_ulid);
    } catch (\Throwable $e) {
      throw $e;
    }

    $cashier_start_fullname = DB::table('mr_user')
      ->where('id', $datareport['dayshift']->dayin_user_id)
      ->value('fullname') ?? '';

    $cashier_end_fullname = DB::table('mr_user')
      ->where('id', $datareport['dayshift']->dayout_user_id)
      ->value('fullname') ?? '';

    $cashier_print_fullname = $cashierPrintFullnameOverride ?? self::getLoggedInUserFullname($request) ?? '';

    $branch = BranchModel::first();
    $station_id = $stationIdOverride ?? self::RetrieveReceiptStationIdFromSession($request);
    $data_station = StationModel::where('id', $station_id)->first();
    if (!$data_station) {
      return;
    }
    $printReportSetting = self::resolvePrintReportSetting();

    $konektor = self::resolvePrintConnector($data_station);
    $print = new Printer($konektor);
    $charPerLine = $data_station->line_character;

    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis(true);
    $print->text("END OF DAY REPORT\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);

    $print->feed(1);
    $print->text("Branch Name      : " . $branch->branch_name . "\n");
    $print->text("Cashier Start    : " . $cashier_start_fullname . "\n");
    $print->text("Cashier End      : " . $cashier_end_fullname . "\n");
    $print->text("Cashier Print    : " . $cashier_print_fullname . "\n");
    $print->text("Print Time       : " . now() . "\n");

    $print->feed(1);

    $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
    $print->text("Day End          : " . $datareport['dayshift']->dayout_time . "\n");

    $print->text(self::separator("-", $charPerLine));

    // print_report_setting (2026-11-04): SAMA PERSIS pola PrintEndDay() (prefix "endday_" juga
    // -- fungsi ini struk End Day versi multi-cashier), lihat komentar lengkap di sana.
    if ($printReportSetting->endday_sales_summary) {
      $print->feed(1);
      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis(true);
      $print->text("SALES SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $sales_recap = $datareport['sales_recapitulation'];

      // 2026-11-24: semua nilai dibaca BY KEY lewat DayShiftServices::recapAmount(), BUKAN index
      // posisi ($sales_recap[13] dst) -- index lama bergeser 1 dari urutan array sebenarnya (PB1
      // kebaca VAT, VAT kebaca Gross Sales, Gross Sales kebaca Pax Total, Total Bills kebaca Avg
      // Netsales Per Bill). Total Bills = SUM(total_billing) order paid (AMOUNT); jumlah order paid
      // dicetak di baris "Bill Count"; Average / Bill = Total Bills / Bill Count.
      $recapAmt = fn(string $key) => DayShiftServices::recapAmount($sales_recap, $key);
      $print->text(self::kirikakan("Total Bills       :", number_format($recapAmt("Total Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Bill Count        :", number_format($recapAmt("Number Of Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Average / Bill    :", number_format($recapAmt("Avg Gross Sales Per Bill"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("On Hold           :", number_format($recapAmt("Hold Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Pending           :", number_format($recapAmt("Pending Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Other Cost        :", number_format($recapAmt("Other Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Sales (Subtotal)  :", number_format($recapAmt("Sales Subtotal"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Discount          :", number_format($recapAmt("Discount Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("DPP               :", number_format($datareport['dpp_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Service Charge    :", number_format($recapAmt("Netsales Service Charge"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Order Fee         :", number_format($recapAmt("Netsales Order Fee"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Delivery Cost     :", number_format($recapAmt("Netsales Delivery Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Rounding          :", number_format($recapAmt("Rounding"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("PB1               :", number_format($recapAmt("Netsales PB1 Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("VAT               :", number_format($recapAmt("Netsales VAT Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Total Tax         :", number_format($datareport['total_tax_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Net Sales         :", number_format($recapAmt("Net Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Gross Sales       :", number_format($recapAmt("Gross Sales"), 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
    }

    if ($printReportSetting->endday_sales_type_summary) {
      $salesTypeRows = [];
      foreach ($datareport['sales_by_visit_purpose'] as $item) {
        $salesTypeRows[] = ["label" => $item->visit_purpose_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "SALES TYPE SUMMARY", $salesTypeRows, "Total Sales Type", $charPerLine);
    }

    if ($printReportSetting->endday_order_source_summary) {
      $orderSourceLabels = ["pos" => "POS", "qr" => "QR Order", "mobile" => "Mobile App", "kiosk" => "Kiosk"];
      $orderSourceByKey = [];
      foreach ($datareport['sales_by_order_source'] as $item) {
        $orderSourceByKey[$item->order_source] = $item;
      }
      $orderSourceRows = [];
      foreach ($orderSourceLabels as $key => $label) {
        $found = $orderSourceByKey[$key] ?? null;
        $orderSourceRows[] = [
          "label" => $label,
          "qty" => $found->qty ?? 0,
          "amount" => $found->total_amount ?? 0,
        ];
      }
      self::printBreakdownSection($print, "ORDER SOURCE SUMMARY", $orderSourceRows, "Total Order Source", $charPerLine);
    }

    if ($printReportSetting->endday_item_category_summary) {
      $itemCategoryRows = [];
      foreach ($datareport['sales_by_category'] as $item) {
        $itemCategoryRows[] = ["label" => $item->category_name, "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printBreakdownSection($print, "CATEGORY SUMMARY", $itemCategoryRows, "Total Category", $charPerLine);
    }

    // ITEM BY CATEGORY SUMMARY (2026-11-23, BARU) -- breakdown NESTED kategori->item, BEDA dari
    // CATEGORY SUMMARY di atas (itu FLAT per kategori doang).
    if ($printReportSetting->endday_item_by_category_summary) {
      $categoryItemRows = [];
      foreach ($datareport['sales_by_category_item'] as $item) {
        $categoryItemRows[] = ["category_name" => $item->category_name, "menu_name" => $item->menu_name, "is_body" => (int) ($item->is_body ?? 0), "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printCategoryItemBreakdownSection($print, $categoryItemRows, $charPerLine);
    }

    if ($printReportSetting->endday_staff_sales_summary) {
      $staffRows = [];
      foreach ($datareport['sales_by_staff'] as $item) {
        $staffRows[] = ["label" => $item->staff_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "STAFF SALES SUMMARY", $staffRows, "Total Staff Sales", $charPerLine);
    }

    if ($printReportSetting->endday_payment_method_summary) {
      $paymentRows = [];
      foreach ($datareport['payment_recapitulation'] as $item) {
        $paymentRows[] = ["label" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->payment_amount];
      }
      self::printBreakdownSection($print, "PAYMENT METHOD SUMMARY", $paymentRows, "Total Payment", $charPerLine);
    }

    if ($printReportSetting->endday_staff_payment_summary) {
      // STAFF PAYMENT SUMMARY -- dikelompokkan PER STAF, lihat printStaffPaymentSection() (2026-10-22).
      $staffPaymentRows = [];
      foreach ($datareport['sales_by_staff_payment'] as $item) {
        $staffPaymentRows[] = ["staff_name" => $item->staff_name, "payment_method_name" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->amount];
      }
      self::printStaffPaymentSection($print, $staffPaymentRows, $charPerLine);
    }

    if ($printReportSetting->endday_cash_flow_summary) {
      // CASH FLOW SUMMARY -- SAMA PERSIS pola PrintEndDay(), lihat komentar di sana.
      $startingCash = (float) ($datareport['dayshift']->dayin_total ?? 0);
      $cashIn = (float) ($datareport['cash_in_total'] ?? 0);
      $cashOut = 0;
      $expectedCash = $startingCash + $cashIn; // 2026-11-24 (owner): expected = cash in + starting cash
      $actualCash = (float) ($datareport['dayshift']->dayout_total ?? 0);
      $variance = $actualCash - $expectedCash;
      $closingNote = $datareport['dayshift']->dayout_notes ?? '';

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis(true);
      $print->feed(1);
      $print->text("CASH FLOW SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $print->text(self::kirikakan("Starting Cash     :", number_format($startingCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash In           :", number_format($cashIn, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash Out          :", number_format($cashOut, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Expected Cash     :", number_format($expectedCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Actual Cash       :", number_format($actualCash, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Variance (Diff)   :", number_format($variance, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
      $print->text("Closing Note      :\n");
      if ($closingNote !== '') {
        $print->text($closingNote . "\n");
      }
      $print->text(self::separator("-", $charPerLine));
    }

    $print->feed(1);
    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis();

    $print->feed(2);
    $print->cut();
    $print->close();
  }

  // $stationIdOverride/$userFullnameOverride (2026-11-23, BARU) -- dipakai
  // PrintJobController::currentShift() (endpoint internal, dispatchPrintJob(), gak punya
  // $request HTTP user asli), sama pola override di PrintEndDay().
  static function PrintCurrentShift($dayshift_ulid, $request = null, ?int $stationIdOverride = null, ?string $userFullnameOverride = null)
  {
    $datareport = null;
    try {
      $datareport = DayShiftServices::GetReportCurrentShift($dayshift_ulid);
    } catch (\Throwable $e) {
      throw $e;
    }

    // Log::info($datareport["sales_recapitulation"]);
    // return;


    $branch = BranchModel::first();
    $station_id = $stationIdOverride ?? self::RetrieveReceiptStationIdFromSession($request);
    $data_station = StationModel::where('id', $station_id)->first();
    if (!$data_station) {
      return;
    }
    $printReportSetting = self::resolvePrintReportSetting();
    // Log::info($datareport);

    $konektor = self::resolvePrintConnector($data_station);
    $print = new Printer($konektor);
    $charPerLine = $data_station->line_character;

    $print->setJustification(Printer::JUSTIFY_CENTER);
    // $print->setEmphasis();
    // $print->text("START\n");
    // $print->setEmphasis(false);
    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis();
    $print->text("SHIFT REPORT\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    // $print->text(self::separator("=", $charPerLine));

    // Cashier di struk shift report ini seharusnya yang lagi login/nge-print sekarang,
    // bukan histori ganti shift terakhir (yang bisa kosong kalau belum ada baris
    // tr_dayshift_detail, atau nunjuk ke orang lain dari yang minta cetak).
    $user_fullname = $userFullnameOverride ?? self::getLoggedInUserFullname($request);
    if (!$user_fullname) {
      // fallback ke user shift terakhir kalau token gak ada/invalid, biar tetap ada isinya
      try {
        $dayshift = DB::table('tr_dayshift_detail')
          ->join('mr_user', 'tr_dayshift_detail.shift_user_id', '=', 'mr_user.id')
          ->select('mr_user.fullname')->where('tr_dayshift_detail.dayshift_ulid', $dayshift_ulid)->latest('tr_dayshift_detail.shift_time')->first();

        $user_fullname = $dayshift->fullname ?? '';
      } catch (\Throwable $e) {
        $user_fullname = '';
      }
    }

    $print->feed(1);
    $print->text("Branch Name      : " . $branch->branch_name . "\n");
    $print->text("Cashier          : " . $user_fullname . "\n");
    $print->text("Print Time       : " . now() . "\n");

    $jumlahsparate = count($datareport['dayshift_detail']);
    if ($jumlahsparate == 0) {
      $print->text("\nShift Number     : " .  1 . "\n");
    } else {
      $print->text("\nShift Number     : " .  $jumlahsparate + 1 . "\n");
    }
    if ($jumlahsparate >= 1) {
      Log::info($datareport['dayshift_detail']);
      $print->text("Shift Start      : " . $datareport['dayshift_detail']->last()->shift_time . "\n");
    } else {
      $print->text("Shift Start      : " . $datareport['dayshift']->dayin_time . "\n");
    }
    // return;
    // if($datareport['dayshift']->dayout_time)
    $print->text("Shift End        : "  . "\n");
    // } else {
    //   $print->text("\nShift Number     : END DAY\n");
    //   $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
    //   $print->text("Day End          : " . (($datareport['dayshift']->dayout_time != null) ? $datareport['dayshift']->dayout_time : 'RUNNING') . "\n");
    // }


    $print->text(self::separator("-", $charPerLine));

    // print_report_setting (2026-11-04): prefix "shift_" -- fungsi ini struk Shift Report
    // (shift MASIH BERJALAN). Lihat komentar lengkap di PrintEndDay().
    if ($printReportSetting->shift_sales_summary) {
      $print->feed(1);
      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis();
      $print->text("SALES SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $sales_recap = $datareport['sales_recapitulation'];

      // 2026-11-24: semua nilai dibaca BY KEY lewat DayShiftServices::recapAmount(), BUKAN index
      // posisi ($sales_recap[13] dst) -- index lama bergeser 1 dari urutan array sebenarnya (PB1
      // kebaca VAT, VAT kebaca Gross Sales, Gross Sales kebaca Pax Total, Total Bills kebaca Avg
      // Netsales Per Bill). Total Bills = SUM(total_billing) order paid (AMOUNT); jumlah order paid
      // dicetak di baris "Bill Count"; Average / Bill = Total Bills / Bill Count.
      $recapAmt = fn(string $key) => DayShiftServices::recapAmount($sales_recap, $key);
      $print->text(self::kirikakan("Total Bills       :", number_format($recapAmt("Total Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Bill Count        :", number_format($recapAmt("Number Of Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Average / Bill    :", number_format($recapAmt("Avg Gross Sales Per Bill"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("On Hold           :", number_format($recapAmt("Hold Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Pending           :", number_format($recapAmt("Pending Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Other Cost        :", number_format($recapAmt("Other Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Sales (Subtotal)  :", number_format($recapAmt("Sales Subtotal"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Discount          :", number_format($recapAmt("Discount Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("DPP               :", number_format($datareport['dpp_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Service Charge    :", number_format($recapAmt("Netsales Service Charge"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Order Fee         :", number_format($recapAmt("Netsales Order Fee"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Delivery Cost     :", number_format($recapAmt("Netsales Delivery Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Rounding          :", number_format($recapAmt("Rounding"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("PB1               :", number_format($recapAmt("Netsales PB1 Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("VAT               :", number_format($recapAmt("Netsales VAT Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Total Tax         :", number_format($datareport['total_tax_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Net Sales         :", number_format($recapAmt("Net Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Gross Sales       :", number_format($recapAmt("Gross Sales"), 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
    }

    if ($printReportSetting->shift_sales_type_summary) {
      $salesTypeRows = [];
      foreach ($datareport['sales_by_visit_purpose'] as $item) {
        $salesTypeRows[] = ["label" => $item->visit_purpose_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "SALES TYPE SUMMARY", $salesTypeRows, "Total Sales Type", $charPerLine);
    }

    if ($printReportSetting->shift_order_source_summary) {
      $orderSourceLabels = ["pos" => "POS", "qr" => "QR Order", "mobile" => "Mobile App", "kiosk" => "Kiosk"];
      $orderSourceByKey = [];
      foreach ($datareport['sales_by_order_source'] as $item) {
        $orderSourceByKey[$item->order_source] = $item;
      }
      $orderSourceRows = [];
      foreach ($orderSourceLabels as $key => $label) {
        $found = $orderSourceByKey[$key] ?? null;
        $orderSourceRows[] = [
          "label" => $label,
          "qty" => $found->qty ?? 0,
          "amount" => $found->total_amount ?? 0,
        ];
      }
      self::printBreakdownSection($print, "ORDER SOURCE SUMMARY", $orderSourceRows, "Total Order Source", $charPerLine);
    }

    if ($printReportSetting->shift_item_category_summary) {
      $itemCategoryRows = [];
      foreach ($datareport['sales_by_category'] as $item) {
        $itemCategoryRows[] = ["label" => $item->category_name, "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printBreakdownSection($print, "CATEGORY SUMMARY", $itemCategoryRows, "Total Category", $charPerLine);
    }

    // ITEM BY CATEGORY SUMMARY (2026-11-23, BARU) -- breakdown NESTED kategori->item, BEDA dari
    // CATEGORY SUMMARY di atas (itu FLAT per kategori doang).
    if ($printReportSetting->shift_item_by_category_summary) {
      $categoryItemRows = [];
      foreach ($datareport['sales_by_category_item'] as $item) {
        $categoryItemRows[] = ["category_name" => $item->category_name, "menu_name" => $item->menu_name, "is_body" => (int) ($item->is_body ?? 0), "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printCategoryItemBreakdownSection($print, $categoryItemRows, $charPerLine);
    }

    if ($printReportSetting->shift_staff_sales_summary) {
      $staffRows = [];
      foreach ($datareport['sales_by_staff'] as $item) {
        $staffRows[] = ["label" => $item->staff_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "STAFF SALES SUMMARY", $staffRows, "Total Staff Sales", $charPerLine);
    }

    if ($printReportSetting->shift_payment_method_summary) {
      $paymentRows = [];
      foreach ($datareport['payment_recapitulation'] as $item) {
        $paymentRows[] = ["label" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->payment_amount];
      }
      self::printBreakdownSection($print, "PAYMENT METHOD SUMMARY", $paymentRows, "Total Payment", $charPerLine);
    }

    if ($printReportSetting->shift_staff_payment_summary) {
      // STAFF PAYMENT SUMMARY -- dikelompokkan PER STAF, lihat printStaffPaymentSection() (2026-10-22).
      $staffPaymentRows = [];
      foreach ($datareport['sales_by_staff_payment'] as $item) {
        $staffPaymentRows[] = ["staff_name" => $item->staff_name, "payment_method_name" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->amount];
      }
      self::printStaffPaymentSection($print, $staffPaymentRows, $charPerLine);
    }

    if ($printReportSetting->shift_cash_flow_summary) {
      // CASH FLOW SUMMARY -- SAMA POLA PrintEndDay()/PrintReportDaysift(), TAPI starting_cash/
      // actual_cash di sini SUMBERNYA TETAP LEVEL DAYSHIFT (tr_dayshift.dayin_total/dayout_total,
      // BUKAN per-shift -- gak ada kolom "kas awal per shift" di skema, cuma "kas awal per hari").
      // Konsekuensinya: kalau 1 hari ada beberapa shift, Starting Cash bakal SAMA di laporan tiap
      // shift-nya. Actual Cash cuma keisi kalau harinya UDAH di-EndDay (dayout_total baru diisi
      // pas EndDay) -- PrintCurrentShift() (shift MASIH BERJALAN) otomatis selalu dapet 0 di sini,
      // itu bukan bug, memang belum ada nilai buat "kas akhir" selama hari belum ditutup.
      $startingCash = (float) ($datareport['dayshift']->dayin_total ?? 0);
      $cashIn = (float) ($datareport['cash_in_total'] ?? 0);
      $cashOut = 0;
      $expectedCash = $startingCash + $cashIn; // 2026-11-24 (owner): expected = cash in + starting cash
      $actualCash = (float) ($datareport['dayshift']->dayout_total ?? 0);
      $variance = $actualCash - $expectedCash;
      $closingNote = $datareport['dayshift']->dayout_notes ?? '';

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis(true);
      $print->feed(1);
      $print->text("CASH FLOW SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $print->text(self::kirikakan("Starting Cash     :", number_format($startingCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash In           :", number_format($cashIn, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash Out          :", number_format($cashOut, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Expected Cash     :", number_format($expectedCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Actual Cash       :", number_format($actualCash, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Variance (Diff)   :", number_format($variance, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
      $print->text("Closing Note      :\n");
      if ($closingNote !== '') {
        $print->text($closingNote . "\n");
      }
      $print->text(self::separator("-", $charPerLine));
    }

    $print->feed(1);
    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis();

    $print->feed(2);
    $print->cut();
    $print->close();
  }

  // $stationIdOverride (2026-11-23, BARU) -- dipakai PrintJobController::perShiftV2() (endpoint
  // internal, dispatchPrintJob(), gak punya $request HTTP user asli), sama pola override di
  // PrintEndDay().
  static function PrintPerShiftv2($dayshift_detail_ulid, $request = null, ?int $stationIdOverride = null)
  {
    $datareport = null;
    $shiftcurent = DayShiftDetailModel::where("ulid", $dayshift_detail_ulid)->first();

    try {
      $datareport = DayShiftServices::GetReportPerShift($dayshift_detail_ulid);
    } catch (\Throwable $e) {
      throw $e;
    }

    // Log::info($datareport["sales_recapitulation"]);
    // return;


    $branch = BranchModel::first();
    $station_id = $stationIdOverride ?? self::RetrieveReceiptStationIdFromSession($request);
    $data_station = StationModel::where('id', $station_id)->first();
    if (!$data_station) {
      return;
    }
    $printReportSetting = self::resolvePrintReportSetting();
    // Log::info($datareport);

    $konektor = self::resolvePrintConnector($data_station);
    $print = new Printer($konektor);
    $charPerLine = $data_station->line_character;

    $print->setJustification(Printer::JUSTIFY_CENTER);
    // $print->setEmphasis();
    // $print->text("START\n");
    // $print->setEmphasis(false);
    $print->text(self::separator("-", $charPerLine));
    $print->setEmphasis();
    $print->text("SHIFT REPORT\n");
    $print->setEmphasis(false);
    $print->setJustification(Printer::JUSTIFY_LEFT);
    // $print->text(self::separator("=", $charPerLine));

    $user_fullname = '';
    try {
      $dayshift = DB::table('tr_dayshift_detail')
        ->join('mr_user', 'tr_dayshift_detail.shift_user_id', '=', 'mr_user.id')
        ->select('mr_user.fullname')->where('tr_dayshift_detail.ulid', $dayshift_detail_ulid)->first();

      $user_fullname = $dayshift->fullname ?? '';
    } catch (\Throwable $e) {
      throw $e;
    }

    $print->feed(1);
    $print->text("Branch Name      : " . $branch->branch_name . "\n");
    $print->text("Cashier          : " . $user_fullname . "\n");
    $print->text("Print Time       : " . now() . "\n");

    // $jumlahsparate = count($datareport['dayshift_detail']);
    $nomer = 1;
    if ($shiftcurent) {
      foreach ($datareport['dayshift_detail'] as $kecilkecil) {
        if ($kecilkecil->ulid == $shiftcurent->ulid) {
          break;
        }
        $nomer = $nomer + 1;
      }
    }

    // if ($jumlahsparate == 0) {
    //   $print->text("\nShift Number     : " .   . "\n");
    // } else {
    $print->text("\nShift Number     : " .  $nomer . "\n");
    // }
    // if ($shiftcurent) {
    //   if(count( $datareport['dayshift_detail']))
    //   Log::info($datareport['dayshift_detail']);
    //   $print->text("Shift Start      : " . $datareport['dayshift_detail']->last()->shift_time . "\n");
    // } else {
    //   $print->text("Shift Start      : " . $datareport['dayshift']->dayin_time . "\n");
    // }
    $jumlahsparate = count($datareport['dayshift_detail']);

    if ($nomer == 1) {
      // Log::info($datareport['dayshift_detail']);
      $print->text("Shift Start      : " . $datareport['dayshift']->dayin_time . "\n");
    } else {
      $print->text("Shift Start      : " . $datareport['dayshift_detail'][$nomer - 2]->shift_time . "\n");
    }

    // return;
    // if($datareport['dayshift']->dayout_time)
    $print->text("Shift End        : " . $shiftcurent->shift_time . "\n");
    // } else {
    //   $print->text("\nShift Number     : END DAY\n");
    //   $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
    //   $print->text("Day End          : " . (($datareport['dayshift']->dayout_time != null) ? $datareport['dayshift']->dayout_time : 'RUNNING') . "\n");
    // }


    $print->text(self::separator("-", $charPerLine));

    // print_report_setting (2026-11-04): prefix "shift_" -- SAMA PERSIS pola
    // PrintCurrentShift(), lihat komentar lengkap di PrintEndDay().
    if ($printReportSetting->shift_sales_summary) {
      $print->feed(1);
      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis();
      $print->text("SALES SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $sales_recap = $datareport['sales_recapitulation'];

      // 2026-11-24: semua nilai dibaca BY KEY lewat DayShiftServices::recapAmount(), BUKAN index
      // posisi ($sales_recap[13] dst) -- index lama bergeser 1 dari urutan array sebenarnya (PB1
      // kebaca VAT, VAT kebaca Gross Sales, Gross Sales kebaca Pax Total, Total Bills kebaca Avg
      // Netsales Per Bill). Total Bills = SUM(total_billing) order paid (AMOUNT); jumlah order paid
      // dicetak di baris "Bill Count"; Average / Bill = Total Bills / Bill Count.
      $recapAmt = fn(string $key) => DayShiftServices::recapAmount($sales_recap, $key);
      $print->text(self::kirikakan("Total Bills       :", number_format($recapAmt("Total Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Bill Count        :", number_format($recapAmt("Number Of Bills"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Average / Bill    :", number_format($recapAmt("Avg Gross Sales Per Bill"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("On Hold           :", number_format($recapAmt("Hold Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Pending           :", number_format($recapAmt("Pending Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Other Cost        :", number_format($recapAmt("Other Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Sales (Subtotal)  :", number_format($recapAmt("Sales Subtotal"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Discount          :", number_format($recapAmt("Discount Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("DPP               :", number_format($datareport['dpp_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Service Charge    :", number_format($recapAmt("Netsales Service Charge"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Order Fee         :", number_format($recapAmt("Netsales Order Fee"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Delivery Cost     :", number_format($recapAmt("Netsales Delivery Cost"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Rounding          :", number_format($recapAmt("Rounding"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("PB1               :", number_format($recapAmt("Netsales PB1 Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("VAT               :", number_format($recapAmt("Netsales VAT Total"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Total Tax         :", number_format($datareport['total_tax_total'] ?? 0, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Net Sales         :", number_format($recapAmt("Net Sales"), 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Gross Sales       :", number_format($recapAmt("Gross Sales"), 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
    }

    if ($printReportSetting->shift_sales_type_summary) {
      $salesTypeRows = [];
      foreach ($datareport['sales_by_visit_purpose'] as $item) {
        $salesTypeRows[] = ["label" => $item->visit_purpose_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "SALES TYPE SUMMARY", $salesTypeRows, "Total Sales Type", $charPerLine);
    }

    if ($printReportSetting->shift_order_source_summary) {
      $orderSourceLabels = ["pos" => "POS", "qr" => "QR Order", "mobile" => "Mobile App", "kiosk" => "Kiosk"];
      $orderSourceByKey = [];
      foreach ($datareport['sales_by_order_source'] as $item) {
        $orderSourceByKey[$item->order_source] = $item;
      }
      $orderSourceRows = [];
      foreach ($orderSourceLabels as $key => $label) {
        $found = $orderSourceByKey[$key] ?? null;
        $orderSourceRows[] = [
          "label" => $label,
          "qty" => $found->qty ?? 0,
          "amount" => $found->total_amount ?? 0,
        ];
      }
      self::printBreakdownSection($print, "ORDER SOURCE SUMMARY", $orderSourceRows, "Total Order Source", $charPerLine);
    }

    if ($printReportSetting->shift_item_category_summary) {
      $itemCategoryRows = [];
      foreach ($datareport['sales_by_category'] as $item) {
        $itemCategoryRows[] = ["label" => $item->category_name, "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printBreakdownSection($print, "CATEGORY SUMMARY", $itemCategoryRows, "Total Category", $charPerLine);
    }

    // ITEM BY CATEGORY SUMMARY (2026-11-23, BARU) -- breakdown NESTED kategori->item, BEDA dari
    // CATEGORY SUMMARY di atas (itu FLAT per kategori doang).
    if ($printReportSetting->shift_item_by_category_summary) {
      $categoryItemRows = [];
      foreach ($datareport['sales_by_category_item'] as $item) {
        $categoryItemRows[] = ["category_name" => $item->category_name, "menu_name" => $item->menu_name, "is_body" => (int) ($item->is_body ?? 0), "qty" => $item->qty, "amount" => $item->grand_total];
      }
      self::printCategoryItemBreakdownSection($print, $categoryItemRows, $charPerLine);
    }

    if ($printReportSetting->shift_staff_sales_summary) {
      $staffRows = [];
      foreach ($datareport['sales_by_staff'] as $item) {
        $staffRows[] = ["label" => $item->staff_name, "qty" => $item->qty, "amount" => $item->total_amount];
      }
      self::printBreakdownSection($print, "STAFF SALES SUMMARY", $staffRows, "Total Staff Sales", $charPerLine);
    }

    if ($printReportSetting->shift_payment_method_summary) {
      $paymentRows = [];
      foreach ($datareport['payment_recapitulation'] as $item) {
        $paymentRows[] = ["label" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->payment_amount];
      }
      self::printBreakdownSection($print, "PAYMENT METHOD SUMMARY", $paymentRows, "Total Payment", $charPerLine);
    }

    if ($printReportSetting->shift_staff_payment_summary) {
      // STAFF PAYMENT SUMMARY -- dikelompokkan PER STAF, lihat printStaffPaymentSection() (2026-10-22).
      $staffPaymentRows = [];
      foreach ($datareport['sales_by_staff_payment'] as $item) {
        $staffPaymentRows[] = ["staff_name" => $item->staff_name, "payment_method_name" => $item->payment_method_name, "qty" => $item->qty, "amount" => $item->amount];
      }
      self::printStaffPaymentSection($print, $staffPaymentRows, $charPerLine);
    }

    if ($printReportSetting->shift_cash_flow_summary) {
      // CASH FLOW SUMMARY -- SAMA PERSIS pola PrintCurrentShift(), lihat komentar di sana.
      // Starting/Actual Cash level dayshift (bukan per-shift), Actual Cash bisa 0 kalau harinya
      // belum di-EndDay pas shift ini dicetak.
      $startingCash = (float) ($datareport['dayshift']->dayin_total ?? 0);
      $cashIn = (float) ($datareport['cash_in_total'] ?? 0);
      $cashOut = 0;
      $expectedCash = $startingCash + $cashIn; // 2026-11-24 (owner): expected = cash in + starting cash
      $actualCash = (float) ($datareport['dayshift']->dayout_total ?? 0);
      $variance = $actualCash - $expectedCash;
      $closingNote = $datareport['dayshift']->dayout_notes ?? '';

      $print->setJustification(Printer::JUSTIFY_CENTER);
      $print->setEmphasis(true);
      $print->feed(1);
      $print->text("CASH FLOW SUMMARY\n");
      $print->setEmphasis(false);
      $print->setJustification(Printer::JUSTIFY_LEFT);
      $print->text("\n");
      $print->text(self::kirikakan("Starting Cash     :", number_format($startingCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash In           :", number_format($cashIn, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Cash Out          :", number_format($cashOut, 0, ',', '.'), $charPerLine));
      $print->text(self::separator("-", $charPerLine));
      $print->text(self::kirikakan("Expected Cash     :", number_format($expectedCash, 0, ',', '.'), $charPerLine));
      $print->text(self::kirikakan("Actual Cash       :", number_format($actualCash, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(true);
      $print->text(self::kirikakan("Variance (Diff)   :", number_format($variance, 0, ',', '.'), $charPerLine));
      $print->setEmphasis(false);
      $print->text(self::separator("-", $charPerLine));
      $print->text("Closing Note      :\n");
      if ($closingNote !== '') {
        $print->text($closingNote . "\n");
      }
      $print->text(self::separator("-", $charPerLine));
    }

    $print->feed(1);
    $print->setJustification(Printer::JUSTIFY_CENTER);
    $print->setEmphasis();

    $print->feed(2);
    $print->cut();
    $print->close();
  }

  // static function PrintPerShiftv2ase($dayshift_detail_ulid)
  // {
  //   $datareport = null;

  //   try {
  //     $datareport = DayShiftServices::GetReportPerShift($dayshift_detail_ulid);
  //   } catch (\Throwable $e) {
  //     throw $e;
  //   }

  //   // Log::info($datareport["sales_recapitulation"][2]);
  //   // return;


  //   $branch = BranchModel::first();
  //   $setting = SettingModel::first();
  //   $data_station = StationModel::where('id', $setting->default_station)->first();
  //   if (!$data_station) {
  //     return;
  //   }
  //   // Log::info($datareport);

  //   $konektor = new WindowsPrintConnector($data_station->printer_name);
  //   $print = new Printer($konektor);
  //   $charPerLine = $data_station->line_character;

  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   $print->setEmphasis();
  //   $print->text("START\n");
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("*", $charPerLine));
  //   $print->setEmphasis();
  //   $print->text("DAYSHIFT REPORT\n");
  //   $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $print->text(self::separator("=", $charPerLine));


  //   $print->feed(1);
  //   $print->text("Branch Name      : " . $branch->branch_name . "\n");
  //   $print->text("Cashier          : " . "JUSE" . "\n");
  //   $print->text("Print Time       : " . now() . "\n");

  //   if ($datareport['dayshift']->start_time && $datareport['dayshift']->end_time) {
  //     $print->text("\nShift Number     : " .  $datareport['dayshift']->shift_queue . "\n");
  //     $print->text("Shift Start      : " . $datareport['dayshift']->start_time . "\n");
  //     $print->text("Shift End        : " . $datareport['dayshift']->end_time . "\n");
  //   } else {
  //     $print->text("\nShift Number     : END DAY\n");
  //     $print->text("Day Start        : " . $datareport['dayshift']->dayin_time . "\n");
  //     $print->text("Day End          : " . (($datareport['dayshift']->dayout_time != null) ? $datareport['dayshift']->dayout_time : 'RUNNING') . "\n");
  //   }


  //   $print->text(self::separator("-", $charPerLine));
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("SUMMARY REPORT\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $sales_recap = $datareport['sales_recapitulation'];

  //   $print->text(self::kirikakan("Pending             :", number_format($sales_recap[1]["amount"], 0, ',', '.'), $charPerLine));
  //   // $print->text(self::kirikakan("Sales               :", number_format($sales_total, 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Discount            :", 0, $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Net Sales           :", number_format($sales_recap[2]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->text(self::kirikakan("Delivery Cost Total :", number_format($sales_recap[3]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("OrderFee Total      :", number_format($sales_recap[4]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("SC                  :", number_format($sales_recap[5]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("PB1                 :", number_format($sales_recap[6]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("VAT                 :", number_format($sales_recap[7]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Platform Fee        :", number_format($sales_recap[8]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Voucher Sales       :", 0, $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Gross Sales         :", number_format($sales_recap[9]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->text(self::kirikakan("Number Of Pax       :", $sales_recap[10]["amount"], $charPerLine));
  //   $print->text(self::kirikakan("Avg NetSales /Pax   :", number_format($sales_recap[11]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Avg GrossSales /Pax :", number_format($sales_recap[12]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Number Of Bills     :", $sales_recap[13]["amount"], $charPerLine));
  //   $print->text(self::kirikakan("Avg NetSales /Bill  :", number_format($sales_recap[14]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::kirikakan("Avg GrossSales /Bill:", number_format($sales_recap[15]["amount"], 0, ',', '.'), $charPerLine));
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("PAYMENT METHOD REPORT\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   $totalpayment = 0;
  //   foreach ($datareport['payment_recapitulation'] as $item) {
  //     $totalpayment += $item->payment_amount;
  //     $print->text(self::kirikakan($item->payment_method_name, number_format($item->payment_amount, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));
  //   $print->setEmphasis(true);
  //   $print->text(self::kirikakan("Total Payment", number_format($totalpayment, 0, ',', '.'), $charPerLine));
  //   $print->setEmphasis(false);
  //   $print->text(self::separator("-", $charPerLine));

  //   // ///////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY MENU\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_menu'] as $item) {
  //     $print->text(self::threeline($item->qty, $item->menu_name, number_format($item->sub_total, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));

  //   // ////////////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY CATEGORY\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_category'] as $item) {
  //     $print->text(self::threeline($item->qty, $item->category_name, number_format($item->sub_total, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));

  //   // ////////////////////////////////////////////////////
  //   $print->feed(1);
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   // $print->setEmphasis();
  //   $print->text("NET SALES BY TABLE\n");
  //   // $print->feed(1);
  //   // $print->setEmphasis(false);
  //   $print->setJustification(Printer::JUSTIFY_LEFT);
  //   foreach ($datareport['sales_by_table'] as $item) {
  //     $print->text(self::threeline($item->total_order, $item->table_name, number_format($item->total_amount, 0, ',', '.'), $charPerLine));
  //   }
  //   $print->text(self::separator("-", $charPerLine));


  //   $print->feed(1);
  //   $print->text(self::separator("*", $charPerLine));
  //   $print->setJustification(Printer::JUSTIFY_CENTER);
  //   $print->setEmphasis();
  //   $print->text("END\n");


  //   $print->feed(2);
  //   $print->cut();
  //   $print->close();
  // }

  // numberRuler: pola "1234567890" diulang lalu dipotong PAS sepanjang $length -- pattern test
  // print standar buat ngecek visual apa char/line yang keprint beneran cocok sama setting-nya
  // (garis angka yang ke-print penuh/kepotong lebih cepat/lambat dari yang diharapkan langsung
  // ketauan dari mata, gak perlu ngitung manual).
  private static function numberRuler(int $length): string
  {
    if ($length <= 0) {
      return '';
    }
    return substr(str_repeat('1234567890', (int) ceil($length / 10)), 0, $length);
  }

  // printBranchLogoForTest (2026-11-26) -- cetak logo header branch (mr_branch.logo_header_src)
  // untuk tes print thermal, dengan lebar self::LOGO_PRINT_WIDTH (sama dengan PrintPayment()).
  // Resize ke file SEMENTARA unik (bukan public/logo_resize.png yang dipakai bill), dihapus lagi
  // setelah dipakai -- tes tidak menimpa file bill dan tidak mungkin mencetak logo basi.
  // Return string keterangan yang dicetak di struk tes: "<lebar>px (asli <W>x<H>)" kalau logo
  // tercetak, atau alasan tidak tercetak (tidak ada logo / file tidak ada / format tidak didukung).
  private static function printBranchLogoForTest($print): string
  {
    $branch = BranchModel::first();
    if (!$branch || empty($branch->logo_header_src)) {
      return '(branch has no logo)';
    }

    $logoSrc = public_path(ltrim($branch->logo_header_src, '/'));
    if (!file_exists($logoSrc)) {
      return 'file not found: ' . $branch->logo_header_src;
    }

    $imageInfo = @getimagesize($logoSrc);
    $original = $imageInfo ? ($imageInfo[0] . 'x' . $imageInfo[1]) : '?';

    $tmpBase = tempnam(sys_get_temp_dir(), 'logo_test_');
    $tmpPng = $tmpBase . '.png';
    try {
      $result = self::resizeGambar($logoSrc, self::LOGO_PRINT_WIDTH, $tmpPng);
      if ($result !== true) {
        return (string) $result;
      }
      $print->bitImage(EscposImage::load($tmpPng, false));
      $print->text("\n");
      return self::LOGO_PRINT_WIDTH . 'px (asli ' . $original . ')';
    } finally {
      @unlink($tmpBase);
      @unlink($tmpPng);
    }
  }

  public static function PrintTest(int $station_id): string
  {
    $data_station = StationModel::where('id', $station_id)->first();
    if (!$data_station) {
      return 'Station tidak ditemukan';
    }

    try {

      if ($data_station->printer_type == 1) {
        $konektor = self::resolvePrintConnector($data_station);
        $print = new Printer($konektor);
        $charPerLine = $data_station->line_character ?: 40;

        $print->setJustification(Printer::JUSTIFY_CENTER);
        // Logo header branch (2026-11-26) -- dicetak PALING ATAS, lebar SAMA dengan print payment
        // (LOGO_PRINT_WIDTH), supaya tes ini menunjukkan ukuran logo sebenarnya di struk. Cuma
        // station thermal (printer_type == 1, dicek lewat id/kode tipe, bukan nama) yang masuk ke
        // blok ini; label (type 2) tidak. Hasilnya (ukuran/alasan tidak tercetak) dicetak di bawah.
        $logoInfo = self::printBranchLogoForTest($print);
        $print->setEmphasis(true);
        $print->setTextSize(1, 2);
        $print->text("TEST PRINT\n");
        $print->setTextSize(1, 1);
        $print->setEmphasis(false);
        $print->text(self::separator("=", $charPerLine));
        $print->setJustification(Printer::JUSTIFY_LEFT);
        $print->text("Station   : " . $data_station->name . "\n");
        $print->text("Printer   : " . $data_station->printer_name . "\n");
        $print->text("Char/Line : " . $charPerLine . "\n");
        $print->text("Logo      : " . $logoInfo . "\n");
        $print->text("Time      : " . now() . "\n");
        $print->text(self::numberRuler($charPerLine) . "\n");
        $print->text(self::separator("=", $charPerLine));
        $print->setJustification(Printer::JUSTIFY_CENTER);
        $print->text("Printer OK\n");
        $print->feed(2);
        $print->cut();
        $print->close();
      } else if ($data_station->printer_type == 2) {
        // SENGAJA cuma 2 baris (2026-09-18, disederhanain lagi atas permintaan) -- ruler angka
        // (line_character, sama pola kayak versi thermal di atas) + "Printer OK" doang, gak
        // ngikutin Station/Printer/Time-nya thermal. Label fisiknya kecil (lihat SIZE di
        // GeneralLabel::sikat()), lebih kepake buat ngecek visual char width-nya doang.
        $charPerLine = $data_station->line_character ?: 40;

        // Baris nama station (2026-11-24, permintaan owner) -- format sama dengan versi thermal
        // ("Station: <nama>"), ditaruh PALING ATAS. Dipotong sesuai line_character (label kecil), dan
        // tanda kutip ganda diganti kutip tunggal karena teks disisipkan mentah ke perintah label
        // TEXT x,y,"font",0,1,1,"<teks>" (kutip ganda di nama station akan merusak perintahnya).
        $stationLine = "Station: " . str_replace('"', "'", (string) $data_station->name);
        if (mb_strlen($stationLine) > $charPerLine) {
          $stationLine = $charPerLine > 2
            ? mb_substr($stationLine, 0, $charPerLine - 2) . '..'
            : mb_substr($stationLine, 0, $charPerLine);
        }

        $ngeprintasek = new GeneralLabel;
        $ngeprintasek->setMargin(0, 2);
        $ngeprintasek->setNamePrinter($data_station);
        $ngeprintasek->setText($stationLine);
        $ngeprintasek->setText(self::numberRuler($charPerLine));
        $ngeprintasek->setText("Printer OK");
        $ngeprintasek->sikat();
      } else {
        return 'ERR';
      }
      return 'OK';
    } catch (\Throwable $e) {
      Log::warning('PrintTest error: ' . $e->getMessage());
      return $e->getMessage();
    }
  }
}
