<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = ['rental_id', 'invoice_id', 'amount', 'total_months_paid', 'payment_date', 'proof_image', 'sender_name', 'sender_bank', 'proof_hash', 'status', 'admin_notes'];

    /** Kode unik pembayaran untuk dicocokkan admin dengan mutasi rekening, mis. "PAY-000123". */
    public function reference(): string
    {
        return sprintf('PAY-%06d', $this->id);
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'total_months_paid' => 'integer', 'payment_date' => 'date'];
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
