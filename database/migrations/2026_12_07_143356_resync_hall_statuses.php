<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('halls')
            ->where('status', '!=', 'maintenance')
            ->update(['status' => 'available']);

        $inUseHallIds = DB::table('reservation_items')
            ->join('reservations', 'reservations.id', '=', 'reservation_items.reservation_id')
            ->where('reservation_items.item_type', 'hall')
            ->whereNotNull('reservation_items.hall_id')
            ->where('reservations.status', 'checked_in')
            ->distinct()
            ->pluck('reservation_items.hall_id');

        if ($inUseHallIds->isNotEmpty()) {
            DB::table('halls')
                ->whereIn('id', $inUseHallIds)
                ->update(['status' => 'in_use']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
