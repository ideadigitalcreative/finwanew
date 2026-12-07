<?php

/**
 * Dua salah baca nominal dari satu pelanggan (5–6 Des 2026):
 *  - "Beli handle pintu 2 88000" tercatat Rp 2.880: pola ribuan-berspasi ("75 000")
 *    mencocokkan "2 880" di dalam "2 88000".
 *  - "Tambah saldo 5000000" dibalas "Nominal tidak terdeteksi": tanpa nama dompet,
 *    angkanya dianggap nama dompet. Sekarang masuk ke dompet bawaan.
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

function qtySend(string $text): string
{
    $GLOBALS['qty_replies'] = [];
    $message = Message::create([
        'tenant_id' => test()->tenant->id, 'channel_id' => test()->channel->id, 'channel' => 'whatsapp',
        'channel_account' => '628999000555', 'sender_id' => '6281800000055',
        'message_id' => 'qty-'.uniqid('', true), 'type' => 'text', 'content' => $text, 'timestamp' => time(),
    ]);
    (new ProcessIncomingMessage($message))->handle();

    return implode("\n---\n", $GLOBALS['qty_replies']);
}

beforeEach(function () {
    Cache::flush();
    config(['services.finwa_ai.enabled' => false, 'finwa_reply_edit.enabled' => false, 'finwa_push.enabled' => false]);
    Http::fake(['*' => Http::response(['error' => 'offline'], 500)]);
    $mock = $this->mock(WhatsAppService::class);
    $mock->shouldIgnoreMissing();
    $mock->shouldReceive('sendMessage')->andReturnUsing(function ($s, $to, $text) {
        $GLOBALS['qty_replies'][] = $text;

        return ['success' => true, 'data' => ['messageId' => 'wa-'.count($GLOBALS['qty_replies'])]];
    });

    $this->tenant = Tenant::create(['name' => 'QtyAmount', 'slug' => 'qty-amount', 'is_active' => true]);
    $this->channel = Channel::create([
        'tenant_id' => $this->tenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000555',
        'name' => 'QtyAmount', 'config' => ['session_id' => 'wa_qty'], 'is_active' => true,
    ]);
    User::create([
        'name' => 'QtyAmount', 'email' => 'qty@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => '6281800000055', 'tenant_id' => $this->tenant->id,
    ]);
    (new CategoryManagerService)->createCategoriesForTenant($this->tenant->id);
    Balance::create([
        'tenant_id' => $this->tenant->id, 'account_name' => 'Dompet Utama', 'account_type' => 'cash',
        'currency' => 'IDR', 'balance' => 1_000_000, 'balance_date' => now()->toDateString(),
        'is_active' => true, 'is_default' => true,
    ]);
});

it('membaca harga, bukan gabungan jumlah + harga', function (string $text, int $expected) {
    qtySend($text);

    expect((int) Transaction::where('tenant_id', $this->tenant->id)->latest('id')->value('amount'))->toBe($expected);
})->with([
    ['Beli handle pintu 2 88000', 88000],
    ['beli baut 3 15000', 15000],
    ['beli makan 75 000', 75000],
    ['bayar sewa 1 500 000', 1500000],
]);

it('top up tanpa nama dompet masuk ke dompet bawaan', function (string $text, int $amount) {
    $reply = qtySend($text);

    expect($reply)->not->toContain('Nominal tidak terdeteksi');
    expect((int) Balance::where('tenant_id', $this->tenant->id)->where('account_name', 'Dompet Utama')->value('balance'))
        ->toBe(1_000_000 + $amount);
    expect(Balance::where('tenant_id', $this->tenant->id)->count())->toBe(1);
})->with([
    ['Tambah saldo 5000000', 5_000_000],
    ['Isi saldo 5000000', 5_000_000],
    ['top up saldo 500.000', 500_000],
    ['isi saldo 2jt', 2_000_000],
]);

it('"tambah saldo BCA" tanpa nominal tetap diminta nominalnya', function () {
    expect(qtySend('tambah saldo BCA'))->toContain('Nominal tidak terdeteksi');
});
