<?php

use App\Domain\WaitingList\Actions\JoinWaitingList;
use App\Domain\WaitingList\Actions\LeaveWaitingList;
use App\Domain\WaitingList\Events\WaitingListJoined;
use App\Domain\WaitingList\Events\WaitingListLeft;
use App\Integrations\VatEud\VatEudClientInterface;
use App\Integrations\Vatger\FakeVatgerClient;
use App\Integrations\Vatger\VatgerClientInterface;
use App\Models\Course;
use App\Models\FamiliarisationSector;
use App\Models\User;
use App\Models\WaitingListEntry;
use App\Models\WaitingListRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->app->bind(VatgerClientInterface::class, FakeVatgerClient::class);
    Cache::flush();
});

// Bind a mocked VatEudClientInterface returning a specific roster.
function fakeRosterWith(array $vatsimIds): void
{
    $client = Mockery::mock(VatEudClientInterface::class);
    $client->shouldReceive('getRoster')->andReturn($vatsimIds);
    app()->instance(VatEudClientInterface::class, $client);
    Cache::flush();
}

// ─── JoinWaitingList ──────────────────────────────────────────────────────────

test('JoinWaitingList success: entry created and event fired', function () {
    Event::fake();

    $user = User::factory()->create(['rating' => 2, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    $course = Course::factory()->create(['type' => 'RTG', 'min_rating' => 2, 'max_rating' => 3]);

    [$success, $message] = app(JoinWaitingList::class)->execute($course, $user);

    expect($success)->toBeTrue();
    expect($message)->toBe('Successfully joined waiting list.');

    $this->assertDatabaseHas('waiting_list_entries', [
        'user_id' => $user->id,
        'course_id' => $course->id,
        'activity' => 0,
    ]);

    Event::assertDispatched(WaitingListJoined::class, function ($event) use ($user, $course) {
        return $event->user->id === $user->id && $event->course->id === $course->id;
    });
});

test('JoinWaitingList fails if user is already on waiting list for that course', function () {
    Event::fake();

    $user = User::factory()->create(['rating' => 2, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    $course = Course::factory()->create(['type' => 'RTG', 'min_rating' => 2, 'max_rating' => 3]);

    WaitingListEntry::create([
        'user_id' => $user->id,
        'course_id' => $course->id,
        'date_added' => now(),
        'activity' => 0,
        'hours_updated' => now(),
    ]);

    [$success, $message] = app(JoinWaitingList::class)->execute($course, $user);

    expect($success)->toBeFalse();
    expect($message)->toBe('You are already on the waiting list for this course.');
});

test('JoinWaitingList fails if user is already on waiting list for a different RTG course', function () {
    Event::fake();

    $user = User::factory()->create(['rating' => 2, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    $courseA = Course::factory()->create(['type' => 'RTG', 'min_rating' => 2, 'max_rating' => 3]);
    $courseB = Course::factory()->create(['type' => 'RTG', 'min_rating' => 2, 'max_rating' => 3]);

    WaitingListEntry::create([
        'user_id' => $user->id,
        'course_id' => $courseB->id,
        'date_added' => now(),
        'activity' => 0,
        'hours_updated' => now(),
    ]);

    [$success, $message] = app(JoinWaitingList::class)->execute($courseA, $user);

    expect($success)->toBeFalse();
    expect($message)->toBe('You are already on the waiting list for a rating course. You can only join one rating course at a time.');
});

function endorsementListEntry(User $user, string $type, int $minRating, int $maxRating): Course
{
    $course = Course::factory()->create(['type' => $type, 'min_rating' => $minRating, 'max_rating' => $maxRating]);

    WaitingListEntry::create([
        'user_id' => $user->id,
        'course_id' => $course->id,
        'date_added' => now(),
        'activity' => 0,
        'hours_updated' => now(),
    ]);

    return $course;
}

test('JoinWaitingList limits endorsement and familiarisation lists combined by rating', function (int $rating, int $limit) {
    Event::fake();

    $user = User::factory()->create(['rating' => $rating, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    for ($i = 0; $i < $limit; $i++) {
        endorsementListEntry($user, $i % 2 === 0 ? 'EDMT' : 'FAM', 2, 7);
    }

    $next = Course::factory()->create(['type' => 'EDMT', 'min_rating' => 2, 'max_rating' => 7]);

    [$success, $message] = app(JoinWaitingList::class)->execute($next, $user);

    expect($success)->toBeFalse();
    expect($message)->toContain("only be on {$limit} at a time");
})->with([
    'S2' => [3, 1],
    'S3' => [4, 2],
    'C1' => [5, 3],
]);

test('JoinWaitingList allows another endorsement/familiarisation list while below the rating limit', function (int $rating, int $existing) {
    Event::fake();

    $user = User::factory()->create(['rating' => $rating, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    for ($i = 0; $i < $existing; $i++) {
        endorsementListEntry($user, $i % 2 === 0 ? 'FAM' : 'EDMT', 2, 7);
    }

    $next = Course::factory()->create(['type' => 'FAM', 'min_rating' => 2, 'max_rating' => 7]);

    [$success] = app(JoinWaitingList::class)->execute($next, $user);

    expect($success)->toBeTrue();
})->with([
    'S3 with one list' => [4, 1],
    'C1 with two lists' => [5, 2],
]);

test('JoinWaitingList fails if user is restricted from joining that course type', function () {
    Event::fake();

    $user = User::factory()->create(['rating' => 2, 'subdivision' => 'GER']);
    fakeRosterWith([$user->vatsim_id]);

    $course = Course::factory()->create(['type' => 'RTG', 'min_rating' => 2, 'max_rating' => 3]);

    WaitingListRestriction::create([
        'user_id' => $user->id,
        'type' => 'RTG',
        'expires_at' => now()->addDays(30),
    ]);

    [$success, $message] = app(JoinWaitingList::class)->execute($course, $user);

    expect($success)->toBeFalse();
    expect($message)->toBe('You are currently restricted from joining this type of waiting list.');
});

test('JoinWaitingList fails if user is missing a required familiarisation for a ctr edmt course', function () {
    Event::fake();

    $user = User::factory()->create(['rating' => 5, 'subdivision' => 'GER', 'last_rating_change' => now()->subDays(100)]);
    fakeRosterWith([$user->vatsim_id]);

    $sector = FamiliarisationSector::create(['name' => 'WLD', 'fir' => 'EDGG']);

    $course = Course::factory()->create([
        'type' => 'EDMT',
        'position' => 'CTR',
        'min_rating' => 5,
        'max_rating' => 7,
    ]);
    $course->requiredFamiliarisationSectors()->attach($sector->id);

    [$success, $message] = app(JoinWaitingList::class)->execute($course, $user);

    expect($success)->toBeFalse();
    expect($message)->toBe("You need the following familiarisation(s) before joining this course's waiting list: WLD.");
});

// ─── LeaveWaitingList ─────────────────────────────────────────────────────────

test('LeaveWaitingList success: entry deleted and event fired', function () {
    Event::fake();

    $user = User::factory()->create();
    $course = Course::factory()->create(['type' => 'RTG']);

    $entry = WaitingListEntry::create([
        'user_id' => $user->id,
        'course_id' => $course->id,
        'date_added' => now(),
        'activity' => 0,
        'hours_updated' => now(),
    ]);

    [$success, $message] = app(LeaveWaitingList::class)->execute($course, $user);

    expect($success)->toBeTrue();
    expect($message)->toBe('Successfully left waiting list.');

    $this->assertDatabaseMissing('waiting_list_entries', ['id' => $entry->id]);

    Event::assertDispatched(WaitingListLeft::class, function ($event) use ($user, $course) {
        return $event->user->id === $user->id && $event->course->id === $course->id;
    });
});

test('LeaveWaitingList fails if user is not on the waiting list', function () {
    Event::fake();

    $user = User::factory()->create();
    $course = Course::factory()->create(['type' => 'RTG']);

    [$success, $message] = app(LeaveWaitingList::class)->execute($course, $user);

    expect($success)->toBeFalse();
    expect($message)->toBe('You are not on the waiting list for this course.');
});
