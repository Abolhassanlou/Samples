<?php

namespace Modules\Chat\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Chat\Models\ChatConversation;
use Modules\Setting\Models\CompanySettings;
use Modules\Shift\Models\EventTeam;
use Modules\Tenancy\Models\Company;

/**
 * Deletes Event team chats once the company's retention time is over
 * (company setting "team_chat_retention_days": null = keep forever,
 * 0 = when the event ends, N = N days after it ends). Runs nightly, walks
 * every company like SendShiftReminders does, and only ever touches team
 * chats — never direct or event-wide conversations.
 *
 * The event "ends" at the latest of its own end, the end of its last live
 * shift, and the end of the team's day. The team itself stays; only the
 * chat (messages and participants) is removed, and the team is marked so it
 * does not open a new one when somebody is added later.
 */
class PurgeTeamChats extends Command
{
    protected $signature = 'chat:purge-team-chats';

    protected $description = 'Delete team chats of finished events, according to each company\'s retention setting.';

    public function handle(): int
    {
        Company::all()->each(function (Company $company) {
            $company->run(function () {
                $days = CompanySettings::current()->team_chat_retention_days;
                if ($days === null) {
                    return;
                }

                EventTeam::with('event')
                    ->whereNotNull('chat_conversation_id')
                    ->whereNull('chat_purged_at')
                    ->get()
                    ->each(function (EventTeam $team) use ($days) {
                        if (now()->greaterThanOrEqualTo($this->eventEnd($team)->addDays($days))) {
                            $this->purge($team);
                        }
                    });
            });
        });

        return self::SUCCESS;
    }

    private function eventEnd(EventTeam $team): Carbon
    {
        $ends = [$team->date->copy()->endOfDay()];

        if ($team->event?->ends_at) {
            $ends[] = $team->event->ends_at->copy();
        }
        if ($lastShift = $team->event?->activeShifts()->max('ends_at')) {
            $ends[] = Carbon::parse($lastShift);
        }

        return collect($ends)->max();
    }

    private function purge(EventTeam $team): void
    {
        ChatConversation::where('event_team_id', $team->id)->get()->each->delete();

        // Plain query: no model events, no fillable — a bookkeeping write only.
        DB::table('event_teams')->where('id', $team->id)->update([
            'chat_conversation_id' => null,
            'chat_purged_at' => now(),
        ]);
    }
}
