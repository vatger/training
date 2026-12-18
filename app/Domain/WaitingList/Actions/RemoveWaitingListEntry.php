<?php

namespace App\Domain\WaitingList\Actions;

use App\Domain\WaitingList\Events\WaitingListEntryRemoved;
use App\Models\User;
use App\Models\WaitingListEntry;
use Illuminate\Support\Facades\Log;

class RemoveWaitingListEntry
{
    public function execute(WaitingListEntry $entry, User $remover, ?string $reason = null): array
    {
        try {
            $entry->loadMissing(['course', 'user']);

            // Dispatched before deletion so the listener can still compute the queue position.
            event(new WaitingListEntryRemoved($entry, $entry->course, $entry->user, $remover, $reason));

            $entry->delete();

            return [true, "{$entry->user->name} was removed from the waiting list."];
        } catch (\Exception $e) {
            Log::error('Failed to remove waiting list entry', [
                'entry_id' => $entry->id,
                'remover_id' => $remover->id,
                'error' => $e->getMessage(),
            ]);

            return [false, 'Failed to remove entry from waiting list. Please try again.'];
        }
    }
}
