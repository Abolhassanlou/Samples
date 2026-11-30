<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Authentication\Models\User;

/**
 * A real model (not a bare pivot) so adding/removing a member fires model
 * events — the Chat module listens to those to keep the team chat's
 * participants in step.
 */
class EventTeamMember extends Model
{
    protected $table = 'event_team_members';

    protected $fillable = ['event_team_id', 'worker_id'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(EventTeam::class, 'event_team_id');
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }
}
