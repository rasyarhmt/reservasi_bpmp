<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservationCancellationService
{
    /**
     * Batalkan reservasi lalu lepaskan status kamar/aula yang terkait.
     *
     * @throws ValidationException
     */
    public function cancel(Reservation $reservation, ?User $cancelledBy = null, ?string $reason = null): Reservation
    {
        if ($reservation->status === 'cancelled') {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi ini sudah dibatalkan.',
            ]);
        }

        if (! in_array($reservation->status, ['booked', 'checked_in'], true)) {
            throw ValidationException::withMessages([
                'reservation' => 'Reservasi yang sudah selesai tidak dapat dibatalkan.',
            ]);
        }

        return DB::transaction(function () use ($reservation, $cancelledBy, $reason): Reservation {
            $reservation->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $cancelledBy?->id,
                'cancellation_reason' => $reason,
            ]);

            $reservation->syncFacilityStatuses();

            return $reservation->refresh();
        });
    }
}
