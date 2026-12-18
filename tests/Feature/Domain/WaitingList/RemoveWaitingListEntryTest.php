<?php

use App\Domain\WaitingList\Actions\RemoveWaitingListEntry;
use App\Models\ActivityLog;
use App\Models\Course;
use App\Models\User;
use App\Models\WaitingListEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function entryFor(Course $course): WaitingListEntry
{
    return WaitingListEntry::create([
        'user_id' => User::factory()->create()->id,
        'course_id' => $course->id,
        'date_added' => now(),
        'activity' => 0,
        'hours_updated' => now(),
    ]);
}

test('RemoveWaitingListEntry deletes the entry and logs it', function () {
    $course = Course::factory()->create();
    $entry = entryFor($course);
    $cot = User::factory()->create();

    [$success] = app(RemoveWaitingListEntry::class)->execute($entry, $cot, 'No reply');

    expect($success)->toBeTrue();
    $this->assertDatabaseMissing('waiting_list_entries', ['id' => $entry->id]);

    $log = ActivityLog::where('action', 'waiting_list.removed')->first();
    expect($log)->not->toBeNull();
    expect($log->user_id)->toBe($cot->id);
    expect($log->properties['reason'])->toBe('No reply');
});

test('only the CoT of the course can remove entries via the route', function () {
    $course = Course::factory()->create();
    $entry = entryFor($course);
    $cot = User::factory()->create();
    $other = User::factory()->create();

    DB::table('chief_of_trainings')->insert(['user_id' => $cot->id, 'course_id' => $course->id]);

    $this->actingAs($other)->delete("/waiting-lists/{$entry->id}")->assertForbidden();
    $this->assertDatabaseHas('waiting_list_entries', ['id' => $entry->id]);
});
