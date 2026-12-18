<?php

namespace App\Domain\WaitingList\Events;

use App\Models\Course;
use App\Models\User;
use App\Models\WaitingListEntry;

readonly class WaitingListEntryRemoved
{
    public function __construct(
        public WaitingListEntry $entry,
        public Course $course,
        public User $trainee,
        public User $removedBy,
        public ?string $reason = null,
    ) {}
}
