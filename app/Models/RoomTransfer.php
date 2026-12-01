<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Riwayat pindah kamar penghuni di tengah masa sewa (mis. kamar lama rusak/bocor). */
class RoomTransfer extends Model
{
    protected $fillable = ['rental_id', 'from_room_id', 'to_room_id', 'transfer_date', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['transfer_date' => 'date'];
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    public function fromRoom(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'from_room_id');
    }

    public function toRoom(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'to_room_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
