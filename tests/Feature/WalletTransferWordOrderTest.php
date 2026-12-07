<?php

/**
 * Pindah saldo antardompet (7 Des 2026):
 *  - "Pindah ke Dompet Utama 500k dari BSI" & "Pindah saldo ke Dompet Utama 500k dari BSI"
 *    dibalas "Format Transfer Tidak Dikenali": hasil pola dibaca dengan nomor urut yang salah.
 *  - "Pindah saldo 500k dari BSI ke Dompet utama" tercatat sebagai pengeluaran biasa:
 *    pola tidak mengizinkan spasi sesudah kata "saldo".
 *  - "Dompet Utama" yang bukan nama dompet = dompet bawaan tenant.
 */

use App\Jobs\ProcessIncomingMessage;
use App\Models\Balance;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Category\CategoryManagerService;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function trfSend(string $text): string
{
    $GLOBALS['trf_replies'] = [];
    $message = Message::create([
        'tenant_id' => test()->tenant->id, 'channel_id' => test()->channel->id, 'channel' => 'whatsapp',
        'channel_account' => '628999000777', 'sender_id' => '6281800000077',
        'message_id' => 'trf-'.uniqid('', true), 'type' => 'text', 'content' => $text, 'timestamp' => time(),
    ]);
    (new ProcessIncomingMessage($message))->handle();

    return implode("\n---\n", $GLOBALS['trf_replies']);
}

beforeEach(function () {
    Cache::flush();
    config(['services.finwa_ai.enabled' => false, 'finwa_reply_edit.enabled' => false, 'finwa_push.enabled' => false]);
    Http::fake(['*' => Http::response(['error' => 'offline'], 500)]);
    $mock = $this->mock(WhatsAppService::class);
    $mock->shouldIgnoreMissing();
    $mock->shouldReceive('sendMessage')->andReturnUsing(function ($s, $to, $text) {
        $GLOBALS['trf_replies'][] = $text;

        return ['success' => true, 'data' => ['messageId' => 'wa-'.count($GLOBALS['trf_replies'])]];
    });

    $this->tenant = Tenant::create(['name' => 'TrfWallet', 'slug' => 'trf-wallet', 'is_active' => true]);
    $this->channel = Channel::create([
        'tenant_id' => $this->tenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000777',
        'name' => 'TrfWallet', 'config' => ['session_id' => 'wa_trf'], 'is_active' => true,
    ]);
    User::create([
        'name' => 'TrfWallet', 'email' => 'trf@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => '6281800000077', 'tenant_id' => $this->tenant->id,
    ]);
    (new CategoryManagerService)->createCategoriesForTenant($this->tenant->id);
    Balance::create([
        'tenant_id' => $this->tenant->id, 'account_name' => 'Dompet Utama', 'account_type' => 'cash',
        'currency' => 'IDR', 'balance' => 1_000_000, 'balance_date' => now()->toDateString(),
        'is_active' => true, 'is_default' => true,
    ]);
});

function trfBalance(string $name): int
{
    return (int) Balance::where('tenant_id', test()->tenant->id)->where('account_name', $name)->value('balance');
}

beforeEach(function () {
    // Susunan seperti pelanggan: dompet bawaan bernama lain + rekening BSI
    Balance::where('tenant_id', $this->tenant->id)->update(['account_name' => 'Shopeepay', 'account_type' => 'wallet']);
    Balance::create([
        'tenant_id' => $this->tenant->id, 'account_name' => 'BSI', 'account_type' => 'bank',
        'currency' => 'IDR', 'balance' => 2_000_000, 'balance_date' => now()->toDateString(),
        'is_active' => true, 'is_default' => false,
    ]);
});

it('memindahkan saldo antardompet dalam berbagai urutan kata', function (string $text) {
    $reply = trfSend($text);

    expect($reply)->toContain('Transfer Berhasil')
        ->and($reply)->not->toContain('Format Transfer Tidak Dikenali');
    expect(trfBalance('BSI'))->toBe(1_500_000);
    expect(trfBalance('Shopeepay'))->toBe(1_500_000);
    expect(Balance::where('tenant_id', $this->tenant->id)->count())->toBe(2);
})->with([
    'Pindah ke Dompet Utama 500k dari BSI',
    'Pindah saldo ke Dompet Utama 500k dari BSI',
    'Pindah saldo 500k dari BSI ke Dompet utama',
    'pindah saldo ke shopeepay dari BSI 500rb',
    'transfer 500rb dari BSI ke Shopeepay',
    'transfer dari BSI ke Shopeepay 500.000',
    'pindahkan saldo BSI 500rb ke Shopeepay',
    'kirim 500rb dari BSI ke Shopeepay',
    'kirim dari BSI ke Shopeepay 500rb',
]);

it('dompet yang memang bernama "Dompet Utama" tetap dipakai apa adanya', function () {
    Balance::where('tenant_id', $this->tenant->id)->where('account_name', 'Shopeepay')
        ->update(['account_name' => 'Dompet Utama', 'account_type' => 'cash']);

    expect(trfSend('Pindah saldo 500k dari BSI ke Dompet utama'))->toContain('Transfer Berhasil');
    expect(trfBalance('Dompet Utama'))->toBe(1_500_000);
    expect(trfBalance('BSI'))->toBe(1_500_000);
});
