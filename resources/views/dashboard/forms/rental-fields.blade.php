{{--
    Field bersama check-in: hanya kamar berstatus Tersedia yang ditampilkan (UC-03 alt. flow 1a).
    Urutan pengisian dari cakupan besar ke kecil: kamar → tanggal mulai → durasi sewa → siklus bayar.
    Pilihan siklus bayar otomatis difilter sesuai durasi (siklus tidak boleh melebihi durasi), dan rincian
    biaya langsung dihitung di bawahnya. Aturan yang sama juga divalidasi ulang di server.
--}}
<label>Kamar tersedia
    <select name="room_id" required data-rental-room>
        <option value="">Pilih kamar</option>
        @foreach ($rooms as $room)
            <option value="{{ $room->id }}" data-price="{{ (float) $room->price }}" @selected((int) old('room_id', $selectedRoom) === $room->id)>Kamar {{ $room->room_number }} · {{ $room->roomType?->name ?? 'Tanpa tipe' }} · {{ rupiah($room->price) }}/bulan</option>
        @endforeach
    </select>
</label>
<label>Tanggal mulai sewa
    <input name="start_date" value="{{ old('start_date', now()->format('Y-m-d')) }}" min="{{ now()->format('Y-m-d') }}" type="date" required data-rental-start>
    <small class="field-hint">Tidak bisa mundur. Pilih tanggal ke depan untuk booking: kamar langsung dikunci (Dipesan).</small>
</label>
<label>1. Durasi sewa
    <select name="duration_months" data-rental-duration>
        <option value="">Tidak ditentukan (bulanan)</option>
        @foreach (\App\Models\Rental::DURATIONS as $months)
            <option value="{{ $months }}" @selected((int) old('duration_months') === $months)>{{ $months }} bulan</option>
        @endforeach
    </select>
</label>
<label>2. Siklus bayar sewa
    <select name="billing_cycle" data-rental-cycle>
        @foreach (\App\Models\Rental::BILLING_CYCLES as $months => $label)
            <option value="{{ $months }}" @selected((int) old('billing_cycle', 1) === $months)>{{ $label }}</option>
        @endforeach
    </select>
    <small class="field-hint" data-rental-cycle-hint>Siklus bayar menyesuaikan durasi sewa yang dipilih.</small>
</label>
<div class="rental-summary" data-rental-summary>
    <b>Rincian biaya sewa</b>
    <div data-rental-summary-body class="empty-note">Pilih kamar untuk melihat rincian biaya.</div>
</div>
@if ($rooms->isEmpty())
    <p class="empty-note" style="grid-column:1/-1">Tidak ada kamar berstatus Tersedia saat ini.</p>
@endif

<script>
    (() => {
        const room = document.querySelector('[data-rental-room]');
        const start = document.querySelector('[data-rental-start]');
        const duration = document.querySelector('[data-rental-duration]');
        const cycle = document.querySelector('[data-rental-cycle]');
        const hint = document.querySelector('[data-rental-cycle-hint]');
        const body = document.querySelector('[data-rental-summary-body]');
        if (!room || !duration || !cycle) return;

        const rupiah = (n) => 'Rp ' + Math.round(n).toLocaleString('id-ID');
        const fmtDate = (d) => d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });

        // Langkah 1 → 2: siklus bayar yang lebih panjang dari durasi sewa dinonaktifkan.
        const filterCycles = () => {
            const months = parseInt(duration.value || '0', 10);
            const max = months > 0 ? months : 1;
            [...cycle.options].forEach((opt) => {
                const allowed = parseInt(opt.value, 10) <= max;
                opt.disabled = !allowed;
                opt.hidden = !allowed;
            });
            if (cycle.selectedOptions[0]?.disabled) cycle.value = '1';
            hint.textContent = months > 0
                ? `Pilihan dibatasi maksimal ${months} bulan sesuai durasi sewa.`
                : 'Sewa tanpa durasi hanya bisa dibayar bulanan. Pilih durasi untuk siklus 3/6/12 bulan.';
        };

        const summarize = () => {
            const price = parseFloat(room.selectedOptions[0]?.dataset.price || '0');
            if (!price) {
                body.textContent = 'Pilih kamar untuk melihat rincian biaya.';
                return;
            }
            const months = parseInt(duration.value || '0', 10);
            const perCycle = parseInt(cycle.value || '1', 10);
            const lines = [`Harga kamar: <b>${rupiah(price)}</b> / bulan`];
            lines.push(`Sekali bayar (${perCycle} bulan): <b>${rupiah(price * perCycle)}</b>`);
            if (months > 0) {
                const startDate = start?.value ? new Date(start.value + 'T00:00:00') : new Date();
                const end = new Date(startDate);
                end.setMonth(end.getMonth() + months);
                end.setDate(end.getDate() - 1);
                const bills = Math.ceil(months / perCycle);
                lines.push(`Periode kontrak: <b>${fmtDate(startDate)} – ${fmtDate(end)}</b> (${months} bulan)`);
                lines.push(`Jumlah tagihan: <b>${bills}x</b> · Total kontrak: <b>${rupiah(price * months)}</b>`);
            } else {
                lines.push('Periode kontrak: <b>tanpa batas</b>, ditagih setiap bulan sampai check-out.');
            }
            body.innerHTML = lines.join('<br>');
        };

        const update = () => { filterCycles(); summarize(); };
        [room, start, duration, cycle].forEach((el) => el?.addEventListener('change', update));
        update();
    })();
</script>
