<?php

/**
 * Pelanggan yang langganannya habis dan mengirim pesan lewat ID perangkat WhatsApp (LID)
 * dulu dibalas "Anda belum terdaftar": cabang langganan-habis hanya mencari pengirim di
 * tabel nomor telepon, tidak di pemetaan LID. Seharusnya dibalas pesan perpanjangan.
 */

use App\Models\Channel;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLidMapping;
use App\Models\UserWhatsAppNumber;
use App\Services\WhatsAppWebhookService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const EXP_LID = '243155000000941';
const EXP_PHONE = '6281700000077';

function expiredIncoming(string $body, string $lid): array
{
    return app(WhatsAppWebhookService::class)->processIncomingMessage([
        'id' => 'exp-'.uniqid(),
        'from' => $lid,
        'originalFrom' => $lid.'@lid',
        'body' => $body,
        'type' => 'chat',
        'timestamp' => time(),
    ], test()->sessionId);
}

/** Teks semua balasan yang dikirim ke gateway. */
function expiredReplies(): string
{
    return collect(Http::recorded())
        ->map(fn ($pair) => json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE))
        ->implode("\n");
}

beforeEach(function () {
    Cache::flush();
    Queue::fake();
    config(['services.finwa_ai.enabled' => false, 'finwa_push.enabled' => false]);
    Http::fake(['*' => Http::response(['success' => true, 'data' => ['messageId' => 'out-1']], 200)]);

    $botTenant = Tenant::create(['name' => 'Bot', 'slug' => 'bot', 'is_active' => true]);
    Channel::create([
        'tenant_id' => $botTenant->id, 'type' => 'whatsapp', 'channel_account' => '628999000666',
        'name' => 'FinWa', 'config' => ['session_id' => "wa_{$botTenant->id}_628999000666"], 'is_active' => true,
    ]);
    $this->sessionId = "wa_{$botTenant->id}_628999000666";

    $this->tenant = Tenant::create(['name' => 'Habis', 'slug' => 'habis', 'is_active' => true]);
    $this->user = User::create([
        'name' => 'Habis', 'email' => 'habis@example.com', 'password' => bcrypt('x'),
        'whatsapp_number' => EXP_PHONE, 'tenant_id' => $this->tenant->id,
    ]);
    UserWhatsAppNumber::create([
        'user_id' => $this->user->id, 'tenant_id' => $this->tenant->id, 'whatsapp_number' => EXP_PHONE,
        'name' => 'Utama', 'is_primary' => true, 'is_active' => true,
    ]);
    UserLidMapping::linkLidToUser(EXP_LID, $this->user->id, $this->tenant->id, EXP_PHONE);
    Subscription::create([
        'tenant_id' => $this->tenant->id, 'plan' => 'growth', 'duration_months' => 3, 'price' => 0,
        'status' => 'active', 'starts_at' => now()->subMonths(3), 'ends_at' => now()->subDay(),
    ]);
});

it('pengirim LID yang langganannya habis dibalas pesan perpanjangan, bukan "belum terdaftar"', function () {
    $result = expiredIncoming("Pengeluaran\nKfc 43500", EXP_LID);

    expect($result['handled'] ?? null)->not->toBe('unregistered_fallback');
    expect(expiredReplies())->toContain('langganan Anda telah berakhir')
        ->and(expiredReplies())->not->toContain('belum terdaftar');
});

it('LID yang benar-benar tidak dikenal tetap diarahkan menghubungkan/daftar', function () {
    expiredIncoming('halo', '999888000000777');

    expect(expiredReplies())->toContain('belum terhubung')
        ->and(expiredReplies())->not->toContain('langganan Anda telah berakhir');
});
