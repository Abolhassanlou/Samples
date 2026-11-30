<?php

namespace Modules\Chat\Services;

use Modules\Chat\Models\ChatConversation;
use Modules\Shift\Models\EventTeam;

/**
 * One group chat per Event team. Created when the first member joins, named
 * after the event, team and day, and kept in step with the team's members by
 * EventTeamMemberObserver. These conversations deliberately have NO event_id,
 * so they never get mixed up with the event-wide team chat
 * (AssignmentObserver looks that one up by event_id).
 */
class TeamChat
{
    public function ensure(EventTeam $team): ChatConversation
    {
        $conversation = ChatConversation::where('event_team_id', $team->id)->first();

        if (! $conversation) {
            $conversation = ChatConversation::create([
                'type' => 'group',
                'title' => $this->title($team),
                'event_team_id' => $team->id,
            ]);

            $team->updateQuietly(['chat_conversation_id' => $conversation->id]);

            // The dispatcher who set the team up sees the chat too.
            if ($actor = auth()->id()) {
                $conversation->participants()->syncWithoutDetaching([$actor]);
            }
        }

        return $conversation;
    }

    public function title(EventTeam $team): string
    {
        $team->loadMissing('event');

        return ($team->event?->title ?? 'Event').' · '.$team->name.' · '.$team->date->format('j M');
    }
}
