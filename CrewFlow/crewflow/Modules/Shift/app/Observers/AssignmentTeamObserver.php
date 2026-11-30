<?php

namespace Modules\Shift\Observers;

use Modules\Shift\Models\Assignment;
use Modules\Shift\Services\EventTeams;

/**
 * A worker whose assignment stops being active (cancelled, removed) leaves
 * their team that day right away — and with it the team's chat.
 */
class AssignmentTeamObserver
{
    public function updated(Assignment $assignment): void
    {
        if ($assignment->wasChanged('status') && ! in_array($assignment->status, EventTeams::ACTIVE, true)) {
            $this->release($assignment);
        }
    }

    public function deleted(Assignment $assignment): void
    {
        $this->release($assignment);
    }

    private function release(Assignment $assignment): void
    {
        $event = $assignment->shift?->event;
        if ($event) {
            app(EventTeams::class)->prune($event);
        }
    }
}
