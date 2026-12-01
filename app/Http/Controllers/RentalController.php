<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use App\Models\Room;
use App\Models\RoomTransfer;
use App\Models\User;
use App\Services\BillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * UC-03 Kelola Penyewaan Kamar (FR-03, BR-02).
 * Check-in mengunci status kamar menjadi Occupied, check-out mengembalikannya ke Available,
 * dan seluruh riwayat penyewaan tetap tersimpan di tabel rentals.
 * Check-in dengan tanggal mulai ke depan = booking: kamar langsung dikunci dan tampil "Dipesan".
 */
class RentalController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): View
    {
        $status = $request->query('status');

        $rentals = Rental::with(['user', 'room.roomType'])
            ->when(in_array($status, ['active', 'completed', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->orderByRaw("case when status = 'active' then 0 else 1 end")
            ->latest('start_date')
            ->get();

        return view('dashboard.rentals', [
            ...$this->sharedData('rentals'),
            'rentals' => $rentals,
            'status' => $status,
            'counts' => Rental::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /** Check-in untuk penghuni yang sudah memiliki akun. */
    public function create(Request $request): View
    {
        return view('dashboard.forms.rental', [
            ...$this->sharedData('rentals'),
            'tenants' => User::where('role', 'tenant')
                ->whereDoesntHave('rentals', fn ($q) => $q->where('status', 'active'))
                ->orderBy('name')
                ->get(),
            'rooms' => $this->availableRooms(),
            'selectedRoom' => $request->integer('room') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            ...$this->rentalRules(),
        ], $this->rentalMessages());

        abort_unless(User::whereKey($validated['user_id'])->where('role', 'tenant')->exists(), 422, 'Akun yang dipilih bukan penghuni.');

        $rental = $this->checkIn(fn () => (int) $validated['user_id'], $validated);

        return redirect()->route('rentals.index')->with('status', $rental->isUpcoming()
            ? "Booking tersimpan. Kamar {$rental->room->room_number} dikunci (Dipesan) dan mulai ditempati {$rental->start_date->translatedFormat('d M Y')}."
            : "Check-in berhasil. Kamar {$rental->room->room_number} kini berstatus Terisi.");
    }

    /** Daftarkan akun penghuni baru sekaligus check-in (BPMN-TOBE-02 langkah 2). */
    public function createTenant(Request $request): View
    {
        return view('dashboard.forms.tenant', [
            ...$this->sharedData('rentals'),
            'rooms' => $this->availableRooms(),
            'selectedRoom' => $request->integer('room') ?: null,
        ]);
    }

    public function storeTenant(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone_number' => ['nullable', 'string', 'max:20'],
            'emergency_contact' => ['nullable', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            ...$this->rentalRules(),
        ], $this->rentalMessages());

        $rental = $this->checkIn(fn () => User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone_number' => $validated['phone_number'] ?? null,
            'emergency_contact' => $validated['emergency_contact'] ?? null,
            'password' => $validated['password'],
            'role' => 'tenant',
        ])->id, $validated);

        return redirect()->route('rentals.index')->with('status', $rental->isUpcoming()
            ? "Penghuni {$validated['name']} terdaftar. Kamar {$rental->room->room_number} dipesan mulai {$rental->start_date->translatedFormat('d M Y')}."
            : "Penghuni {$validated['name']} terdaftar dan menempati Kamar {$rental->room->room_number}.");
    }

    public function checkout(Request $request, Rental $rental): RedirectResponse
    {
        if ($rental->status !== 'active') {
            return back()->withErrors(['rental' => 'Kontrak sewa ini sudah tidak aktif.']);
        }

        // Booking yang belum mulai ditempati dibatalkan, bukan di-check-out.
        if ($rental->isUpcoming()) {
            DB::transaction(function () use ($rental): void {
                $rental->update(['status' => 'cancelled']);
                // Tagihan booking yang belum dibayar ikut dibatalkan; tagihan yang sudah dibayar/menunggu validasi tetap tercatat.
                $rental->invoices()->whereIn('status', ['unpaid', 'overdue'])->whereDoesntHave('payments')->delete();
                $rental->room()->update(['status' => 'available']);
            });

            return back()->with('status', "Booking {$rental->user?->name} dibatalkan. Kamar {$rental->room->room_number} kembali Tersedia.");
        }

        $validated = $request->validate([
            'checkout_date' => ['nullable', 'date', 'after_or_equal:'.$rental->start_date->toDateString()],
        ]);

        DB::transaction(function () use ($rental, $validated): void {
            $rental->update([
                'status' => 'completed',
                'end_date' => $validated['checkout_date'] ?? now()->toDateString(),
            ]);

            // Kamar otomatis kembali Tersedia setelah penghuni check-out (FR-03).
            $rental->room()->update(['status' => 'available']);
        });

        return back()->with('status', "Check-out berhasil. Kamar {$rental->room->room_number} kembali Tersedia.");
    }

    /**
     * Ubah siklus bayar kontrak aktif. Berlaku untuk tagihan yang diterbitkan berikutnya;
     * tagihan yang sudah terbit tidak diubah.
     */
    public function updateBillingCycle(Request $request, Rental $rental): RedirectResponse
    {
        abort_unless($rental->status === 'active', 422, 'Kontrak sudah tidak aktif.');

        // Siklus bayar tidak boleh melebihi sisa masa kontrak (mis. sisa 5 bulan tidak bisa per 6 bulan).
        $allowed = $this->billing->cycleOptionsFor($rental);
        $validated = $request->validate(
            ['billing_cycle' => ['required', Rule::in(array_keys($allowed))]],
            ['billing_cycle.in' => $rental->end_date
                ? 'Siklus bayar melebihi sisa masa kontrak. Pilihan yang tersedia: '.implode(', ', $allowed).'.'
                : 'Kontrak tanpa tanggal akhir hanya dapat dibayar bulanan. Tetapkan durasi kontrak terlebih dahulu.'],
        );
        $rental->update($validated);

        return back()->with('status', "Siklus bayar {$rental->user?->name} diubah menjadi {$rental->billingCycleLabel()}. Berlaku untuk tagihan berikutnya.");
    }

    /**
     * Pindah kamar di tengah masa sewa (mis. kamar lama bocor/AC rusak). SOP umum memang tidak mengizinkan,
     * tetapi admin tetap harus bisa menangani kasus khusus ini tanpa mengakali data.
     * Kontrak, tagihan, dan riwayat pembayaran tetap melekat pada penghuni; tagihan berikutnya memakai tarif kamar baru.
     */
    public function transferRoom(Request $request, Rental $rental): RedirectResponse
    {
        abort_unless($rental->status === 'active', 422, 'Kontrak sudah tidak aktif.');

        $validated = $request->validate([
            'to_room_id' => ['required', 'exists:rooms,id', Rule::notIn([$rental->room_id])],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'old_room_status' => ['required', Rule::in(['available', 'maintenance'])],
        ], [
            'to_room_id.required' => 'Pilih kamar tujuan.',
            'to_room_id.not_in' => 'Kamar tujuan harus berbeda dari kamar saat ini.',
            'reason.required' => 'Alasan pindah kamar wajib diisi.',
            'reason.min' => 'Alasan pindah kamar minimal 5 karakter.',
        ]);

        $from = $rental->room;

        $to = DB::transaction(function () use ($rental, $validated, $request): Room {
            $to = Room::whereKey($validated['to_room_id'])->lockForUpdate()->first();

            if ($to->status !== 'available' || $to->rentals()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['to_room_id' => 'Kamar tujuan sudah terisi atau sedang tidak tersedia.']);
            }

            RoomTransfer::create([
                'rental_id' => $rental->id,
                'from_room_id' => $rental->room_id,
                'to_room_id' => $to->id,
                'transfer_date' => now()->toDateString(),
                'reason' => $validated['reason'],
                'created_by' => $request->user()->id,
            ]);

            Room::whereKey($rental->room_id)->update(['status' => $validated['old_room_status']]);
            $rental->update(['room_id' => $to->id]);
            $to->update(['status' => 'occupied']);

            return $to;
        });

        return redirect()->route('rooms.show', $to)->with('status',
            "{$rental->user?->name} dipindahkan dari Kamar {$from->room_number} ke Kamar {$to->room_number}. Kamar {$from->room_number} kini berstatus ".Room::STATUS_LABELS[$validated['old_room_status']].'.');
    }

    private function rentalRules(): array
    {
        return [
            'room_id' => ['required', 'exists:rooms,id'],
            // Tanggal mulai tidak boleh mundur; tanggal ke depan = booking (kamar dikunci sejak sekarang).
            'start_date' => ['required', 'date', 'after_or_equal:today'],
            'duration_months' => ['nullable', 'integer', Rule::in(Rental::DURATIONS)],
            'billing_cycle' => [
                'nullable',
                Rule::in(array_keys(Rental::BILLING_CYCLES)),
                // Pilih durasi dulu (cakupan besar), baru siklus bayar yang sesuai: siklus tidak boleh melebihi durasi.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $duration = request()->integer('duration_months') ?: null;
                    if ($value && ! array_key_exists((int) $value, Rental::cyclesFor($duration))) {
                        $fail($duration
                            ? "Siklus bayar tidak boleh melebihi durasi sewa ({$duration} bulan)."
                            : 'Sewa tanpa durasi hanya dapat dibayar bulanan. Pilih durasi sewa untuk siklus 3/6/12 bulan.');
                    }
                },
            ],
        ];
    }

    private function rentalMessages(): array
    {
        return [
            'start_date.after_or_equal' => 'Tanggal mulai sewa tidak boleh sebelum hari ini.',
            'duration_months.in' => 'Durasi sewa tidak valid.',
        ];
    }

    private function availableRooms()
    {
        // UC-03 alternate flow 1a: kamar Occupied tidak ditampilkan pada daftar pilihan.
        return Room::with('roomType')->where('status', 'available')->orderBy('room_number')->get();
    }

    /**
     * Simpan transaksi sewa dan kunci kamar dalam satu transaksi database.
     * Validasi ulang di sisi server mencegah double-booking meskipun request dimanipulasi.
     *
     * @param  callable(): int  $resolveUserId
     */
    private function checkIn(callable $resolveUserId, array $data): Rental
    {
        $rental = DB::transaction(function () use ($resolveUserId, $data): Rental {
            $room = Room::whereKey($data['room_id'])->lockForUpdate()->first();

            if (! $room || $room->status !== 'available' || $room->rentals()->where('status', 'active')->exists()) {
                throw ValidationException::withMessages([
                    'room_id' => 'Kamar sudah terisi atau sedang tidak tersedia. Silakan pilih kamar lain.',
                ]);
            }

            $userId = $resolveUserId();

            if (Rental::where('user_id', $userId)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages([
                    'user_id' => 'Penghuni ini masih memiliki kontrak sewa aktif. Lakukan check-out terlebih dahulu.',
                ]);
            }

            $start = Carbon::parse($data['start_date'])->startOfDay();
            $months = (int) ($data['duration_months'] ?? 0);

            $rental = Rental::create([
                'user_id' => $userId,
                'room_id' => $room->id,
                'start_date' => $start->toDateString(),
                'end_date' => $months > 0 ? $start->copy()->addMonthsNoOverflow($months)->subDay()->toDateString() : null,
                'billing_cycle' => (int) ($data['billing_cycle'] ?? 1),
                'status' => 'active',
            ]);

            $room->update(['status' => 'occupied']);

            return $rental->setRelation('room', $room);
        });

        // Langsung terbitkan tagihan bulan berjalan untuk kontrak baru.
        $this->billing->generateForMonth();

        return $rental;
    }
}
