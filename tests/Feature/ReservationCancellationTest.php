<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReservationCancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReservationCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_cancels_reservation_and_records_metadata(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $reservation = $this->createReservation();

        $cancelled = app(ReservationCancellationService::class)
            ->cancel($reservation, $admin, 'Bukti transfer tidak cocok');

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame($admin->id, $cancelled->cancelled_by);
        $this->assertSame('Bukti transfer tidak cocok', $cancelled->cancellation_reason);
    }

    public function test_service_releases_room_that_was_checked_in(): void
    {
        $room = Room::create([
            'room_number' => 'R-01',
            'room_name' => 'Kamar Uji',
            'base_capacity' => 4,
            'base_price' => 350000,
            'extra_person_rate' => 50000,
            'status' => 'available',
        ]);

        $reservation = $this->createReservation(['status' => 'checked_in']);
        $reservation->items()->create([
            'item_type' => 'room',
            'room_id' => $room->id,
            'unit_price_snapshot' => 350000,
            'guest_count' => 2,
            'subtotal' => 350000,
        ]);

        $room->update(['status' => 'occupied']);

        app(ReservationCancellationService::class)->cancel($reservation);

        $this->assertSame('available', $room->fresh()->status);
    }

    public function test_service_rejects_cancelling_finished_reservation(): void
    {
        $reservation = $this->createReservation(['status' => 'checked_out']);

        $this->expectException(ValidationException::class);

        app(ReservationCancellationService::class)->cancel($reservation);
    }

    public function test_payment_is_rejected_for_cancelled_reservation(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $reservation = $this->createReservation([
            'status' => 'cancelled',
            'total_paid' => 0,
        ]);

        $this->expectException(ValidationException::class);

        app(PaymentService::class)->record($reservation, [
            'amount' => 100000,
            'payment_method' => 'cash',
        ], $admin);
    }

    public function test_customer_cannot_cancel_own_booked_reservation(): void
    {
        $customer = User::factory()->create();
        $reservation = $this->createReservation(['customer_id' => $customer->id]);

        $this->actingAs($customer)
            ->post(route('reservations.cancel', $reservation), [
                'cancellation_reason' => 'Rencana berubah',
            ])
            ->assertForbidden();

        $this->assertSame('booked', $reservation->fresh()->status);
    }

    public function test_customer_cannot_cancel_another_customers_reservation(): void
    {
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $reservation = $this->createReservation(['customer_id' => $other->id]);

        $this->actingAs($customer)
            ->post(route('reservations.cancel', $reservation))
            ->assertForbidden();

        $this->assertSame('booked', $reservation->fresh()->status);
    }

    public function test_customer_cannot_cancel_checked_in_reservation(): void
    {
        $customer = User::factory()->create();
        $reservation = $this->createReservation([
            'customer_id' => $customer->id,
            'status' => 'checked_in',
        ]);

        $this->actingAs($customer)
            ->post(route('reservations.cancel', $reservation))
            ->assertForbidden();

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_admin_can_cancel_checked_in_reservation(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $reservation = $this->createReservation(['status' => 'checked_in']);

        $this->actingAs($admin)
            ->post(route('reservations.cancel', $reservation), [
                'cancellation_reason' => 'Pembayaran tidak valid',
            ])
            ->assertRedirect();

        $this->assertSame('cancelled', $reservation->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createReservation(array $overrides = []): Reservation
    {
        return Reservation::create(array_merge([
            'booking_code' => 'BK'.fake()->unique()->numerify('######'),
            'check_in_date' => '2027-02-01',
            'check_out_date' => '2027-02-02',
            'scheduled_checkout_time' => '12:00:00',
            'status' => 'booked',
            'payment_scheme' => 'lunas',
            'total_amount' => 350000,
            'total_paid' => 350000,
        ], $overrides));
    }
}
