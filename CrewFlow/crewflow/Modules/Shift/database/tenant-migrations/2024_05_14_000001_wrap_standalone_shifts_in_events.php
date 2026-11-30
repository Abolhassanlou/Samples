<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Every piece of work is an event now (a one-day event has one shift), and the admin's
     * event list is where all of it is found. Shifts created before that — with no event —
     * each get an event of their own, so they show up there too.
     *
     * Visibility keeps what the shift already did: one the dispatcher fills by hand
     * (`staffing_mode = assign`) was only ever visible to the people assigned, which is
     * exactly a private event; every other shift was open to qualified workers, i.e. public.
     * Nothing else about the shift, its applicants or its assignments changes.
     */
    public function up(): void
    {
        DB::table('shifts')->whereNull('event_id')->orderBy('id')->each(function ($shift) {
            $eventId = DB::table('events')->insertGetId([
                'branch_id' => $shift->branch_id,
                'client_id' => $shift->client_id,
                'title' => $shift->title,
                'description' => $shift->description,
                'location_address' => $shift->location_address,
                'location_lat' => $shift->location_lat,
                'location_lng' => $shift->location_lng,
                'starts_at' => $shift->starts_at,
                'ends_at' => $shift->ends_at,
                'requires_contract' => false,
                'visibility' => $shift->staffing_mode === 'assign' ? 'private' : 'public',
                'created_by' => $shift->created_by,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('shifts')->where('id', $shift->id)->update(['event_id' => $eventId]);
        });
    }

    public function down(): void
    {
        // Not reversible: afterwards there is no telling which events were made here.
    }
};
