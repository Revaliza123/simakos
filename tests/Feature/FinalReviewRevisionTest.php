<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\Room;
use App\Models\RoomTransfer;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisi hasil sidang UAS (masukan Pak Hery & Pak Arnold):
 * siklus bayar vs durasi/sisa kontrak, booking ke depan (Dipesan), pindah kamar, penyesuaian denda,
 * bukti bayar yang jelas pemiliknya, lupa password, dan label durasi sewa.
 */
class FinalReviewRevisionTest extends TestCase
{
    use RefreshDatabase;

    private BillingService $billing;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-05 09:00:00');
        config(['billing.due_day' => 10, 'billing.late_fee_per_day' => 10000, 'billing.late_fee_max_percent' => 20]);
        Storage::fake('public');
        $this->billing = app(BillingService::class);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function room(string $number, string $status = 'available', float $price = 1000000): Room
    {
        return Room::create(['room_number' => $number, 'price' => $price, 'status' => $status]);
    }

    private function rental(string $room, int $cycle = 1, string $start = '2026-09-01', ?string $end = null, float $price = 1000000): Rental
    {
        $room = $this->room($room, 'occupied', $price);
        $user = User::factory()->create(['role' => 'tenant']);

        return Rental::create(['user_id' => $user->id, 'room_id' => $room->id, 'start_date' => $start, 'end_date' => $end, 'billing_cycle' => $cycle, 'status' => 'active']);
    }

    private function checkInPayload(Room $room, array $overrides = []): array
    {
        return [
            'name' => 'Alya Putri', 'email' => 'alya'.uniqid().'@example.com',
            'password' => 'password-aman', 'password_confirmation' => 'password-aman',
            'room_id' => $room->id, 'start_date' => '2026-11-05',
            ...$overrides,
        ];
    }

    /* ---------- 1. Siklus bayar tidak boleh melebihi durasi sewa (Pak Hery 31:00, Pak Arnold 54:06) ---------- */

    public function test_billing_cycle_cannot_exceed_duration_on_check_in(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('tenants.store'), $this->checkInPayload($this->room('A1'), ['duration_months' => 3, 'billing_cycle' => 6]))
            ->assertSessionHasErrors(['billing_cycle' => 'Siklus bayar tidak boleh melebihi durasi sewa (3 bulan).']);

        $this->post(route('tenants.store'), $this->checkInPayload($this->room('A2'), ['billing_cycle' => 3]))
            ->assertSessionHasErrors('billing_cycle');

