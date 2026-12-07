<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['hall_name', 'capacity', 'base_price', 'price_per_hour', 'status', 'cost_components'])]
class Hall extends Model
{
    /**
     * Jam mulai operasional sewa aula.
     */
    public const OPERATIONAL_START = '08:00';

    /**
     * Jam selesai operasional sewa aula.
     */
    public const OPERATIONAL_END = '16:00';

    /**
     * Lama operasional sewa aula per hari (jam).
     */
    public const OPERATIONAL_HOURS = 8;

    /**
     * Rincian biaya operasional tetap penyusun harga dasar aula per hari.
     * Mengikuti gaya komponen kamar: nominal bulat tanpa baris pembulatan.
     */
    public const DEFAULT_COST_COMPONENTS = [
        'Listrik' => 190992.76,
        'Penyusutan aset' => 353624,
        'Alokasi gaji' => 160201,
        'Luas gedung pemeliharaan' => 67662,
        'Biaya perlengkapan kebersihan' => 80000,
    ];

    public function costComponents(): array
    {
        return $this->cost_components ?: self::DEFAULT_COST_COMPONENTS;
    }

    /**
     * Harga dasar per hari = total seluruh komponen biaya.
     */
    public function componentTotal(): float
    {
        return round(array_sum($this->costComponents()), 2);
    }

    public function reservationItems(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    /**
     * Tarif dasar aula per jam. Kolom price_per_hour menjadi acuan utama;
     * bila kosong, diturunkan dari harga harian dibagi jam operasional.
     */
    public function hourlyRate(): float
    {
        $hourly = (float) ($this->price_per_hour ?? 0);

        if ($hourly > 0) {
            return round($hourly, 2);
        }

        return round((float) $this->base_price / self::OPERATIONAL_HOURS, 2);
    }

    /**
     * Total sewa satu hari. Mitra menyewakan aula per hari (tidak bisa per
     * jam), sehingga total = tarif dasar per jam x jam operasional per hari.
     */
    public function dailyRate(): float
    {
        return round($this->hourlyRate() * self::OPERATIONAL_HOURS, 2);
    }

    /**
     * Tarif denda keterlambatan per jam memakai tarif dasar per jam yang sama.
     */
    public function lateChargeRate(): float
    {
        return $this->hourlyRate();
    }

    /**
     * Selaraskan status operasional aula dengan reservasi yang sedang dipakai.
     * Sama seperti kamar: booking untuk tanggal lain tidak membuat aula
     * berstatus "digunakan"; status baru berubah saat tamu check-in.
     * Status maintenance tidak pernah ditimpa otomatis.
     */
    public function syncOperationalStatus(): void
    {
        if ($this->status === 'maintenance') {
            return;
        }

        $isInUse = $this->reservationItems()
            ->whereHas('reservation', fn ($query) => $query->where('status', 'checked_in'))
            ->exists();

        $status = $isInUse ? 'in_use' : 'available';

        if ($this->status !== $status) {
            $this->update(['status' => $status]);
        }
    }

    public function getOperationalStartAttribute(): string
    {
        return self::OPERATIONAL_START;
    }

    public function getOperationalEndAttribute(): string
    {
        return self::OPERATIONAL_END;
    }

    public function getOperationalHoursAttribute(): int
    {
        return self::OPERATIONAL_HOURS;
    }

    protected function casts(): array
    {
        return [
            'cost_components' => 'array',
        ];
    }
}
