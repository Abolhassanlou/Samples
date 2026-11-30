<?php

namespace Modules\Chat\Observers;

use Modules\Chat\Models\ChatConversation;
use Modules\Chat\Services\TeamChat;
use Modules\Shift\Models\EventTeamMember;

/**
 * Shift knows nothing about Chat. When a worker joins a team they are added
 * to that team's chat (created on the first member); when they leave, they
 * are taken out of it — the history stays for the others.
 */
class EventTeamMemberObserver
{
    public function created(EventTeamMember $member): void
    {
        $team = $member->team;
        // No team, or its chat was already deleted by the retention setting.
        if (! $team || $team->chat_purged_at) {
            return;
        }

        app(TeamChat::class)->ensure($team)
            ->participants()
            ->syncWithoutDetaching([$member->worker_id]);
    }

    public function deleted(EventTeamMember $member): void
    {
        $conversation = ChatConversation::where('event_team_id', $member->event_team_id)->first();

        $conversation?->participants()->detach($member->worker_id);
    }
}
