<?php

use App\Services\PaymentGatewayServices;

// order_id yang dikirim ke service payment WAJIB diawali kode tenant (huruf besar), diambil dari awalan token cabang POS.
// Service payment membaca 4 karakter pertama order_id (huruf kecil) sebagai kode tenant.

it('mengambil kode tenant dari awalan token dan menjadikannya huruf besar', function () {
    $token = 'tst9-' . str_repeat('ab12', 16);
    expect(PaymentGatewayServices::TenantPrefix($token))->toBe('TST9');
    expect(PaymentGatewayServices::TenantPrefix('sudo-9f2c'))->toBe('SUDO');
    expect(PaymentGatewayServices::TenantPrefix('SUDO-9f2c'))->toBe('SUDO');
});

it('hasil awalan kembali menjadi kode tenant saat dibaca service payment', function () {
    $orderId = PaymentGatewayServices::TenantPrefix('tst9-abc') . 'NO1SBE20261119162450';
    expect($orderId)->toBe('TST9NO1SBE20261119162450');
    expect(strtolower(substr($orderId, 0, 4)))->toBe('tst9');
});

it('gagal tertutup untuk token tanpa awalan tenant yang valid', function (?string $token) {
    expect(fn () => PaymentGatewayServices::TenantPrefix($token))
        ->toThrow(\Exception::class, 'awalan tenant');
})->with([
    'null' => [null],
    'kosong' => [''],
    'token lama tanpa awalan (hex polos)' => [str_repeat('ab12', 16)],
    'awalan terlalu pendek' => ['abc-123'],
    'awalan terlalu panjang' => ['abcde-123'],
    'diawali angka' => ['1abc-123'],
    'karakter di luar pola' => ['ab_c-123'],
    'tanpa pemisah' => ['tst9'],
    'hanya pemisah' => ['-abc'],
]);
