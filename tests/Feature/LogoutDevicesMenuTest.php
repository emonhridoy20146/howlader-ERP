<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UserSessionService;
use App\Support\UserAgentSummary;
use App\Support\UserImpersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LogoutDevicesMenuTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    public function test_idle_logout_keeps_admin_other_devices(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $this->seedSession('admin-phone', $admin->id);

        $this->actingAs($admin)
            ->post(route('logout'), ['scope' => 'idle'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertTrue(DB::table('sessions')->where('id', 'admin-phone')->exists());
        $this->assertGuest();
    }

    public function test_admin_logout_all_scope_removes_every_device(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $this->seedSession('admin-phone', $admin->id);

        $this->actingAs($admin)->post(route('logout'), ['scope' => 'all'])->assertRedirect(route('login'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
    }

    public function test_non_admin_can_log_out_all_devices(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true, 'remember_token' => 'old-token']);
        $other = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('sales-phone', $sales->id);
        $this->seedSession('other-user', $other->id);

        $this->actingAs($sales)->post(route('logout'), ['scope' => 'all'])->assertRedirect(route('login'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $sales->id)->count());
        $this->assertTrue(DB::table('sessions')->where('id', 'other-user')->exists());
        $this->assertNotSame('old-token', $sales->fresh()->remember_token);
    }

    public function test_non_admin_device_scope_keeps_other_devices(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('sales-phone', $sales->id);

        $this->actingAs($sales)->post(route('logout'), ['scope' => 'device'])->assertRedirect(route('login'));

        $this->assertTrue(DB::table('sessions')->where('id', 'sales-phone')->exists());
    }

    public function test_logout_all_while_impersonating_does_not_touch_target_devices(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('sales-real-phone', $sales->id);

        $this->actingAs($sales)
            ->withSession([UserImpersonation::SESSION_KEY => $admin->id])
            ->post(route('logout'), ['scope' => 'all'])
            ->assertRedirect(route('login'));

        $this->assertTrue(DB::table('sessions')->where('id', 'sales-real-phone')->exists());
    }

    public function test_sessions_endpoint_lists_devices_without_session_ids(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $other = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('admin-phone-secret-id', $admin->id, self::SAFARI_IPHONE);
        $this->seedSession('admin-stale', $admin->id, self::CHROME_WINDOWS, now()->subDays(2)->timestamp);
        $this->seedSession('someone-else', $other->id);

        $response = $this->actingAs($admin)->getJson(route('account.sessions'))->assertOk();

        $response->assertJson(['supported' => true, 'logs_out_everywhere' => true]);
        $response->assertJsonCount(1, 'sessions');
        $response->assertJsonPath('sessions.0.browser', 'Safari');
        $response->assertJsonPath('sessions.0.platform', 'iOS');
        $response->assertJsonPath('sessions.0.device', 'mobile');
        $this->assertStringNotContainsString('admin-phone-secret-id', $response->getContent());
    }

    public function test_sessions_endpoint_is_empty_while_impersonating(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('sales-real-phone', $sales->id);

        $this->actingAs($sales)
            ->withSession([UserImpersonation::SESSION_KEY => $admin->id])
            ->getJson(route('account.sessions'))
            ->assertOk()
            ->assertJson(['supported' => false, 'logs_out_everywhere' => false, 'sessions' => []]);
    }

    public function test_current_device_is_flagged_and_listed_first(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $this->seedSession('phone', $sales->id, self::SAFARI_IPHONE, now()->timestamp);
        $this->seedSession('laptop', $sales->id, self::CHROME_WINDOWS, now()->subMinute()->timestamp);

        $list = app(UserSessionService::class)->activeSessions($sales, 'laptop');

        $this->assertCount(2, $list);
        $this->assertTrue($list[0]['is_current']);
        $this->assertSame('Chrome', $list[0]['browser']);
        $this->assertSame('Active now', $list[0]['last_active']);
        $this->assertFalse($list[1]['is_current']);
    }

    public function test_signed_out_device_sees_notice_once_on_login_page(): void
    {
        $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $service = app(UserSessionService::class);

        $service->endAllSessions($sales, 'current');
        $this->seedSession('phone', $sales->id);
        $service->endAllSessions($sales, 'current');

        $this->assertTrue($service->pullRemoteLogoutNotice('phone'));
        $this->assertFalse($service->pullRemoteLogoutNotice('phone'));
        $this->assertFalse($service->pullRemoteLogoutNotice('current'));
    }

    public function test_login_page_shows_idle_status_message(): void
    {
        $this->withSession(['status' => 'You were signed out after 10 minutes of inactivity.'])
            ->get(route('login'))
            ->assertOk()
            ->assertSee('You were signed out after 10 minutes of inactivity.');
    }

    public function test_user_agent_summary_labels(): void
    {
        $this->assertSame(['browser' => 'Chrome', 'platform' => 'Windows', 'device' => 'desktop'], UserAgentSummary::parse(self::CHROME_WINDOWS));
        $this->assertSame('Edge', UserAgentSummary::parse('Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36 Edg/131.0')['browser']);
        $this->assertSame('Unknown browser', UserAgentSummary::parse(null)['browser']);
    }

    private function seedSession(string $id, int $userId, string $agent = 'phpunit', ?int $lastActivity = null): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => $agent,
            'payload' => base64_encode(serialize([])),
            'last_activity' => $lastActivity ?? now()->timestamp,
        ]);
    }
}
