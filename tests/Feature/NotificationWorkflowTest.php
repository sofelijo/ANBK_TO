<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\NotificationAudience;
use App\Services\NotificationSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_open_own_notification_and_mark_all_as_read(): void
    {
        [$user, $otherUser] = $this->users();
        $user->notify(new ActionNotification('Judul', 'Isi notifikasi', '/dashboard'));
        $user->notify(new ActionNotification('Judul kedua', 'Isi kedua', '/dashboard'));
        $notification = $user->notifications()->oldest()->firstOrFail();

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Notifications/Index')
                ->has('notifications.data', 2));

        $this->actingAs($otherUser)
            ->get(route('notifications.open', $notification))
            ->assertForbidden();
        $this->assertNull($notification->fresh()->read_at);

        $this->actingAs($user)
            ->get(route('notifications.open', $notification))
            ->assertRedirect('/dashboard');
        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertSame(1, $user->fresh()->unreadNotifications()->count());

        $this->actingAs($user)
            ->post(route('notifications.read-all'))
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(0, $user->fresh()->unreadNotifications()->count());
    }

    public function test_notification_audience_deduplicates_keys_per_recipient(): void
    {
        [$first, $second] = $this->users();
        $audience = app(NotificationAudience::class);
        $users = fn () => User::query()->whereKey([$first->id, $second->id]);
        $key = "registration:teacher's-account";

        $audience->send($users(), new ActionNotification('Pendaftaran TOA', 'Menunggu persetujuan.', '/dashboard', 'warning', $key));
        $audience->send($users(), new ActionNotification('Pendaftaran TOA', 'Menunggu persetujuan.', '/dashboard', 'warning', $key));

        foreach ([$first, $second] as $recipient) {
            $this->assertSame(1, $recipient->notifications()->count());
            $this->assertSame($key, $recipient->notifications()->firstOrFail()->data['key']);
        }

        $audience->send($users(), new ActionNotification('Pendaftaran kedua', 'Menunggu persetujuan.', '/dashboard', 'warning', 'registration:other'));
        foreach ([$first, $second] as $recipient) {
            $this->assertSame(2, $recipient->notifications()->count());
        }
    }

    public function test_notification_audience_does_not_deduplicate_notifications_without_keys(): void
    {
        [$recipient] = $this->users();
        $audience = app(NotificationAudience::class);

        foreach (range(1, 2) as $attempt) {
            $audience->send(User::query()->whereKey($recipient->id), new ActionNotification('Info TOA', 'Informasi baru.', '/dashboard'));
        }

        $this->assertSame(2, $recipient->notifications()->count());
    }

    public function test_notification_summary_is_cached_per_user_and_invalidated_on_send_and_read(): void
    {
        [$user, $otherUser] = $this->users();
        $summaries = app(NotificationSummary::class);
        $user->notify(new ActionNotification('Info TOA', 'Informasi pertama.', '/dashboard'));
        $this->assertSame(1, $summaries->for($user)['unread_count']);
        $this->assertSame(0, $summaries->for($otherUser)['unread_count']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(1, $summaries->for($user)['unread_count']);
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $user->notify(new ActionNotification('Info TOA kedua', 'Informasi kedua.', '/dashboard'));
        $this->assertSame(2, $summaries->for($user)['unread_count']);
        $notification = $user->notifications()->firstOrFail();
        $this->actingAs($user)->get(route('notifications.open', $notification))->assertRedirect('/dashboard');
        $this->assertSame(1, $summaries->for($user)['unread_count']);
        $this->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $summaries->for($user)['unread_count']);
    }

    private function users(): array
    {
        $school = School::create(['name' => 'Sekolah Notifikasi', 'npsn' => '10000888']);

        return collect(['satu', 'dua'])->map(fn (string $suffix): User => User::create([
            'school_id' => $school->id,
            'name' => "Guru {$suffix}",
            'email' => "guru-{$suffix}@example.com",
            'password' => 'password',
            'role' => UserRole::Teacher,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]))->all();
    }
}
