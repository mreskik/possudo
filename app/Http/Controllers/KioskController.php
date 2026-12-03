<?php

namespace App\Http\Controllers;

use App\Models\MasterUserModel;
use App\Services\DayShiftServices;
use App\Services\MemberBalanceServices;
use App\Services\MemberServices;
use App\Services\MenuServices;
use App\Services\OrderServices;
use App\Services\PaymentGatewayServices;
use App\Services\PrintServices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class KioskController extends Controller
{
    // GetDayStatus: cek toko lagi buka apa engga -- gabungan jam operasional branch
    // (mr_branch_ops_setting, per hari) dan status dayshift (dayin_time keisi, dayout_time
    // masih null). Kiosk pakai ini sebelum ngizinin self-order. Lihat
    // DayShiftServices::GetKioskDayStatus() buat urutan cek lengkapnya.
    public function GetDayStatus(Request $request)
    {
        try {
            $data = DayShiftServices::GetKioskDayStatus();

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetBranchVisitPurposeList: baris mr_branch_visit_purpose yang dibolehin muncul di kanal
    // Kiosk (flag_kiosk = 1). Minimal (id/visit_purpose_id/name doang) -- detail lengkap
    // (service_charge/vat/pb1/order_fee/pricelist_id + pohon menu) ada di
    // GET /api/kiosk/visit-purpose/{id}.
    // `id` = id baris mr_branch_visit_purpose sendiri, `visit_purpose_id` = FK ke
    // mr_visit_purpose (ini yang dipakai buat manggil endpoint detail itu).
    public function GetBranchVisitPurposeList(Request $request)
    {
        try {
            $data = DB::select("SELECT
                    bvp.id,
                    bvp.visit_purpose_id,
                    mvp.name as visit_purpose_name
                    FROM mr_branch_visit_purpose bvp
                    JOIN mr_visit_purpose mvp on mvp.id = bvp.visit_purpose_id
                    WHERE bvp.flag_kiosk = 1");

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetBannerImageKiosk: daftar gambar banner/slideshow buat layar Kiosk -- baca langsung
    // mr_image_kiosk (2026-08-24, ganti dari mr_image_list+apply_for -- channel-nya sekarang
    // implisit dari tabel ini sendiri, gak perlu filter apply_for lagi), urut sequence.
    // banner_src udah path lokal POS (didownload pas pull, lihat
    // SetupServices::getMasterImageKiosk()).
    //
    // TANPA JOIN ke mr_image (2026-09-04, dicabut) -- filter is_active/flag_all_branches udah
    // dilakuin di ERP (sudobridge MasterService::GetMasterImageKiosk()) SEBELUM data dikirim ke
    // POS, jadi apapun yang ada di mr_image_kiosk lokal udah pasti campaign yang aktif+berlaku
    // buat branch ini -- gak perlu re-filter lokal. JOIN ke mr_image sebelumnya malah BUG: gak
    // ada satupun sync function yang ngisi tabel mr_image lokal, jadi campaign baru/valid bisa
    // "ilang" dari respons ini kalau master_image_id-nya gak kebetulan match baris basi yang
    // nyangkut di mr_image. Sekarang mr_image_kiosk sendiri udah full-replace tiap sync (lihat
    // SetupServices::getMasterImageKiosk(), truncate+insert), jadi udah representasi paling
    // akurat tanpa perlu tabel header lokal sama sekali.
    public function GetBannerImageKiosk(Request $request)
    {
        try {
            $data = DB::select("SELECT
                    mik.name,
                    mik.banner_src,
                    mik.sequence
                    FROM mr_image_kiosk mik
                    ORDER BY mik.sequence ASC");

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // CheckMemberByPhone: cek nomor HP udah kedaftar member apa belum -- LIVE ke ERP (bukan
    // baca mr_member lokal), lihat MemberServices::CheckByPhone(). data null (bukan error)
    // kalau nomornya belum kedaftar -- Kiosk yang mutusin mau nawarin daftar member atau enggak.
    public function CheckMemberByPhone(Request $request, string $phone_number)
    {
        try {
            $data = (new MemberServices())->CheckByPhone($phone_number);

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // VerifySandi: cek sandi staff buat buka halaman Setting di Kiosk -- murni perbantuan
    // (sandi valid = boleh buka), BUKAN login (gak bikin session/token kayak
    // AuthController::login, cuma jawab valid/enggak). Compare langsung ke kolom mr_user.sandi
    // (plaintext, sama pola dengan AuthController::login -- bukan Hash::check).
    public function VerifySandi(Request $request)
    {
        try {
            $sandi = $request->input('sandi');
            $user = MasterUserModel::where('sandi', $sandi)->first();

            if (!$user) {
                return response()->json([
                    'code' => 100,
                    'message' => 'Incorrect password!',
                ]);
            }

            return response()->json([
                'code' => 0,
                'message' => 'Correct password!',
                'data' => [
                    'id' => $user->id,
                    'username' => $user->username,
                    'fullname' => $user->fullname,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetTerminalList: daftar terminal ber-type Kiosk (mr_pos_type.device_type = 'kiosk') --
    // dipakai buat halaman pilih terminal pas kiosk pertama kali setup (lihat TerminalPage.vue),
    // sebelum tau id-nya buat manggil GetTerminalDetail. Sengaja minimal (id/name/device_type
    // doang) -- field lengkap (branch/table_section/receipt_station/dst) baru diambil pas user
    // beneran milih 1 terminal spesifik lewat endpoint Detail.
    public function GetTerminalList(Request $request)
    {
        try {
            $data = DB::table('mr_terminal as t')
                ->leftJoin('mr_pos_type as pt', 'pt.id', '=', 't.pos_type_id')
                ->select(
                    't.id',
                    't.name',
                    'pt.device_type'
                )
                ->where('pt.device_type', 'kiosk')
                ->orderBy('t.name')
                ->get();

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetTerminalDetail: detail 1 terminal by id, ditambah join pos_type/branch/table_section
    // (nama) + nested receipt_station (detail mr_station-nya, sekalian nama printer_type/
    // printer_connection/printing_mode -- 3 tabel lookup kecil yang emang udah disiapin dari
    // awal, mr_printer_type/mr_printer_connection/mr_printing_mode, bukan enum tanpa makna).
    // Dipakai kiosk pas pertama kali device ini "kenal diri" abis pilih terminal (lihat
    // TerminalPage.vue). Boolean (is_active/is_used/flag_printer_frontend/auto_cut/cash_drawer)
    // di-cast eksplisit ke bool -- default-nya PDO balikin "0"/"1" (string), bukan true/false asli.
    public function GetTerminalDetail(Request $request, int $id)
    {
        try {
            // Select eksplisit (bukan t.* + tempel di belakang) -- biar tiap *_name nempel
            // persis abis *_id pasangannya di response JSON, enak dibaca urut.
            $data = DB::table('mr_terminal as t')
                ->leftJoin('mr_pos_type as pt', 'pt.id', '=', 't.pos_type_id')
                ->leftJoin('mr_branch as b', 'b.id', '=', 't.branch_id')
                ->leftJoin('mr_table_section as ts', 'ts.id', '=', 't.table_section_id')
                ->select(
                    't.id',
                    't.name',
                    't.branch_id',
                    'b.branch_name',
                    'b.address as branch_address',
                    't.device_id',
                    't.pos_type_id',
                    'pt.name as pos_type_name',
                    'pt.device_type as pos_type_device_type',
                    't.is_active',
                    't.is_used',
                    't.table_section_id',
                    'ts.name as table_section_name',
                    't.receipt_station_id',
                    't.flag_printer_frontend'
                )
                ->where('t.id', $id)
                ->first();

            if (!$data) {
                return response()->json([
                    'code' => 100,
                    'message' => 'terminal not found',
                ]);
            }

            $data->is_active = (bool) $data->is_active;
            $data->is_used = (bool) $data->is_used;
            $data->flag_printer_frontend = (bool) $data->flag_printer_frontend;

            $data->receipt_station = null;
            if ($data->receipt_station_id) {
                $station = DB::table('mr_station as s')
                    ->leftJoin('mr_printer_type as pty', 'pty.id', '=', 's.printer_type')
                    ->leftJoin('mr_printer_connection as pc', 'pc.id', '=', 's.printer_connection')
                    ->leftJoin('mr_printing_mode as pm', 'pm.id', '=', 's.printing_mode')
                    ->select(
                        's.*',
                        'pty.name as printer_type_name',
                        'pc.name as printer_connection_name',
                        'pm.name as printing_mode_name'
                    )
                    ->where('s.id', $data->receipt_station_id)
                    ->first();

                if ($station) {
                    $station->auto_cut = (bool) $station->auto_cut;
                    $station->cash_drawer = (bool) $station->cash_drawer;
                    // id/branch_id station dibuang -- udah kewakilan dari receipt_station_id
                    // (header) dan branch_id (header, sama-sama 1 branch), gak perlu dobel.
                    unset($station->id, $station->branch_id);
                }

                $data->receipt_station = $station;
            }

            // branch_operational_hours: murni jam operasional branch hari ini
            // (mr_branch_ops_setting), TANPA dayshift -- lihat
            // DayShiftServices::GetOperationalHoursToday(). Buat cek boleh/gak-nya self-order
            // (gabung dayshift) tetap lewat endpoint terpisah GET /api/kiosk/day-status.
            // null kalau ops setting hari ini belum di-setting.
            $data->branch_operational_hours = DayShiftServices::GetOperationalHoursToday();

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetOrderDetail: header order + list item (`items[]`) by order_number -- dipakai dobel:
    // preview abis save-order (sebelum bayar) dan detail pas order di-tap dari GetOrderHistory.
    // Header-nya SENGAJA disamain kolomnya sama GetOrderHistory (status/member_name/
    // payment_method_id/dkk, pola join yang sama persis -- payment_method_id dari attempt
    // TERAKHIR tr_kiosk_payment_request, bukan tr_order_payment, lihat catatan di
    // GetOrderHistory), plus tambahan sub_total/total_tax/total_discount yang emang cuma
    // relevan buat tampilan detail (bukan list). Join mr_item_conv -> mr_item persis pola
    // OrderServices::viewOrder() (sumber nama menu yang "real", trod.menu_id itu FK ke
    // mr_item_conv, bukan langsung ke mr_item). Item package (`tr_order_detail_package`)
    // di-nest ke `package[]` per item, query terpisah per-ulid sama kayak pola aslinya di
    // OrderServices -- jumlah item per order kecil, N+1 di sini gak masalah.
    public function GetOrderDetail(Request $request, string $order_number)
    {
        try {
            $order = DB::select("SELECT
                    o.order_number,
                    o.payment_number,
                    o.status,
                    o.order_in,
                    o.order_name,
                    o.sub_total,
                    o.total_tax,
                    o.total_discount,
                    o.total_service_charge,
                    o.order_fee,
                    o.delivery_cost,
                    o.total_billing,
                    o.total_item,
                    o.customer_phone_number,
                    m.name as member_name,
                    o.visit_purpose_id,
                    mvp.name as visit_purpose_name,
                    latest.payment_method_id,
                    latest.expired_at as payment_expired_at,
                    pm.name as payment_method
                    FROM tr_order o
                    LEFT JOIN mr_member m ON m.id = o.member_id
                    LEFT JOIN mr_visit_purpose mvp ON mvp.id = o.visit_purpose_id
                    LEFT JOIN (
                        SELECT kpr.order_number, kpr.payment_method_id, kpr.expired_at
                        FROM tr_kiosk_payment_request kpr
                        INNER JOIN (
                            SELECT order_number, MAX(created_at) as max_created_at
                            FROM tr_kiosk_payment_request
                            GROUP BY order_number
                        ) latest_kpr ON latest_kpr.order_number = kpr.order_number
                            AND latest_kpr.max_created_at = kpr.created_at
                    ) latest ON latest.order_number = o.order_number
                    LEFT JOIN mr_payment_method pm ON pm.id = latest.payment_method_id
                    WHERE o.order_number = ?", [$order_number]);
            $order = $order[0] ?? null;

            if (!$order) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order not found',
                ]);
            }

            $items = DB::select("SELECT
                    trod.ulid,
                    trod.menu_id,
                    mri.name as menu_name,
                    trod.qty,
                    trod.notes,
                    trod.price_pos as price,
                    trod.net_price,
                    trod.discount_amount,
                    trod.tax_id,
                    trod.tax_type,
                    trod.tax_rate,
                    trod.tax_amount,
                    trod.service_charge_id,
                    trod.service_charge_rate,
                    trod.service_charge_amount,
                    trod.promo_id,
                    trod.is_free_item_promo,
                    trod.total
                    FROM tr_order_detail trod
                    JOIN mr_item_conv mric ON mric.id = trod.menu_id
                    JOIN mr_item mri ON mri.id = mric.item_id
                    WHERE trod.order_number = ?", [$order_number]);

            foreach ($items as $item) {
                $item->package = DB::select("SELECT
                        trodp.menu_id,
                        mri.name as menu_name,
                        trodp.qty,
                        trodp.notes,
                        trodp.price_pos as price,
                        trodp.net_price,
                        trodp.discount_amount,
                        trodp.tax_id,
                        trodp.tax_type,
                        trodp.tax_rate,
                        trodp.tax_amount,
                        trodp.service_charge_id,
                        trodp.service_charge_rate,
                        trodp.service_charge_amount,
                        trodp.promo_id,
                        trodp.total
                        FROM tr_order_detail_package trodp
                        JOIN mr_item_conv mric ON mric.id = trodp.menu_id
                        JOIN mr_item mri ON mri.id = mric.item_id
                        WHERE trodp.tr_order_detail_ulid = ?", [$item->ulid]);
                unset($item->ulid);
            }

            $order->items = $items;

            return response()->json([
                'code' => 0,
                'data' => $order,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetPrintData: data struk terstruktur (JSON, bukan ESC/POS) buat kiosk yang terminal-nya
    // flag_printer_frontend=true (print lewat browser, PrintServices::PrintPayment() di-skip
    // server-side, lihat PaymentServices::SavePayment()). Kiosk manggil ini abis check-status
    // pertama kali balikin 'paid' -- momen itu udah jadi sinyal alami "sekarang saatnya print",
    // gak butuh sinyal tambahan dari backend.
    //
    // Reuse query yang SAMA persis dipakai PrintServices::PrintPayment() (termasuk
    // ResolveFlagInclusiveTax()/GetTaxBreakdownByType(), sekarang public static biar bisa
    // dipanggil dari sini) -- biar breakdown pajak/subtotal di struk browser konsisten sama
    // versi cetak server, bukan diitung ulang dengan logic terpisah yang bisa nyimpang.
    // SENGAJA gak include cashier/print_ke/logic "COPY n" -- itu konsep reprint fisik POS,
    // Kiosk gak pernah reprint struk yang sama.
    public function GetPrintData(Request $request, string $order_number)
    {
        try {
            $data_order = DB::table('tr_order as o')
                ->leftJoin('mr_member as m', 'o.member_id', '=', 'm.id')
                ->select('o.*', 'm.name as member_name')
                ->where('o.order_number', $order_number)
                ->first();

            if (!$data_order) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order not found',
                ]);
            }

            if ($data_order->status !== 'paid') {
                return response()->json([
                    'code' => 100,
                    'message' => 'order has not been paid, there is no receipt for this yet',
                ]);
            }

            $branch = DB::table('mr_branch')->first();

            // items -- SAMA POLA PrintServices::PrintPayment() (2026-11-19): tambah net_price/
            // tax_rate biar Kiosk bisa reconstruct displayItemPrice (harga SEBELUM diskon,
            // net-of-tax x (1+tax_rate/100)) dengan rumus yang SAMA, bukan baca ->total langsung
            // (yang sekarang net-of-discount, beda makna dari sebelum rename dpp/net_dpp).
            $items = DB::select("SELECT
                    trod.ulid,
                    trod.qty,
                    trod.net_price,
                    trod.tax_rate,
                    trod.total,
                    trod.discount_amount,
                    trod.notes,
                    mi.name as menu_name,
                    mp.name as promo_name
                    FROM tr_order_detail trod
                    JOIN mr_item_conv mic ON mic.id = trod.menu_id
                    JOIN mr_item mi ON mi.id = mic.item_id
                    LEFT JOIN mr_promo mp ON mp.id = trod.promo_id
                    WHERE trod.order_number = ?", [$order_number]);

            foreach ($items as $item) {
                $item->display_price = round($item->qty * $item->net_price * (1 + $item->tax_rate / 100), 2);

                $item->package = DB::select("SELECT
                        trodp.qty,
                        trodp.net_price,
                        trodp.tax_rate,
                        trodp.total,
                        trodp.notes,
                        mi.name as menu_name
                        FROM tr_order_detail_package trodp
                        JOIN mr_item_conv mic ON mic.id = trodp.menu_id
                        JOIN mr_item mi ON mi.id = mic.item_id
                        WHERE trodp.tr_order_detail_ulid = ?", [$item->ulid]);

                foreach ($item->package as $pkg) {
                    $pkg->display_price = round($item->qty * $pkg->qty * $pkg->net_price * (1 + $pkg->tax_rate / 100), 2);
                    unset($pkg->net_price, $pkg->tax_rate);
                }

                unset($item->ulid, $item->net_price, $item->tax_rate);
            }

            $paymentDetail = DB::select("SELECT
                    tpd.payment_amount,
                    mpm.name as payment_method_name
                    FROM tr_order_payment tpd
                    JOIN mr_payment_method mpm ON mpm.id = tpd.payment_method_id
                    WHERE tpd.payment_number = ?", [$data_order->payment_number]);

            $isInclusiveTax = PrintServices::ResolveFlagInclusiveTax($data_order);
            $taxBreakdown = PrintServices::GetTaxBreakdownByType($order_number);
            // serviceChargeBreakdown -- SAMA POLA taxBreakdown: cuma relevan dicetak kalau
            // exclusive (lihat PrintPayment() -- flag_inclusive_tax ngebungkus tax_rate+
            // service_charge_rate SEKALIGUS), tapi tetep dikirim APA ADANYA (gak dikosongin
            // manual di sini) -- biar Kiosk sendiri yang nentuin render-nya persis kayak
            // PrintPayment() nentuin posisi baris (exclusive: breakdown di atas Grand Total;
            // inclusive: masuk "Price Inclusive of ..."), bukan backend yang mutuskan duluan.
            $serviceChargeBreakdown = PrintServices::GetServiceChargeBreakdown($order_number);

            return response()->json([
                'code' => 0,
                'data' => [
                    'branch' => [
                        'logo_header_src' => $branch->logo_header_src ?? null,
                        'printing_header' => $branch->printing_header ?? null,
                        'printing_footer' => $branch->printing_footer ?? null,
                        'image_footer_src' => $branch->image_footer_src ?? null,
                    ],
                    'order_number' => $data_order->order_number,
                    'payment_number' => $data_order->payment_number,
                    'order_in' => $data_order->order_in,
                    'order_name' => $data_order->order_name,
                    'member_name' => $data_order->member_name,
                    'pax' => $data_order->pax,
                    'status' => $data_order->status,
                    'total_item' => $data_order->total_item,
                    'sub_total' => $data_order->sub_total,
                    'total_discount' => $data_order->total_discount,
                    'total_tax' => $data_order->total_tax,
                    'total_billing' => $data_order->total_billing,
                    'delivery_cost' => $data_order->delivery_cost,
                    'order_fee' => $data_order->order_fee,
                    'is_inclusive_tax' => $isInclusiveTax,
                    'tax_breakdown' => $taxBreakdown,
                    'service_charge_breakdown' => $serviceChargeBreakdown,
                    'items' => $items,
                    'payment_detail' => $paymentDetail,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetPaymentMethodList: payment method yang bisa dipakai di Kiosk -- sementara filter-nya
    // cuma payment_gateway_code keisi (bukan null/kosong), karena Kiosk (self-service, gak ada
    // kasir) cuma boleh nawarin metode yang integrasi otomatis (gateway), bukan manual kayak
    // cash. Belum difilter per visit_purpose_id (lihat MasterController::GetPaymentMethod buat
    // pola itu) -- nyusul kalau dibutuhin.
    public function GetPaymentMethodList(Request $request)
    {
        try {
            $data = DB::table('mr_payment_method')
                ->select('id', 'name', 'code')
                ->where('is_active', true)
                ->whereNotNull('payment_gateway_code')
                ->where('payment_gateway_code', '!=', '')
                ->get();

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // RequestPayment: minta QR/dst ke payment gateway (sudobridge -> Midtrans) buat 1 order.
    // Wajib payment_method_id yang punya payment_gateway_code keisi (sama kayak filter di
    // GetPaymentMethodList()) -- kalau kosong/null, ditolak "payment method tidak didukung".
    public function RequestPayment(Request $request)
    {
        try {
            $order_number = $request->input('order_number');
            $payment_method_id = $request->input('payment_method_id');

            if (!$order_number || !$payment_method_id) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order_number and payment_method_id are required',
                ]);
            }

            $data = (new PaymentGatewayServices())->RequestPayment($order_number, (int) $payment_method_id);

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // CheckPaymentStatus: polling status pembayaran -- cuma butuh order_number (bukan order_id,
    // Kiosk gak pernah pegang itu, lihat PaymentGatewayServices::CheckStatus()). Kalau statusnya
    // 'settlement', SavePayment() otomatis ke-trigger di dalam sana -- print kitchen (yang
    // sengaja ditunda, lihat SaveOrder()) baru jalan di titik ini.
    public function CheckPaymentStatus(Request $request, string $order_number)
    {
        try {
            $data = (new PaymentGatewayServices())->CheckStatus($order_number);

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // TopupBalance: minta topup saldo member -- Kiosk kirim phone_number, amount,
    // payment_method_id (WAJIB, wajib py payment_gateway_code keisi -- sama validasi kayak
    // RequestPayment(), Kiosk gak ada opsi tunai). member_id & payment_gateway_code di-resolve
    // di MemberBalanceServices::TopupBalance() (bukan dipercaya dari client langsung). Balikin
    // data QR ('pending'), lanjut polling ke CheckTopupStatus().
    public function TopupBalance(Request $request)
    {
        try {
            $phoneNumber = $request->input('phone_number');
            $amount = $request->input('amount');
            $paymentMethodId = $request->input('payment_method_id');
            $terminalId = $request->input('terminal_id');

            if (!$phoneNumber || !$amount || !$paymentMethodId || !$terminalId) {
                return response()->json([
                    'code' => 100,
                    'message' => 'phone_number, amount, payment_method_id, and terminal_id are required',
                ]);
            }

            $data = (new MemberBalanceServices())->TopupBalance($phoneNumber, (float) $amount, (int) $paymentMethodId, 'kiosk', (int) $terminalId);

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // CheckTopupStatus: polling status topup gateway -- dipanggil Kiosk sambil nunggu customer
    // scan QR (mirip CheckPaymentStatus, tapi buat topup saldo bukan bayar order).
    //
    // Begitu status "paid" -- trigger print struk (server-side, mirror pola PaymentServices.php
    // buat order: skip kalau flag_printer_frontend=true, device kiosk sendiri yang render/print
    // browser). Endpoint ini di-poll berkali-kali sampai paid, jadi WAJIB dedupe (tr_member_topup_print_log)
    // biar gak nyetak dobel tiap polling lanjut abis kebayar. Data struk (amount/member_name/
    // payment_gateway_code/paid_at/terminal_id) ditarik LIVE dari response sudobridge (stateless,
    // Laravel gak nyimpen ulang data topup apapun) -- payment_method_name doang yang diresolve
    // lokal dari mr_payment_method (sama arah kebalikan resolusi payment_gateway_code di TopupBalance()).
    public function CheckTopupStatus(Request $request, string $reference_number)
    {
        try {
            $data = (new MemberBalanceServices())->CheckTopupStatus($reference_number);

            if (($data['status'] ?? null) === 'paid') {
                $this->TriggerTopupPrintIfNeeded($reference_number, $data, $request);
            }

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // TriggerTopupPrintIfNeeded: dedupe guard + trigger print struk top-up. Dipanggil dari
    // CheckTopupStatus() begitu status "paid" kedeteksi -- lihat komentar di sana.
    private function TriggerTopupPrintIfNeeded(string $reference_number, array $data, Request $request): void
    {
        $alreadyPrinted = DB::table('tr_member_topup_print_log')
            ->where('reference_number', $reference_number)
            ->whereNotNull('printed_at')
            ->exists();
        if ($alreadyPrinted) {
            return;
        }

        DB::table('tr_member_topup_print_log')->updateOrInsert(
            ['reference_number' => $reference_number],
            ['created_at' => now()]
        );

        $terminal = !empty($data['terminal_id'])
            ? DB::table('mr_terminal')->where('id', $data['terminal_id'])->first()
            : null;

        // flag_printer_frontend=true -- device kiosk sendiri yang render/print browser (lewat
        // GetTopupPrintData() di bawah), backend gak nge-print server-side (sama pola persis
        // PaymentServices.php buat struk order). Kalau terminal gak ketemu (mis. terminal_id gak
        // dikirim) -- default print server-side.
        if ($terminal && $terminal->flag_printer_frontend) {
            DB::table('tr_member_topup_print_log')
                ->where('reference_number', $reference_number)
                ->update(['printed_at' => now()]);
            return;
        }

        // Station di-resolve dari $terminal->receipt_station_id (row yang SAMA yang barusan
        // dipakai buat cek flag_printer_frontend, gak query ulang) -- BEDA dari struk order
        // (PrintPayment/PrintBill, yang sejak 2026-11-12 resolve dari SESSION KASIR yang sedang
        // login, bukan lagi mr_setting.default_station global -- lihat PrintServices::RetrieveReceiptStationIdFromSession()).
        // Top-up disengajain per-terminal karena terminal_id-nya emang udah wajib ada di titik
        // ini. Kalau terminal gak ketemu ATAU receipt_station_id-nya belum di-set -- PrintTopup()
        // bakal no-op sendiri (guard StationModel di dalamnya), gak error, cuma gak nyetak.
        $stationId = $terminal ? ($terminal->receipt_station_id ?? 0) : 0;
        // Non-blocking (2026-11-23) -- lihat catatan lengkap di OrderServices::SaveOrder().
        PrintServices::dispatchPrintJob($request, 'topup', ['reference_number' => $reference_number, 'station_id' => (int) $stationId]);

        DB::table('tr_member_topup_print_log')
            ->where('reference_number', $reference_number)
            ->update(['printed_at' => now()]);
    }

    // GetTopupPrintData: varian JSON buat Kiosk yang flag_printer_frontend=true -- device sendiri
    // yang render/print browser (mirror persis GetPrintData() buat struk order). Data narik dari
    // PrintServices::ResolveTopupPrintData() (SAMA fungsi yang dipakai PrintTopup() server-side,
    // biar angka konsisten di kedua jalur), plus branch header/footer/logo.
    public function GetTopupPrintData(Request $request, string $reference_number)
    {
        try {
            $topupData = PrintServices::ResolveTopupPrintData($reference_number);
            if (!$topupData) {
                return response()->json([
                    'code' => 100,
                    'message' => 'topup has not been paid, there is no receipt for this yet',
                ]);
            }

            $branch = DB::table('mr_branch')->first();

            return response()->json([
                'code' => 0,
                'data' => array_merge($topupData, [
                    'branch' => [
                        'logo_header_src' => $branch->logo_header_src ?? null,
                        'printing_header' => $branch->printing_header ?? null,
                        'printing_footer' => $branch->printing_footer ?? null,
                        'image_footer_src' => $branch->image_footer_src ?? null,
                    ],
                ]),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // CancelPayment: cancel QR/attempt payment yang lagi aktif TANPA nyentuh status order (order
    // tetap 'pending') -- beda dari CancelOrder (yang niatnya emang batalin ordernya sekalian).
    // Dipakai kalau customer cuma mau batalin QR doang (ganti pikiran soal metode bayar, dll)
    // tapi masih niat lanjut bayar/edit order-nya nanti. Guard: cuma bisa dipanggil kalau order
    // masih status 'pending' DAN belum pernah dibayar (payment_number null) -- order yang
    // statusnya udah lain (paid/cancel/hold/expired/dst) ditolak duluan, gak sempat nyoba
    // cancel apa-apa ke Midtrans.
    //
    // Race guard: PaymentGatewayServices::CancelPendingAttempt() live-check ke Midtrans dulu
    // sebelum cancel -- kalau ternyata attempt-nya UDAH settlement (customer sempet bayar PERSIS
    // pas mau di-cancel), order otomatis kejadi 'paid' di dalam sana (bukan di-cancel), response
    // di sini ngasih tau itu bukannya pura-pura sukses cancel.
    public function CancelPayment(Request $request)
    {
        try {
            $order_number = $request->input('order_number');
            if (!$order_number) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order_number is required',
                ]);
            }

            $order = DB::table('tr_order')->where('order_number', $order_number)->first();
            if (!$order) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order not found',
                ]);
            }
            if ($order->status !== 'pending' || $order->payment_number !== null) {
                return response()->json([
                    'code' => 100,
                    'message' => 'this order payment cannot be cancelled (not pending status / already paid)',
                ]);
            }

            $result = (new PaymentGatewayServices())->CancelPendingAttempt($order_number);

            if ($result['settled']) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order has already been paid, cancellation aborted',
                ]);
            }

            if (!$result['cancelled']) {
                return response()->json([
                    'code' => 0,
                    'message' => 'no active payment to cancel',
                ]);
            }

            return response()->json([
                'code' => 0,
                'message' => 'payment cancelled successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetOrderHistory: list header order kiosk (order_source = 'kiosk'), filter date range by
    // order_in (bukan order_date -- order_in dateTime, punya jam, dan konsisten sama filter
    // tanggal yang dipakai modul lain kayak SalesServices/DayShiftServices) + optional
    // terminal_id. Belum termasuk list item -- detail per-order nyusul endpoint terpisah.
    // date_from/date_to optional, default hari ini kalau gak dikirim (format Y-m-d) --
    // date_to inclusive (dibandingin sampai < date_to + 1 hari). member_name pakai LEFT JOIN
    // (bukan inner) -- order tanpa member_id gak match mr_member, jangan sampai ke-drop dari
    // list gara-gara inner join.
    //
    // payment_method_id/payment_method diambil dari attempt TERAKHIR di tr_kiosk_payment_request
    // (bukan dari tr_order_payment) -- sengaja, biar tetap ada meski order-nya masih 'pending'
    // (belum kebayar). Kiosk butuh payment_method_id ini buat retry langsung dari list history:
    // order pending di-tap -> panggil ulang payment/request pakai payment_method_id yang sama,
    // gak perlu customer milih payment method lagi dari awal.
    //
    // visit_purpose_id/visit_purpose_name -- LEFT JOIN mr_visit_purpose langsung (tro.visit_purpose_id
    // itu FK ke mr_visit_purpose.id, bukan ke mr_branch_visit_purpose -- pola yang sama dipakai
    // OrderServices::viewOrder() di POS).
    public function GetOrderHistory(Request $request)
    {
        try {
            $dateFrom = $request->query('date_from') ?: now()->toDateString();
            $dateTo = $request->query('date_to') ?: now()->toDateString();
            $terminalId = $request->query('terminal_id');

            $where = "o.order_source = 'kiosk' AND o.order_in >= ? AND o.order_in < DATE_ADD(?, INTERVAL 1 DAY)";
            $bindings = [$dateFrom, $dateTo];

            if ($terminalId) {
                $where .= " AND o.terminal_id = ?";
                $bindings[] = $terminalId;
            }

            $data = DB::select("SELECT
                    o.order_number,
                    o.payment_number,
                    o.status,
                    o.order_in,
                    o.order_name,
                    o.total_billing,
                    o.total_item,
                    o.customer_phone_number,
                    m.name as member_name,
                    o.visit_purpose_id,
                    mvp.name as visit_purpose_name,
                    latest.payment_method_id,
                    latest.expired_at as payment_expired_at,
                    pm.name as payment_method
                    FROM tr_order o
                    LEFT JOIN mr_member m ON m.id = o.member_id
                    LEFT JOIN mr_visit_purpose mvp ON mvp.id = o.visit_purpose_id
                    LEFT JOIN (
                        SELECT kpr.order_number, kpr.payment_method_id, kpr.expired_at
                        FROM tr_kiosk_payment_request kpr
                        INNER JOIN (
                            SELECT order_number, MAX(created_at) as max_created_at
                            FROM tr_kiosk_payment_request
                            GROUP BY order_number
                        ) latest_kpr ON latest_kpr.order_number = kpr.order_number
                            AND latest_kpr.max_created_at = kpr.created_at
                    ) latest ON latest.order_number = o.order_number
                    LEFT JOIN mr_payment_method pm ON pm.id = latest.payment_method_id
                    WHERE $where
                    ORDER BY o.order_in DESC", $bindings);

            return response()->json([
                'code' => 0,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // CancelOrder: batalin order kiosk sebelum bayar -- reuse OrderServices::CancelOrder() yang
    // sama dipakai POS (udah guard cuma order status pending/hold yang bisa di-cancel, order yang
    // udah paid otomatis ketolak). Sebelum itu, kalau order ini masih punya attempt payment
    // pending (customer sempat minta QR tapi belum bayar), attempt itu ikut di-cancel ke Midtrans
    // juga (lihat PaymentGatewayServices::CancelPendingAttempt()) -- biar gak nyangkut sendiri.
    //
    // Race guard: CancelPendingAttempt() sekarang live-check ke Midtrans dulu -- kalau ternyata
    // attempt-nya udah settlement duluan (customer sempet bayar PERSIS pas mau di-cancel), order
    // otomatis kejadi 'paid' di dalam sana (bukan 'cancel'). Gak perlu guard tambahan eksplisit
    // di sini -- OrderServices::CancelOrder() di bawah udah otomatis nolak (status udah bukan
    // pending/hold lagi begitu jadi 'paid'), pesan errornya udah cukup jelas apa adanya.
    public function CancelOrder(Request $request)
    {
        try {
            $order_number = $request->input('order_number');
            $notes = $request->input('notes', '');

            if (!$order_number) {
                return response()->json([
                    'code' => 100,
                    'message' => 'order_number is required',
                ]);
            }

            (new PaymentGatewayServices())->CancelPendingAttempt($order_number);
            $message = OrderServices::CancelOrder($order_number, $notes);

            return response()->json([
                'code' => 0,
                'message' => $message,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // GetBranchVisitPurposeDetail: detail 1 visit purpose (config vat/pb1/service_charge/
    // order_fee, plus rate-nya masing-masing) + pohon menu lengkap (category > subcategory >
    // item) buat visit purpose itu. Reuse MenuServices::GetMasterMenuList() apa adanya (tax
    // resolution & package handling-nya rumit, lebih aman reuse daripada ditulis ulang) --
    // filter satu baris sesuai $id, terus reshape ke snake_case.
    // channel 'kiosk' (2026-09-18, sebelumnya default 'pos') -- item-level filter-nya sekarang
    // mpd.qr_order = true, BUKAN mpd.pos lagi. Kiosk = terminal self-service outlet, diputusin
    // lebih deket semantiknya ke channel QR Order (customer self-service) daripada ke POS staff.
    public function GetBranchVisitPurposeDetail(Request $request, int $id)
    {
        try {
            $allVisitPurpose = MenuServices::GetMasterMenuList('kiosk');

            $vp = null;
            foreach ($allVisitPurpose as $row) {
                if ($row->id == $id) {
                    $vp = $row;
                    break;
                }
            }

            if (!$vp) {
                return response()->json([
                    'code' => 100,
                    'message' => 'visit purpose not found',
                ]);
            }

            // service_charge/vat/pb1 di mr_branch_visit_purpose itu tax_id (FK ke mr_tax),
            // bukan rate langsung -- resolve rate-nya sekalian biar kiosk gak perlu manggil
            // endpoint lain cuma buat tau persennya.
            $taxRates = DB::table('mr_tax')
                ->whereIn('id', [$vp->serviceCharge, $vp->vat, $vp->pb1])
                ->pluck('rate', 'id');

            // Subcategory/category kosong DIBUANG (2026-09-18) -- category/subcategory query di
            // GetMasterMenuList() gak difilter channel (cuma pricelist_id), jadi sebelum ini
            // subcategory yang SEMUA item-nya kefilter qr_order=false tetap nongol di response
            // dengan items:[] kosong (folder menu yang keliatan ada tapi begitu dibuka gak ada
            // isinya). Sengaja cuma dibenerin di Kiosk (bukan di GetMasterMenuList() yang
            // dipakai bareng POS) -- POS staff mungkin masih perlu liat struktur kategori
            // lengkap apa adanya, ini murni soal UX Kiosk customer-facing.
            // notes_menu (2026-09-24): sudah di-resolve di dalam MenuServices::GetMasterMenuList()
            // sendiri (field notesMenu di tiap item & menu_package_list, isinya full_notes buat
            // channel 'kiosk') -- di sini tinggal passthrough lewat mapKioskMenuItem(), gak perlu
            // resolve ulang.
            $categories = [];
            foreach ($vp->menuPriceList as $cat) {
                $subcategories = [];
                foreach ($cat->subCategoryData as $sub) {
                    $items = [];
                    foreach ($sub->menuList as $item) {
                        $items[] = $this->mapKioskMenuItem($item);
                    }
                    if (count($items) === 0) {
                        continue;
                    }
                    $subcategories[] = [
                        'subcategory_id' => $sub->subCategoryId,
                        'subcategory_name' => $sub->SubCategoryName,
                        'icon_src' => $sub->subCategoryIconSrc,
                        'banner_src' => $sub->subCategoryBannerSrc,
                        'sequence' => $sub->sequence,
                        'items' => $items,
                    ];
                }
                if (count($subcategories) === 0) {
                    continue;
                }
                $categories[] = [
                    'category_id' => $cat->categoryId,
                    'category_name' => $cat->categoryName,
                    'subcategories' => $subcategories,
                ];
            }

            return response()->json([
                'code' => 0,
                'data' => [
                    'visit_purpose_id' => $vp->id,
                    'service_charge' => $vp->serviceCharge,
                    'service_charge_rate' => $taxRates[$vp->serviceCharge] ?? null,
                    'vat' => $vp->vat,
                    'vat_rate' => $taxRates[$vp->vat] ?? null,
                    'pb1' => $vp->pb1,
                    'pb1_rate' => $taxRates[$vp->pb1] ?? null,
                    'order_fee' => $vp->orderFee,
                    'menu_pricelist_id' => $vp->menuPriceListId,
                    'categories' => $categories,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // SaveOrder: 1 endpoint buat create DAN edit, dibedain dari `order_number` -- sama persis
    // konvensi POS (OrderController::saveOrder(), 1 route buat keduanya). `order_number`
    // kosong/gak dikirim -> create baru (wrapper tipis ke atas OrderServices::SaveOrder(),
    // reuse persis logic yang sama dipakai POS). `order_number` diisi -> edit (branch
    // editExistingOrder() di bawah, TIDAK lewat OrderServices::SaveOrder() -- ada alasannya,
    // lihat komentar di situ).
    //
    // Buat create, 2 hal di-resolve/dipaksa di sini, gak dipercaya dari client:
    // - order_source di-hardcode 'kiosk' (bukan dari client), dipakai OrderServices buat nunda
    //   print kitchen sampai payment sukses (lihat PaymentServices::SavePayment()).
    // - table_section_id diambil dari mr_terminal.table_section_id (device Kiosk pra-dikonfigurasi
    //   ke 1 table section tetap), bukan dipilih user -- kalau kosong, terminal itu emang belum
    //   di-setup buat kiosk, gak bisa lanjut. Gak relevan buat edit (table_section_id order gak
    //   berubah abis dibuat), jadi validasi ini di-skip pas order_number diisi.
    public function SaveOrder(Request $request)
    {
        try {
            $order_number = $request->input('order_number');
            if ($order_number) {
                return $this->editExistingOrder($request, $order_number);
            }

            $terminal_id = $request->input('terminal_id');
            if (!$terminal_id) {
                return response()->json([
                    'code' => 100,
                    'message' => 'terminal_id is required',
                ]);
            }

            $terminal = DB::table('mr_terminal')->where('id', $terminal_id)->first();
            if (!$terminal) {
                return response()->json([
                    'code' => 100,
                    'message' => 'terminal not found',
                ]);
            }

            if (!$terminal->table_section_id) {
                return response()->json([
                    'code' => 100,
                    'message' => 'this terminal has not been configured with a table_section_id, please contact admin',
                ]);
            }

            $mapped = $this->mapKioskOrderPayload($request->all());
            $mapped['orderSource'] = 'kiosk';
            $mapped['tableSectionId'] = $terminal->table_section_id;

            $request->replace($mapped);

            $order_number = OrderServices::SaveOrder($request);

            return response()->json([
                'code' => 0,
                'data' => [
                    'order_number' => $order_number,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'code' => 100,
                'message' => $e->getMessage(),
            ]);
        }
    }

    // editExistingOrder: dipanggil SaveOrder() pas order_number diisi. SENGAJA gak reuse branch
    // edit OrderServices::SaveOrder() (yang merge-by-ulid, dipakai POS) -- itu logic dirancang
    // buat POS, dimana sebagian item order yang lagi jalan bisa aja UDAH keprint ke dapur
    // (done_print=true), jadi harus di-preserve/di-merge, bukan dihapus. Kiosk beda kondisi:
    // print kitchen SELALU ditunda sampai payment sukses (lihat SaveOrder() di atas), jadi
    // gak ada baris tr_order_detail yang perlu dijaga -- REPLACE-ALL (hapus semua baris lama,
    // insert ulang full list_order yang dikirim) aman dipakai di sini, dan lebih simpel buat
    // client (kirim cart lengkap tiap kali, gak perlu tracking ulid item lama vs baru).
    //
    // Konsekuensi replace-all: validasi/potong stok (mr_item.stok_qty, dilakuin pas create)
    // SENGAJA di-skip di sini -- kalau ikut dilakuin buat SEMUA item di list baru (termasuk
    // yang sebenernya udah ada dari sebelumnya), stok bakal double-potong tiap kali order
    // diedit. Cancel-order sendiri juga belum ngembaliin stok (lihat OrderServices::CancelOrder()),
    // jadi tracking stok emang udah gak fully-consistent di flow ini -- gak diperparah di sini,
    // tapi juga gak diperbaiki (di luar scope).
    private function editExistingOrder(Request $request, string $order_number)
    {
        $order = DB::table('tr_order')->where('order_number', $order_number)->first();
        if (!$order) {
            return response()->json([
                'code' => 100,
                'message' => 'order not found',
            ]);
        }
        if (!in_array($order->status, ['pending', 'hold'])) {
            return response()->json([
                'code' => 100,
                'message' => 'order can no longer be edited (not pending/hold status)',
            ]);
        }

        // QR aktif (kalau ada) digenerate buat total_billing versi LAMA -- begitu order diedit
        // amount-nya bisa berubah, QR lama jadi gak valid lagi buat nominal baru.
        //
        // Race guard: kalau CancelPendingAttempt() ternyata nemuin attempt-nya UDAH settlement
        // (customer sempet bayar PERSIS pas mau diedit -- sistem ini polling, ada window race),
        // order-nya otomatis kejadi 'paid' di dalam sana, BUKAN di-cancel. Jangan lanjut
        // replace-all kalau itu kejadian -- item/nominal yang udah dibayar gak boleh ketimpa
        // sama isi edit yang baru.
        $cancelResult = (new PaymentGatewayServices())->CancelPendingAttempt($order_number);
        if ($cancelResult['settled']) {
            return response()->json([
                'code' => 100,
                'message' => 'order has already been paid, can no longer be edited',
            ]);
        }

        $data = $request->all();
        $listOrder = $data['list_order'] ?? [];
        $customerPhoneNumber = $data['customer_phone_number'] ?? null;

        DB::beginTransaction();
        try {
            $oldUlids = DB::table('tr_order_detail')->where('order_number', $order_number)->pluck('ulid');
            DB::table('tr_order_detail_package')->whereIn('tr_order_detail_ulid', $oldUlids)->delete();
            DB::table('tr_order_detail')->where('order_number', $order_number)->delete();

            $orderDetailRows = [];
            $orderDetailPackageRows = [];
            foreach ($listOrder as $item) {
                $ulid = (string) Str::ulid();
                $qty = (int) ($item['qty'] ?? 0);

                $calc = $this->recomputeKioskUnit($item);

                $orderDetailRows[] = [
                    'ulid' => $ulid,
                    'order_number' => $order_number,
                    'pricelist_detail_id' => $item['menu_pricelist_id'] ?? null,
                    'menu_id' => $item['menu_id'] ?? null,
                    'qty' => $qty,
                    'flag_inclusive_tax' => $item['flag_inclusive_tax'] ?? null,
                    'price_pos' => $item['price'] ?? null,
                    'tax_id' => $item['tax_id'] ?? null,
                    'tax_type' => $item['tax_type'] ?? null,
                    'tax_rate' => $calc['tax_rate'],
                    'tax_amount' => $calc['tax_amount'],
                    'service_charge_id' => $item['service_charge_id'] ?? null,
                    'service_charge_rate' => $calc['service_charge_rate'],
                    'service_charge_amount' => $calc['service_charge_amount'],
                    'promo_id' => $item['promo_id'] ?? null,
                    'is_free_item_promo' => $item['is_free_item_promo'] ?? false,
                    'discount_percent' => $calc['discount_percent'],
                    'discount_amount' => $calc['discount_amount'],
                    'net_price' => $calc['net_price'],
                    'dpp' => $calc['dpp'],
                    'total' => $calc['total'], // per satuan, sama dengan OrderServices::SaveOrder()
                    'notes' => $item['notes'] ?? null,
                    'batch' => 1,
                ];

                foreach ($item['menu_package_list'] ?? [] as $pkg) {
                    $pkgQty = (int) ($pkg['qty'] ?? 0);
                    $pkgCalc = $this->recomputeKioskUnit($pkg);

                    $orderDetailPackageRows[] = [
                        'ulid' => (string) Str::ulid(),
                        'tr_order_detail_ulid' => $ulid,
                        'menu_package_id' => $pkg['menu_package_id'] ?? null,
                        'menu_id' => $pkg['menu_id'] ?? null,
                        'qty' => $pkgQty,
                        'flag_inclusive_tax' => $pkg['flag_inclusive_tax'] ?? null,
                        'price_pos' => $pkg['price'] ?? null,
                        'tax_id' => $pkg['tax_id'] ?? null,
                        'tax_type' => $pkg['tax_type'] ?? null,
                        'tax_rate' => $pkgCalc['tax_rate'],
                        'tax_amount' => $pkgCalc['tax_amount'],
                        'service_charge_id' => $pkg['service_charge_id'] ?? null,
                        'service_charge_rate' => $pkgCalc['service_charge_rate'],
                        'service_charge_amount' => $pkgCalc['service_charge_amount'],
                        'promo_id' => $pkg['promo_id'] ?? null,
                        'discount_percent' => $pkgCalc['discount_percent'],
                        'discount_amount' => $pkgCalc['discount_amount'],
                        'net_price' => $pkgCalc['net_price'],
                        'dpp' => $pkgCalc['dpp'],
                        'total' => $pkgCalc['total'], // per satuan
                        'notes' => $pkg['notes'] ?? null,
                    ];
                }
            }

            if (count($orderDetailRows) > 0) {
                DB::table('tr_order_detail')->insert($orderDetailRows);
            }
            if (count($orderDetailPackageRows) > 0) {
                DB::table('tr_order_detail_package')->insert($orderDetailPackageRows);
            }

            DB::table('tr_order')->where('order_number', $order_number)->update([
                'order_name' => $data['order_name'] ?? $order->order_name,
                'customer_phone_number' => $customerPhoneNumber,
                'pax' => $data['order_pax'] ?? $order->pax,
                'order_fee' => $data['order_fee'] ?? $order->order_fee,
                'delivery_cost' => $data['delivery_cost'] ?? $order->delivery_cost,
                'member_id' => $this->resolveMemberIdByPhone($customerPhoneNumber),
                'sync_at' => null,
            ]);

            // sub_total/total_discount/total_tax/total_service_charge/total_item/total_billing
            // DIHITUNG ULANG server-side dari baris tr_order_detail/tr_order_detail_package yang
            // baru saja di-insert (2026-11-18) -- sama persis pola SaveOrder(), FE boleh tetap
            // kirim field2 itu di request tapi diabaikan total. order_fee/delivery_cost TETAP
            // FE-trusted (passthrough di atas), persis exception yang sama di SaveOrder().
            OrderServices::RecalculateOrderTotals($order_number);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return response()->json([
            'code' => 0,
            'data' => [
                'order_number' => $order_number,
            ],
        ]);
    }

    // recomputeKioskUnit: hitung ulang net_price/discount_amount/dpp/tax_amount/
    // service_charge_amount/total (PER UNIT, belum dikali qty) dari input mentah Kiosk -- BUKAN
    // percaya field turunan yang dikirim Kiosk, karena app Kiosk (repo terpisah, di luar sini)
    // belum tentu ikut diupdate ke rumus baru. Backend jadi otoritas terakhir buat angka
    // finansial, gak nelen mentah-mentah hasil hitungan client manapun.
    //
    // Delegasi ke OrderServices::CalculateLineItem() (2026-11-18) -- rumus SAMA PERSIS yang
    // dipakai SaveOrder() (5 langkah: netPrice -> dpp -> taxAmount -> serviceChargeAmount ->
    // total), 1 sumber kebenaran, lihat komentar di fungsi itu buat detail formula.
    //
    // taxRate/serviceChargeRate (2026-11-18, BARU) -- di-resolve server-side dari mr_tax lewat
    // OrderServices::ResolveTaxRate(), BUKAN dipercaya mentah dari tax_rate/service_charge_rate
    // yang dikirim Kiosk lagi -- FE cukup kirim tax_id/service_charge_id, nilai rate yang
    // dikirim diabaikan (walau boleh tetap ada di payload). Nilai resolved dikembalikan di
    // return value ('tax_rate'/'service_charge_rate') supaya caller nyimpen yang benar.
    //
    // Diskon PERSEN (discount_rate > 0) dihitung ULANG dari basis netPrice di sini --
    // discount_value yang dikirim Kiosk diabaikan buat kasus ini, soalnya kemungkinan besar
    // masih basis gross (rumus lama). Diskon NOMINAL (discount_rate == 0 / gak ada promo)
    // dipercaya apa adanya dari discount_value -- nominal gak ada masalah basis.
    private function recomputeKioskUnit(array $item): array
    {
        $price = (float) ($item['price'] ?? 0);
        $taxRate = OrderServices::ResolveTaxRate(isset($item['tax_id']) ? (int) $item['tax_id'] : null);
        $serviceChargeRate = OrderServices::ResolveTaxRate(isset($item['service_charge_id']) ? (int) $item['service_charge_id'] : null);
        $flagInclusiveTax = (bool) ($item['flag_inclusive_tax'] ?? false);
        $discountRate = (float) ($item['discount_rate'] ?? 0);

        // discountAmount butuh netPrice (basis diskon persen) -- hitung netPrice dulu lewat 1
        // panggilan awal (discountAmount=0), baru panggil lagi dengan discountAmount final.
        $netPriceOnly = OrderServices::CalculateLineItem($price, $taxRate, $serviceChargeRate, $flagInclusiveTax, 0);

        if ($discountRate > 0) {
            $discountAmount = round($discountRate / 100 * $netPriceOnly['netPrice'], 2);
        } else {
            $discountAmount = (float) ($item['discount_value'] ?? 0);
        }

        $calc = OrderServices::CalculateLineItem($price, $taxRate, $serviceChargeRate, $flagInclusiveTax, $discountAmount);

        return [
            'net_price' => $calc['netPrice'],
            'discount_percent' => $discountRate,
            'discount_amount' => round($discountAmount, 2),
            'dpp' => $calc['dpp'],
            'tax_rate' => $taxRate,
            'tax_amount' => $calc['taxAmount'],
            'service_charge_rate' => $serviceChargeRate,
            'service_charge_amount' => $calc['serviceChargeAmount'],
            'total' => $calc['total'],
        ];
    }

    // mapKioskOrderPayload: convert payload save-order (bikin baru) dari snake_case (konvensi
    // Kiosk) ke camelCase yang diharapkan OrderServices::SaveOrder() (dipakai bareng POS, gak
    // diubah). Cuma dipakai buat jalur create -- editExistingOrder() gak lewat sini (gak lewat
    // OrderServices sama sekali, lihat komentar di situ).
    private function mapKioskOrderPayload(array $data): array
    {
        $listOrder = [];
        foreach ($data['list_order'] ?? [] as $item) {
            $qty = (int) ($item['qty'] ?? 0);

            $menuPackageList = [];
            foreach ($item['menu_package_list'] ?? [] as $pkg) {
                $pkgQty = (int) ($pkg['qty'] ?? 0);
                $pkgCalc = $this->recomputeKioskUnit($pkg);

                $menuPackageList[] = [
                    'menuPackageId' => $pkg['menu_package_id'] ?? null,
                    'menuId' => $pkg['menu_id'] ?? null,
                    'qty' => $pkgQty,
                    'flagInclusiveTax' => $pkg['flag_inclusive_tax'] ?? null,
                    'price' => $pkg['price'] ?? null,
                    'taxId' => $pkg['tax_id'] ?? null,
                    'taxType' => $pkg['tax_type'] ?? null,
                    'taxRate' => $pkgCalc['tax_rate'],
                    'taxAmount' => $pkgCalc['tax_amount'],
                    'serviceChargeId' => $pkg['service_charge_id'] ?? null,
                    'serviceChargeRate' => $pkgCalc['service_charge_rate'],
                    'serviceChargeAmount' => $pkgCalc['service_charge_amount'],
                    'promoId' => $pkg['promo_id'] ?? null,
                    'discountPercent' => $pkgCalc['discount_percent'],
                    'discountAmount' => $pkgCalc['discount_amount'],
                    'netPrice' => $pkgCalc['net_price'],
                    'dpp' => $pkgCalc['dpp'],
                    'total' => $qty * $pkgQty * $pkgCalc['total'],
                    'notes' => $pkg['notes'] ?? null,
                ];
            }

            $calc = $this->recomputeKioskUnit($item);

            $listOrder[] = [
                'menuPricelistId' => $item['menu_pricelist_id'] ?? null,
                'menuId' => $item['menu_id'] ?? null,
                'qty' => $qty,
                'flagInclusiveTax' => $item['flag_inclusive_tax'] ?? null,
                'price' => $item['price'] ?? null,
                'taxId' => $item['tax_id'] ?? null,
                'taxType' => $item['tax_type'] ?? null,
                'taxRate' => $calc['tax_rate'],
                'taxAmount' => $calc['tax_amount'],
                'serviceChargeId' => $item['service_charge_id'] ?? null,
                'serviceChargeRate' => $calc['service_charge_rate'],
                'serviceChargeAmount' => $calc['service_charge_amount'],
                'promoId' => $item['promo_id'] ?? null,
                'isFreeItemPromo' => $item['is_free_item_promo'] ?? false,
                'discountPercent' => $calc['discount_percent'],
                'discountAmount' => $calc['discount_amount'],
                'netPrice' => $calc['net_price'],
                'dpp' => $calc['dpp'],
                'total' => $qty * $calc['total'],
                'notes' => $item['notes'] ?? null,
                'menuPackageList' => $menuPackageList,
            ];
        }

        $customerPhoneNumber = $data['customer_phone_number'] ?? null;

        return [
            'orderNumber' => '',
            'orderName' => $data['order_name'] ?? '',
            'customerPhoneNumber' => $customerPhoneNumber,
            'terminalId' => $data['terminal_id'] ?? null,
            'visitPurposeId' => $data['visit_purpose_id'] ?? null,
            'priceListId' => $data['price_list_id'] ?? null,
            'orderPax' => $data['order_pax'] ?? null,
            'totalItem' => $data['total_item'] ?? null,
            'subTotal' => $data['sub_total'] ?? null,
            'totalTax' => $data['total_tax'] ?? null,
            'totalServiceCharge' => $data['total_service_charge'] ?? null,
            'totalBilling' => $data['total_billing'] ?? null,
            'totalDiscount' => $data['total_discount'] ?? 0,
            // orderFee/deliveryCost FE-trusted (sama exception yang sama di SaveOrder()), bukan
            // hasil kalkulasi item -- harus di-passthrough di sini.
            'orderFee' => $data['order_fee'] ?? 0,
            'deliveryCost' => $data['delivery_cost'] ?? 0,
            // memberId gak lagi dipercaya dari client -- di-derive dari customerPhoneNumber
            // (kalau ada isinya) lewat data lokal mr_member (bukan live ke ERP, ini jalur
            // kritis nyimpen order, gak boleh gantung koneksi ke ERP -- live check ada
            // sendiri di GET /api/kiosk/member/check/{phone_number}). Kosong/gak ketemu ->
            // tetap null, order tetap kesimpen (bukan syarat wajib jadi member).
            'memberId' => $this->resolveMemberIdByPhone($customerPhoneNumber),
            'listOrder' => $listOrder,
        ];
    }

    // resolveMemberIdByPhone: cari member_id dari nomor HP yang dikirim customer, pakai data
    // lokal mr_member (sync, bukan live ke ERP). Null/string kosong -> skip, gak usah dicari.
    private function resolveMemberIdByPhone(?string $phoneNumber): ?int
    {
        if (empty($phoneNumber)) {
            return null;
        }

        $member = DB::table('mr_member')
            ->where('phone_number', $phoneNumber)
            ->where('is_active', 1)
            ->first();

        return $member->id ?? null;
    }

    // mapKioskMenuItem: reshape 1 item dari MenuServices::GetMasterMenuList() (camelCase, plus
    // packageList bertingkat) ke snake_case flat sesuai konvensi kiosk.
    // notesMenu (2026-09-24): sudah di-resolve di MenuServices::GetMasterMenuList() sendiri
    // (item->notesMenu dan tiap mpl->notesMenu di menuPackageList), tinggal passthrough ke
    // notes_menu snake_case di sini.
    private function mapKioskMenuItem($item)
    {
        $packageList = [];
        foreach ($item->packageList ?? [] as $pkg) {
            $menuPackageList = [];
            foreach ($pkg->menuPackageList ?? [] as $mpl) {
                $menuPackageList[] = [
                    'menu_package_id' => $mpl->menuPackageId,
                    'item_id' => $mpl->itemId,
                    'menu_name' => $mpl->menuName,
                    'description' => $mpl->menuDescription ?? null,
                    'menu_price' => $mpl->menuPrice,
                    'tax_type' => $mpl->taxType,
                    'bom_id' => $mpl->bomId,
                    'icon_src' => $mpl->iconSrc ?? null,
                    'tax_id' => $mpl->taxId,
                    'tax_rate' => $mpl->taxRate,
                    'service_charge_id' => $mpl->serviceChargeId ?? null,
                    'service_charge_rate' => $mpl->serviceChargeRate ?? null,
                    'default_item' => $mpl->defaultItem,
                    'notes_menu' => $mpl->notesMenu ?? [],
                ];
            }
            $packageList[] = [
                'package_id' => $pkg->packageId,
                'package_name' => $pkg->packageName,
                'min_qty' => $pkg->minQty,
                'max_qty' => $pkg->maxQty,
                'menu_package_list' => $menuPackageList,
            ];
        }

        return [
            'detail_pricelist_id' => $item->menuPricelistId,
            'item_id' => $item->itemId,
            'item_id_real' => $item->itemid_real,
            'menu_code' => $item->menuCode,
            'menu_name' => $item->menuName,
            'description' => $item->menuDescription ?? null,
            'menu_color' => $item->menuColor,
            'image_src' => $item->imageSrc ?? null,
            'icon_src' => $item->iconSrc ?? null,
            'bom_id' => $item->bomId,
            'category_id' => $item->categoryId,
            'subcategory_id' => $item->subCategoryId,
            'menu_price' => $item->menuPrice,
            'flag_inclusive_tax' => $item->flagInclusiveTax,
            'tax_type' => $item->taxType,
            'stok_qty' => $item->stokQty,
            'flag_sold_out' => $item->flagSoldOut,
            'tax_id' => $item->taxId,
            'tax_rate' => $item->taxRate,
            'service_charge_id' => $item->serviceChargeId ?? null,
            'service_charge_rate' => $item->serviceChargeRate ?? null,
            'package_id_real' => $item->packageid_real ?? null,
            'separate_print_package' => $item->separatePrintPackage ?? null,
            'notes_menu' => $item->notesMenu ?? [],
            'package_list' => $packageList,
        ];
    }
}
