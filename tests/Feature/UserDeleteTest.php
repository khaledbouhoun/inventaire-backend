<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** DELETE /api/user/{usr_no} (Windows back office). */
class UserDeleteTest extends ApiTestCase
{
    public function test_admin_deletes_an_unused_employee_and_revokes_its_tokens(): void
    {
        $this->tokenFor(8);
        $this->asAdmin('DELETE', '/api/user/8')->assertOk()->assertJsonPath('status', 'success');
        $this->assertNull(DB::table('users')->where('usr_no', 8)->first());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', 8)->count());
    }

    public function test_employees_cannot_delete_users(): void
    {
        $this->api('DELETE', '/api/user/8')->assertForbidden();
        $this->assertNotNull(DB::table('users')->where('usr_no', 8)->first());
    }

    public function test_unknown_user_is_404(): void
    {
        $this->asAdmin('DELETE', '/api/user/999')->assertNotFound();
    }

    public function test_admin_cannot_delete_own_account(): void
    {
        $this->asAdmin('DELETE', '/api/user/' . self::ADMIN)->assertStatus(409)->assertJsonPath('code', 'self_delete');
    }

    public function test_admin_can_delete_another_admin(): void
    {
        DB::table('users')->where('usr_no', 8)->update(['usr_role' => 'admin']);
        $this->asAdmin('DELETE', '/api/user/8')->assertOk();
        $this->assertSame(1, DB::table('users')->where('usr_role', 'admin')->count());
    }

    public function test_employee_with_inventory_lines_is_refused(): void
    {
        $this->api('POST', '/api/invontaies', [
            'inv_lemp_no' => 1, 'inv_pntg_no' => 1, 'inv_prd_no' => 'P1',
            'inv_exp' => '5', 'inv_qte' => 5, 'inv_uuid' => 'phone-a', 'inv_client_rev' => 1,
        ])->assertCreated();

        $this->asAdmin('DELETE', '/api/user/7')->assertStatus(409)
            ->assertJsonPath('code', 'in_use')->assertJsonPath('usage.invontaie', 1);
        $this->assertNotNull(DB::table('users')->where('usr_no', 7)->first());
    }
}
