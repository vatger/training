<?php

namespace App\Listeners;

use App\Domain\WaitingList\Events\WaitingListEntryRemoved;
use App\Models\ActivityLog;
use Illuminate\Support\Facades\Request;

class LogWaitingListEntryRemoved
{
    public function handle(WaitingListEntryRemoved $event): void
    {
        $reason = $event->reason ? " Reason: {$event->reason}" : '';

        ActivityLog::create([
            'action' => 'waiting_list.removed',
            'model_type' => $event->entry::class,
            'model_id' => $event->entry->id,
            'description' => "{$event->removedBy->name} removed {$event->trainee->name} from waiting list for {$event->course->name}.{$reason}",
            'user_id' => $event->removedBy->id,
            'properties' => [
                'course_id' => $event->course->id,
                'course_name' => $event->course->name,
                'trainee_id' => $event->trainee->id,
                'trainee_name' => $event->trainee->name,
                'removed_by_id' => $event->removedBy->id,
                'removed_by_name' => $event->removedBy->name,
                'reason' => $event->reason,
                'position_in_queue' => $event->entry->position_in_queue,
                'days_waited' => $event->entry->date_added ? now()->diffInDays($event->entry->date_added) : null,
                'activity' => $event->entry->activity ?? 0,
            ],
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
