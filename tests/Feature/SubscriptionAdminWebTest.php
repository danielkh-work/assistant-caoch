<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The Blade admin panel's new Super Admin subscription screens
 * (SubscriptionAdminWebController, routes/web.php). Uses the 'web' guard
 * (session auth, Auth::routes()), not Sanctum - this is the server-rendered
 * AdminLTE panel, not the Vue dashboard.
 */
class SubscriptionAdminWebTest extends TestCase
{
    use DatabaseTransactions;

    private function headCoach(array $overrides = []): User
    {
        $user = User::create(array_merge([
            'name' => 'Head Coach',
            'email' => 'hc-web-'.uniqid().'@example.com',
            'password' => Hash::make('secret123'),
            'role' => 'head_coach',
            'status' => 'approved',
        ], $overrides));
        $user->assignRole('head_coach');

        return $user;
    }

    private function superAdmin(): User
    {
        $user = $this->headCoach();
        $user->assignRole('super_admin');

        return $user;
    }

    /** @test */
    public function a_non_super_admin_cannot_view_the_subscription_admin_index()
    {
        $this->actingAs($this->headCoach())
            ->get('/admin/subscriptions')
            ->assertStatus(403);
    }

    /** @test */
    public function a_super_admin_can_view_the_subscription_admin_index()
    {
        $this->headCoach(); // appears as a row

        $this->actingAs($this->superAdmin())
            ->get('/admin/subscriptions')
            ->assertStatus(200)
            ->assertSee('Subscription Management');
    }

    /** @test */
    public function a_super_admin_can_view_a_head_coachs_detail_page()
    {
        $target = $this->headCoach();

        $this->actingAs($this->superAdmin())
            ->get("/admin/subscriptions/{$target->id}")
            ->assertStatus(200)
            ->assertSee($target->name)
            ->assertSee('Manual subscription access override');
    }

    /** @test */
    public function a_super_admin_can_toggle_the_override_with_confirmation()
    {
        $target = $this->headCoach();
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post("/admin/subscriptions/{$target->id}/override", ['enabled' => '1', 'confirmed' => '1'])
            ->assertRedirect(route('admin.subscriptions.show', $target->id));

        $this->assertTrue((bool) $target->fresh()->subscription_access_override);
        $this->assertEquals($superAdmin->id, $target->fresh()->subscription_override_updated_by);
    }

    /** @test */
    public function the_override_toggle_requires_explicit_confirmation()
    {
        $target = $this->headCoach();

        $this->actingAs($this->superAdmin())
            ->post("/admin/subscriptions/{$target->id}/override", ['enabled' => '1'])
            ->assertSessionHasErrors('confirmed');

        $this->assertFalse((bool) $target->fresh()->subscription_access_override);
    }

    /** @test */
    public function a_non_super_admin_cannot_view_or_update_global_settings()
    {
        $headCoach = $this->headCoach();

        $this->actingAs($headCoach)->get('/admin/subscriptions/settings')->assertStatus(403);

        $this->actingAs($headCoach)
            ->put('/admin/subscriptions/settings', ['subscription_grace_period_days' => 10])
            ->assertStatus(403);

        $this->assertEquals(0, SystemSetting::getInt('subscription_grace_period_days', 0));
    }

    /** @test */
    public function enabling_enforcement_requires_the_explicit_warning_confirmation()
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->put('/admin/subscriptions/settings', [
                'subscription_grace_period_days' => 5,
                'subscription_enforcement_enabled' => '1',
                // enforcement_confirmed deliberately omitted
            ])
            ->assertSessionHasErrors('enforcement_confirmed');

        $this->assertFalse(SystemSetting::getBool('subscription_enforcement_enabled', false));
    }

    /** @test */
    public function a_super_admin_can_update_settings_with_confirmation()
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->put('/admin/subscriptions/settings', [
                'subscription_grace_period_days' => 7,
                'subscription_enforcement_enabled' => '1',
                'enforcement_confirmed' => '1',
            ])
            ->assertRedirect(route('admin.subscriptions.settings.edit'));

        $this->assertEquals(7, SystemSetting::getInt('subscription_grace_period_days', 0));
        $this->assertTrue(SystemSetting::getBool('subscription_enforcement_enabled', false));
    }
}
