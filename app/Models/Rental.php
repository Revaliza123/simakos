<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Rental extends Model
{
    use HasFactory;

    public const STATUS_LABELS = [
        'active' => 'Aktif',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan',
    ];

    /** Pilihan siklus bayar sewa (bulan per tagihan). */
    public const BILLING_CYCLES = [
        1 => 'Bulanan',
        3 => 'Per 3 bulan',
        6 => 'Per 6 bulan',
        12 => 'Per 12 bulan (tahunan)',
    ];

    /** Pilihan durasi kontrak (bulan) pada form check-in. */
    public const DURATIONS = [1, 3, 6, 12, 24];

    protected $fillable = ['user_id', 'room_id', 'start_date', 'end_date', 'billing_cycle', 'status'];

    /**
     * Siklus bayar yang boleh dipilih untuk sejumlah bulan sewa: siklus tidak boleh melebihi lamanya
     * sewa, supaya penghuni tidak membayar (atau ditagih) untuk bulan setelah ia keluar.
     * Kontrak tanpa durasi (null) hanya boleh bulanan.
     *
     * @return array<int, string>
     */
    public static function cyclesFor(?int $months): array
    {
        if (! $months || $months < 1) {
            return [1 => self::BILLING_CYCLES[1]];
        }

        return array_filter(self::BILLING_CYCLES, fn (string $label, int $cycle) => $cycle <= $months, ARRAY_FILTER_USE_BOTH);
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'billing_cycle' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function complaints(): HasMany
    {
        return $this->hasMany(Complaint::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(RoomTransfer::class)->latest('transfer_date')->latest('id');
    }

    public function billingCycleLabel(): string
    {
        return self::BILLING_CYCLES[(int) $this->billing_cycle] ?? 'Per '.$this->billing_cycle.' bulan';
    }

    /** Booking untuk tanggal ke depan: kamar sudah dikunci, tetapi penghuni belum mulai menempati. */
    public function isUpcoming(?CarbonInterface $at = null): bool
    {
        return $this->status === 'active'
            && $this->start_date->greaterThan(Carbon::parse($at ?? now())->startOfDay());
    }

    public function statusLabel(): string
    {
        if ($this->isUpcoming()) {
            return 'Dipesan';
        }

        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    /** Durasi kontrak dalam bulan (null bila tanpa tanggal akhir), contoh 12 untuk 1 Jan – 31 Des. */
    public function contractMonths(): ?int
    {
        if (! $this->end_date) {
            return null;
        }

        $diff = $this->start_date->copy()->startOfDay()->diff($this->end_date->copy()->addDay()->startOfDay());

        return max(1, $diff->y * 12 + $diff->m + ($diff->d > 0 ? 1 : 0));
    }

    /** Contoh: "Kontrak 12 bulan" atau "Bulanan (tanpa batas)". */
    public function contractLabel(): string
    {
        $months = $this->contractMonths();

        return $months ? 'Kontrak '.$months.' bulan' : 'Bulanan (tanpa batas)';
    }

    /** Contoh: "01 Sep 2026 – 31 Agu 2027" atau "01 Sep 2026 – Tidak ditentukan". */
    public function periodLabel(): string
    {
        return $this->start_date->translatedFormat('d M Y').' – '.$this->endLabel();
    }

    public function endLabel(): string
    {
        if ($this->end_date) {
            return $this->end_date->translatedFormat('d M Y');
        }

        return 'Tidak ditentukan';
    }

    /** Sisa hari kontrak aktif; null bila kontrak bulanan tanpa tanggal akhir, negatif bila sudah lewat. */
    public function remainingDays(?CarbonInterface $at = null): ?int
    {
        if (! $this->end_date || $this->status !== 'active') {
            return null;
        }

        return (int) Carbon::parse($at ?? now())->startOfDay()->diffInDays($this->end_date, false);
    }

    public function remainingLabel(): ?string
    {
        if ($this->isUpcoming()) {
            return 'Mulai '.$this->start_date->translatedFormat('d M Y').' ('.(int) now()->startOfDay()->diffInDays($this->start_date).' hari lagi)';
        }

        $days = $this->remainingDays();

        return match (true) {
            $days === null => null,
            $days < 0 => 'Lewat '.abs($days).' hari dari tanggal akhir',
            $days === 0 => 'Berakhir hari ini',
            default => 'Sisa '.$days.' hari',
        };
    }

    /**
     * Lama penghuni sudah menempati kamar, dihitung inklusif (1 Apr – 30 Nov = "8 bulan", bukan "7 bulan 30 hari").
     * Untuk kontrak aktif dihitung sampai hari ini, dan diberi kata "berjalan" agar tidak tertukar dengan durasi kontrak.
     */
    public function durationLabel(): string
    {
        if ($this->status === 'cancelled') {
            return 'Dibatalkan';
        }

        if ($this->isUpcoming()) {
            return 'Belum mulai';
        }

        $active = $this->status === 'active';
        $end = $active
            ? ($this->end_date && $this->end_date->isPast() ? $this->end_date : now())
            : ($this->end_date ?? $this->updated_at ?? now());

        $diff = $this->start_date->copy()->startOfDay()->diff(Carbon::parse($end)->startOfDay()->addDay());
        $parts = array_filter([
            $diff->y ? $diff->y.' tahun' : null,
            $diff->m ? $diff->m.' bulan' : null,
            $diff->d ? $diff->d.' hari' : null,
        ]);
        $label = $parts ? implode(' ', $parts) : '1 hari';

        return $active ? $label.' (berjalan)' : $label;
    }

    /** Bulan terakhir yang sudah lunas (dari tabel invoices). */
    public function paidThrough(): ?CarbonInterface
    {
        $last = $this->invoices()->rent()->where('status', 'paid')->orderByDesc('billing_month')->first();

        return $last?->coversUntil()->endOfMonth();
    }
}
