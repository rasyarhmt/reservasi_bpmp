<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Services\CheckoutService;
use App\Services\ReservationCancellationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReservationOpsController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkoutService,
        private readonly ReservationCancellationService $cancellationService,
    ) {}

    public function checkIn(Reservation $reservation): RedirectResponse
    {
        if ($reservation->status !== 'booked') {
            return back()->with('error', 'Reservasi ini tidak bisa check-in.');
        }

        if (Carbon::now()->toDateString() < $reservation->check_in_date->toDateString()) {
            return back()->with('error', 'Check-in belum bisa dilakukan. Tanggal check-in: '
                .$reservation->check_in_date->format('d M Y').'.');
        }

        $reservation->update(['status' => 'checked_in']);
        $reservation->syncFacilityStatuses();

        return back()->with('success', "Check-in {$reservation->booking_code} berhasil.");
    }

    public function checkOut(Reservation $reservation): RedirectResponse
    {
        if ($reservation->status !== 'checked_in') {
            return back()->with('error', 'Hanya tamu sedang inap yang bisa check-out.');
        }

        $log = $this->checkoutService->checkout($reservation, auth()->user());

        $message = $log->late_hours > 0
            ? "Check-out berhasil. Denda keterlambatan {$log->late_hours} jam: Rp".number_format($log->total_late_charge, 0, ',', '.').'.'
            : 'Check-out berhasil, tanpa denda keterlambatan.';

        return back()->with('success', $message);
    }

    /**
     * Batalkan reservasi. Admin boleh membatalkan reservasi yang masih
     * dipesan maupun sedang inap; pelanggan hanya reservasi miliknya sendiri
     * yang belum diproses (masih berstatus booked).
     */
    public function cancel(Request $request, Reservation $reservation): RedirectResponse
    {
        $user = $request->user();

        if (! $user->isAdmin()) {
            if ($reservation->customer_id !== $user->id) {
                abort(403);
            }

            if ($reservation->status !== 'booked') {
                return back()->with('error', 'Reservasi yang sudah diproses tidak dapat dibatalkan. Hubungi admin.');
            }
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->cancellationService->cancel($reservation, $user, $validated['cancellation_reason'] ?? null);
        } catch (ValidationException $exception) {
            return back()->with('error', $exception->validator->errors()->first());
        }

        return back()->with('success', "Reservasi {$reservation->booking_code} dibatalkan.");
    }
}
