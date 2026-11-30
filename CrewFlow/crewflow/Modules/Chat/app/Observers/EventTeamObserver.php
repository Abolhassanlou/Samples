<?php

namespace Modules\Chat\Observers;

use Modules\Chat\Models\ChatConversation;
use Modules\Chat\Services\TeamChat;
use Modules\Shift\Models\EventTeam;

class EventTeamObserver
{
    /** Renaming a team (or moving it to another day) renames its chat. */
    public function updated(EventTeam $team): void
    {
        if (! $team->wasChanged(['name', 'date'])) {
            return;
        }

        ChatConversation::where('event_team_id', $team->id)
            ->update(['title' => app(TeamChat::class)->title($team)]);
    }

    /** A deleted team takes its chat with it (messages and participants cascade). */
    public function deleting(EventTeam $team): void
    {
        ChatConversation::where('event_team_id', $team->id)->get()->each->delete();
    }
}
