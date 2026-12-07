<?php

namespace Tests\Feature;

use App\Models\Hall;
use App\Services\BookingService;
use App\Services\ReservationCancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HallPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_hall_daily_rate_equals_hourly_rate_times_operational_hours(): void
    {
        $hall = $this->createHall();

        $this->assertSame(100000.0, $hall->hourlyRate());
        $this->assertSame(800000.0, $hall->dailyRate());
        $this->assertSame(100000.0, $hall->lateChargeRate());
    }

    public function test_hall_booking_uses_hourly_snapshot_and_daily_total(): void
    {
        $hall = $this->createHall();

        $reservation = app(BookingService::class)->createHall(null, [
            'hall_id' => $hall->id,
            'hall_date' => '2027-01-10',
            'payment_scheme' => 'lunas',
            'customer_name' => 'Tamu Aula',
            'customer_phone' => '081200000000',
        ]);

        $item = $reservation->items()->firstOrFail();

        $this->assertSame(800000.0, (float) $item->subtotal);
        $this->assertSame(100000.0, (float) $item->unit_price_snapshot);
        $this->assertSame(8.0, (float) $item->hall_hours);
        $this->assertSame(800000.0, (float) $reservation->total_amount);
        $this->assertSame('available', $hall->fresh()->status);
    }

    public function test_hall_status_follows_check_in_and_check_out_like_room(): void
    {
        $hall = $this->createHall();

        $reservation = app(BookingService::class)->createHall(null, [
            'hall_id' => $hall->id,
            'hall_date' => '2027-01-11',
            'payment_scheme' => 'lunas',
        ]);

        $this->assertSame('available', $hall->fresh()->status);

        $reservation->update(['status' => 'checked_in']);
        $reservation->syncFacilityStatuses();
        $this->assertSame('in_use', $hall->fresh()->status);

        $reservation->update(['status' => 'checked_out']);
        $reservation->syncFacilityStatuses();
        $this->assertSame('available', $hall->fresh()->status);
    }

    public function test_cancelling_checked_in_hall_booking_releases_hall_status(): void
    {
        $hall = $this->createHall();

        $reservation = app(BookingService::class)->createHall(null, [
            'hall_id' => $hall->id,
            'hall_date' => '2027-01-12',
            'payment_scheme' => 'lunas',
        ]);

        $reservation->update(['status' => 'checked_in']);
        $reservation->syncFacilityStatuses();
        $this->assertSame('in_use', $hall->fresh()->status);

        app(ReservationCancellationService::class)->cancel($reservation);

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame('available', $hall->fresh()->status);
    }

    private function createHall(): Hall
    {
        return Hall::create([
            'hall_name' => 'Aula Uji',
            'capacity' => 100,
            'base_price' => 800000,
            'price_per_hour' => 100000,
            'status' => 'available',
        ]);
    }
}