        $this->post(route('tenants.store'), $this->checkInPayload($this->room('A3'), ['duration_months' => 6, 'billing_cycle' => 6]))
            ->assertSessionHasNoErrors();
        $this->assertSame(6, Rental::sole()->billing_cycle);
        $this->assertSame(6, Rental::sole()->contractMonths());
    }

    public function test_check_in_form_orders_duration_before_cycle_and_shows_price_summary(): void
    {
        $this->room('A1', price: 1450000);

        $html = $this->actingAs($this->admin)->get(route('tenants.create'))->assertOk()
            ->assertSee('Rincian biaya sewa')
            ->assertSee('data-price="1450000"', false)
            ->getContent();

        $this->assertLessThan(strpos($html, '2. Siklus bayar sewa'), strpos($html, '1. Durasi sewa'));
    }

    /* ---------- 2. Bayar maksimal sisa kontrak (Pak Hery 43:57 – 49:03) ---------- */

    public function test_tenant_cannot_pay_more_months_than_remaining_contract(): void
    {
        // Kontrak berakhir Maret 2027; tagihan November terbit → sisa Nov–Mar = 5 bulan.
        $rental = $this->rental('B1', start: '2026-06-01', end: '2027-03-31');
        $this->billing->generateForMonth();

        $this->assertSame(5, $this->billing->remainingContractMonths($rental));
        $this->assertSame([1, 2, 3, 5], $this->billing->monthOptionsFor($rental));

        $this->actingAs($rental->user)->get(route('tenant.bills'))->assertOk()
            ->assertSee('5 bulan (lunasi sisa kontrak)')
            ->assertDontSee('<option value="6">', false);

        $this->post(route('tenant.payments.store'), ['total_months_paid' => 6, 'sender_name' => 'Alya', 'proof_image' => UploadedFile::fake()->image('a.jpg')])
            ->assertSessionHasErrors('total_months_paid');

        $this->post(route('tenant.payments.store'), ['total_months_paid' => 5, 'sender_name' => 'Alya', 'proof_image' => UploadedFile::fake()->image('a.jpg')])
            ->assertSessionHasNoErrors();
        $this->assertEquals(5000000, Payment::sole()->amount);
    }

    public function test_admin_cannot_change_cycle_beyond_remaining_contract(): void
    {
        $rental = $this->rental('B2', start: '2026-06-01', end: '2027-03-31');
        $this->billing->generateForMonth();

        $this->actingAs($this->admin);
        $this->patch(route('rentals.billing-cycle', $rental), ['billing_cycle' => 6])->assertSessionHasErrors('billing_cycle');
        $this->patch(route('rentals.billing-cycle', $rental), ['billing_cycle' => 3])->assertSessionHasNoErrors();

        // Kontrak tanpa tanggal akhir hanya bulanan.
        $open = $this->rental('B3');
        $this->patch(route('rentals.billing-cycle', $open), ['billing_cycle' => 3])->assertSessionHasErrors('billing_cycle');
    }

    /* ---------- 3. Tanggal mulai & booking ke depan (Pak Hery 35:06 – 38:40) ---------- */

    public function test_start_date_cannot_be_in_the_past(): void
    {
        $this->actingAs($this->admin)
            ->post(route('tenants.store'), $this->checkInPayload($this->room('C1'), ['start_date' => '2026-11-04']))
            ->assertSessionHasErrors(['start_date' => 'Tanggal mulai sewa tidak boleh sebelum hari ini.']);
    }

    public function test_future_booking_locks_room_as_reserved_and_can_be_cancelled(): void
    {
        $room = $this->room('C2');
        $this->actingAs($this->admin)
            ->post(route('tenants.store'), $this->checkInPayload($room, ['start_date' => '2026-11-12', 'duration_months' => 3]))
            ->assertSessionHasNoErrors();

        $rental = Rental::sole();
        $room->refresh()->load('activeRental');
        $this->assertTrue($rental->isUpcoming());
        $this->assertSame('occupied', $room->status);
        $this->assertSame('Dipesan', $room->statusLabel());
        $this->assertSame('Belum mulai', $rental->durationLabel());

        // Kamar tidak muncul di pilihan check-in penghuni lain.
        $this->get(route('rentals.create'))->assertOk()->assertDontSee('Kamar C2 ·');
        $this->get(route('rooms'))->assertOk()->assertSee('Dipesan');
        $this->get(route('rooms.show', $room))->assertOk()->assertSee('Batalkan Booking');

        // Batalkan booking → kontrak dibatalkan, kamar tersedia lagi, tagihan booking yang belum dibayar dihapus.
        $this->assertSame(1, Invoice::count());
        $this->patch(route('rentals.checkout', $rental))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $rental->fresh()->status);
        $this->assertSame('available', $room->fresh()->status);
        $this->assertSame(0, Invoice::count());

        // Setelah tanggal mulai tiba, status tampil Terisi.
        $room2 = $this->room('C3');
        $this->post(route('tenants.store'), $this->checkInPayload($room2, ['start_date' => '2026-11-12']))->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-11-12 08:00:00');
        $this->assertSame('Terisi', $room2->fresh()->statusLabel());
    }

    /* ---------- 4. Kasus khusus oleh admin: pindah kamar & denda (Pak Hery 41:19, 46:05 – 47:41) ---------- */

    public function test_admin_can_move_tenant_to_another_room(): void
    {
        $rental = $this->rental('D1', price: 1000000);
        $target = $this->room('D2', price: 1200000);
        $occupied = $this->room('D3', 'occupied');

        $this->actingAs($this->admin);
        $this->patch(route('rentals.transfer', $rental), ['to_room_id' => $occupied->id, 'reason' => 'Atap bocor', 'old_room_status' => 'maintenance'])
            ->assertSessionHasErrors('to_room_id');
        $this->patch(route('rentals.transfer', $rental), ['to_room_id' => $target->id, 'old_room_status' => 'maintenance'])
            ->assertSessionHasErrors('reason');

        $this->patch(route('rentals.transfer', $rental), ['to_room_id' => $target->id, 'reason' => 'Atap bocor, perbaikan 2 minggu', 'old_room_status' => 'maintenance'])
            ->assertRedirect(route('rooms.show', $target));

        $this->assertSame($target->id, $rental->fresh()->room_id);
        $this->assertSame('maintenance', Room::where('room_number', 'D1')->value('status'));
        $this->assertSame('occupied', $target->fresh()->status);
        $this->assertDatabaseHas('room_transfers', ['rental_id' => $rental->id, 'to_room_id' => $target->id, 'created_by' => $this->admin->id]);

        // Tagihan berikutnya memakai tarif kamar baru, riwayat tampil di kedua kamar.
        $this->billing->generateForMonth(Carbon::parse('2026-12-01'));
        $this->assertEquals(1200000, Invoice::forMonth(Carbon::parse('2026-12-01'))->value('amount'));
        $this->get(route('rooms.show', $target))->assertOk()->assertSee('Riwayat Pindah Kamar')->assertSee('Atap bocor');
        $this->get(route('rooms.show', Room::where('room_number', 'D1')->first()))->assertOk()->assertSee('Riwayat Pindah Kamar');
        $this->assertSame(1, RoomTransfer::count());
    }

    public function test_admin_can_waive_late_fee_with_reason(): void
    {
        $rental = $this->rental('E1', start: '2026-10-01');
        $this->billing->generateForMonth(Carbon::parse('2026-10-01'));
        $this->billing->refreshOverdue();
        $invoice = Invoice::sole();
        $this->assertEquals(200000, $invoice->late_fee); // dibatasi 20% dari 1 juta

        $this->actingAs($this->admin);
        $this->patch(route('billing.invoices.late-fee', $invoice), ['late_fee' => 0])->assertSessionHasErrors('late_fee_note');
        $this->patch(route('billing.invoices.late-fee', $invoice), ['late_fee' => 500000, 'late_fee_note' => 'Tidak valid'])->assertSessionHasErrors('late_fee');
        $this->patch(route('billing.invoices.late-fee', $invoice), ['late_fee' => 0, 'late_fee_note' => 'Transfer tertunda gangguan bank'])->assertSessionHasNoErrors();

        // Denda yang disesuaikan tidak dihitung ulang otomatis, termasuk saat pembayaran disetujui.
        Carbon::setTestNow('2026-11-20');
        $this->billing->refreshOverdue();
        $this->assertEquals(0, $invoice->fresh()->late_fee);

        $payment = $this->billing->recordPayment(['rental_id' => $rental->id, 'invoice_id' => $invoice->id, 'amount' => 1000000, 'total_months_paid' => 1, 'payment_date' => '2026-11-20']);
        $this->billing->approvePayment($payment);
        $this->assertEquals(0, $invoice->fresh()->late_fee);
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->get(route('billing', ['month' => '2026-10']))->assertOk()->assertSee('Disesuaikan admin');
    }

    /* ---------- 5. Bukti bayar jelas milik siapa (Pak Hery 50:01 – 50:22) ---------- */

    public function test_payment_requires_sender_and_same_proof_cannot_be_reused(): void
    {
        $first = $this->rental('F1');
        $second = $this->rental('F2');
        $this->billing->generateForMonth();
        $proof = UploadedFile::fake()->createWithContent('bukti.jpg', 'isi-bukti-transfer-yang-sama');

        $this->actingAs($first->user)->post(route('tenant.payments.store'), ['total_months_paid' => 1, 'proof_image' => UploadedFile::fake()->image('x.jpg')])
            ->assertSessionHasErrors(['sender_name' => 'Nama pemilik rekening pengirim wajib diisi.']);

        $this->post(route('tenant.payments.store'), ['total_months_paid' => 1, 'sender_name' => 'Budi Santoso', 'sender_bank' => 'BCA', 'proof_image' => $proof])
            ->assertSessionHasNoErrors();
        $payment = Payment::sole();
        $this->assertSame('Budi Santoso', $payment->sender_name);
        $this->assertSame('BCA', $payment->sender_bank);
        $this->assertSame(sprintf('PAY-%06d', $payment->id), $payment->reference());

        // Penghuni lain mengirim file bukti yang sama persis → ditolak.
        $copy = UploadedFile::fake()->createWithContent('bukti-sama.jpg', 'isi-bukti-transfer-yang-sama');
        $this->actingAs($second->user)->post(route('tenant.payments.store'), ['total_months_paid' => 1, 'sender_name' => 'Citra', 'proof_image' => $copy])
            ->assertSessionHasErrors('proof_image');
        $this->assertSame(1, Payment::count());

        $this->actingAs($this->admin)->get(route('billing'))->assertOk()
            ->assertSee($payment->reference())
            ->assertSee('Pengirim: Budi Santoso (BCA)');
    }

    /* ---------- 6. Lupa password (Pak Hery 51:01) ---------- */

    public function test_user_can_reset_forgotten_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'tenant', 'email' => 'alya@simakos.test']);

        $this->get(route('login'))->assertOk()->assertSee('Lupa password?');
        $this->get(route('password.request'))->assertOk()->assertSee('Kirim Link Reset');

        $this->post(route('password.email'), ['email' => 'alya@simakos.test'])->assertSessionHas('status');
        // Email tak terdaftar mendapat pesan yang sama (tidak membocorkan daftar email).
        $this->post(route('password.email'), ['email' => 'tidak-ada@simakos.test'])->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token, $user) {
            $token = $notification->token;
            $mail = $notification->toMail($user);

            return $mail->subject === 'Atur Ulang Password SIMAKOS';
        });

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))->assertOk()->assertSee('Buat password baru');

        $this->post(route('password.update'), ['token' => 'salah', 'email' => $user->email, 'password' => 'password-baru-1', 'password_confirmation' => 'password-baru-1'])
            ->assertSessionHasErrors('email');

        $this->post(route('password.update'), ['token' => $token, 'email' => $user->email, 'password' => 'password-baru-1', 'password_confirmation' => 'password-baru-1'])
            ->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('password-baru-1', $user->fresh()->password));
    }

    /* ---------- 7. Label durasi tidak membingungkan (Pak Arnold 53:04 – 55:24) ---------- */

    public function test_duration_labels_are_inclusive_and_distinguish_contract_from_stay(): void
    {
        $done = $this->rental('G1', start: '2026-04-01', end: '2026-11-30');
        $done->update(['status' => 'completed']);
        $this->assertSame('8 bulan', $done->fresh()->durationLabel());

        $active = $this->rental('G2', start: '2026-06-01', end: '2027-05-31');
        $this->assertSame('5 bulan 5 hari (berjalan)', $active->durationLabel());
        $this->assertSame('Kontrak 12 bulan', $active->contractLabel());
        $this->assertSame('Bulanan (tanpa batas)', $this->rental('G3')->contractLabel());

        $this->actingAs($this->admin)->get(route('rooms.show', $active->room))->assertOk()
            ->assertSee('Durasi kontrak')
            ->assertSee('Sudah menempati')
            ->assertSee('Kontrak 12 bulan');
    }
}
