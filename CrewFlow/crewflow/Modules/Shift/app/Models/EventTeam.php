<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Authentication\Models\User;

/**
 * A group of an Event's workers for one day — a car with its passengers,
 * a four-person crew, a station. Generic on purpose: the name says what it
 * is ("Car 1"), `capacity` is how many fit, `leader_id` is the lead/driver
 * and `note` carries the meeting point and time. The Chat module opens a
 * group chat for every team (see Modules\Chat\Observers\EventTeamMemberObserver).
 */
class EventTeam extends Model
{
    protected $table = 'event_teams';

    protected $fillable = [
        'event_id',
        'date',
        'name',
        'capacity',
        'leader_id',
        'note',
        'position',
        'chat_conversation_id',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'capacity' => 'integer',
            'position' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'leader_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(EventTeamMember::class, 'event_team_id');
    }
}
